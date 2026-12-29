<?php

declare( strict_types=1 );

namespace Inc\Callbacks\Course;

use Inc\Core\BaseController;
use Inc\Enums\Access\Capability;
use Inc\Enums\Course\AssignmentPolicy;
use Inc\Enums\Log\ActivityFeed;
use Inc\Enums\Wp\Nonce;
use Inc\Repositories\WPDBRepositories\Log\LearningEventRepository;
use Inc\Services\Course\CourseAssignmentService;
use Inc\Services\Course\GroupAccessGuard;
use Inc\Services\Group\ProgramCompositionService;
use Inc\Services\Log\ActivityEventDetailResolver;
use Inc\Shared\Traits\Authorizer;
use Inc\Shared\Traits\ProgramAccess;
use Inc\Shared\Traits\Sanitizer;

/**
 * Class ProgramCallbacks
 *
 * AJAX состава КТП: назначение курса, замена темы, порядок,
 * публикация КТП и лента событий группы.
 *
 * @package Inc\Callbacks\Course
 *
 * Ручное управление датами — {@see LessonScheduleCallbacks}; индивидуальные занятия —
 * {@see IndividualLessonCallbacks}; ростер — {@see GroupRosterCallbacks};
 * дедлайны работ и запись занятия — {@see LessonDeliveryCallbacks}.
 */
class ProgramCallbacks extends BaseController {

	use Authorizer;
	use ProgramAccess;
	use Sanitizer;

	/**
	 * @param ProgramCompositionService $program            Состав и публикация программы
	 * @param LessonVisibilityService   $visibilityService  Видимость занятия для учеников
	 * @param CourseAssignmentService   $assignmentService  Назначение курса группе
	 * @param GroupAccessGuard          $guard              Доступ к группе
	 * @param LearningEventRepository   $eventRepo          Лента событий обучения
	 * @param GroupLessonRepository     $groupLessons       Строки программы
	 * @param PostManager               $posts              Записи (уроки, задания)
	 */
	public function __construct(
		private readonly ProgramCompositionService $program,
		private readonly CourseAssignmentService   $assignmentService,
		private readonly GroupAccessGuard          $guard,
		private readonly LearningEventRepository   $eventRepo,
		private readonly ActivityEventDetailResolver $eventDetails,
		private readonly \Inc\Services\Course\CourseAuthorAccessService $authorAccess,
	) {
		parent::__construct();
	}

	protected function accessGuard(): GroupAccessGuard {
		return $this->guard;
	}

	protected function programService(): ProgramCompositionService {
		return $this->program;
	}

	public function ajaxAssignCourse(): void {
		$this->authorize( Nonce::AssignCourse, Capability::AssignGroupCourses );
		$groupId  = $this->requireInt( 'group_id' );
		$courseId = $this->requireInt( 'course_id' );
		$policy   = AssignmentPolicy::fromValueOrDefault( $this->sanitizeKey( 'policy' ) );
		$userId   = get_current_user_id();

		$this->requirePlanningAccess( $groupId );
		$this->denyIfProgramLocked( $groupId );
		if ( ! ( $this->authorAccess->forCourse( $courseId, $userId )?->canEdit() ?? false ) ) {
			$this->error( 'Курс недоступен для назначения.' );
			return;
		}

		try {
			$added = $this->hasParam( 'expected_course_id' )
				? $this->assignmentService->assign( $groupId, $courseId, $userId, $policy, true, $this->sanitizeInt( 'expected_course_id' ) )
				: $this->assignmentService->assign( $groupId, $courseId, $userId, $policy );
		} catch ( \InvalidArgumentException $e ) {
			$this->error( $e->getMessage() );
			return;
		}

		// D-C: для открытой группы курс с задачами без автопроверки назначается
		// (не критично — там просто некому проверить вручную), но предупреждаем.
		$warnings = $this->assignmentService->warningsFor( $groupId, $courseId );

		$this->success( array( 'added' => $added, 'warnings' => $warnings ) );
	}

	/**
	 * Курсы предмета группы для пикера назначения в КТП (Эпик 11 T11.1).
	 * Params: group_id.
	 */
	public function ajaxGetSubjectCourses(): void {
		$this->authorize( Nonce::AssignCourse, Capability::AssignGroupCourses );
		$groupId = $this->requireInt( 'group_id' );

		$this->requirePlanningAccess( $groupId );

		$courses = array_values( array_filter(
			$this->assignmentService->coursesForGroup( $groupId ),
			fn( array $course ): bool => $this->authorAccess->forCourse( (int) $course['id'], get_current_user_id() )?->canEdit() ?? false
		) );
		$this->success( array( 'courses' => $courses ) );
	}

	/**
	 * Публикует КТП группы (T1.8): фиксирует структуру и расписание — дальнейшие
	 * правки программы блокируются до снятия публикации. Params: group_id.
	 */
	public function ajaxPublishProgram(): void {
		$this->authorizeAny( Nonce::SaveSchedule, array( Capability::ManageLmsTeaching, Capability::AssignGroupCourses ) );
		$groupId = $this->requireInt( 'group_id' );
		$userId  = get_current_user_id();

		if ( $this->sanitizeBool( 'planning_view' ) ) {
			$this->requirePlanningAccess( $groupId );
		} else {
			$this->requireGroupAccess( $groupId );
		}
		$this->denyIfIndividualGroup( $groupId, __( 'В индивидуальной группе КТП не публикуется: занятия видны ученику сразу.', 'fs-lms' ) );

		$this->program->publishProgram( $groupId, $userId );
		$this->success( array( 'locked' => true, 'locked_at' => $this->program->programLockedAt( $groupId ) ) );
	}

	/**
	 * Снимает публикацию КТП (T1.8): возвращает возможность редактирования
	 * структуры и расписания программы. Params: group_id.
	 */
	public function ajaxUnpublishProgram(): void {
		$this->authorizeAny( Nonce::SaveSchedule, array( Capability::ManageLmsTeaching, Capability::AssignGroupCourses ) );
		$groupId = $this->requireInt( 'group_id' );
		$userId  = get_current_user_id();

		if ( $this->sanitizeBool( 'planning_view' ) ) {
			$this->requirePlanningAccess( $groupId );
		} else {
			$this->requireGroupAccess( $groupId );
		}

		$this->program->unpublishProgram( $groupId, $userId );
		$this->success( array( 'locked' => false, 'locked_at' => null ) );
	}

	/**
	 * Меняет тему проведённого занятия на тему из пула («провели не ту тему»): дата, посещаемость
	 * и запись занятия остаются, прежняя тема возвращается в пул. Требует снятия публикации. Доступно всем, кто правит КТП группы.
	 * Решения и оценки учеников едут вместе с темой, посещаемость остаётся на занятии; в ответе `warnings`.
	 * Params: group_lesson_id (занятие на дате), pool_group_lesson_id (тема из пула).
	 */
	public function ajaxReplaceProgramTopic(): void {
		$this->authorize( Nonce::SaveSchedule, Capability::ManageLmsTeaching );
		$groupLessonId = $this->requireInt( 'group_lesson_id' );
		$poolId        = $this->requireInt( 'pool_group_lesson_id' );
		$expectedDate  = isset( $_POST['expected_scheduled_at'] ) ? $this->sanitizeText( 'expected_scheduled_at' ) : null;
		$expectedLessonId = isset( $_POST['expected_lesson_id'] ) ? $this->sanitizeInt( 'expected_lesson_id' ) : null;
		$expectedPoolLessonId = isset( $_POST['expected_pool_lesson_id'] ) ? $this->sanitizeInt( 'expected_pool_lesson_id' ) : null;

		$row = $this->requireProgramRow( $groupLessonId, teachingOnly: true );
		$this->denyIfProgramLocked( $row->groupId );

		try {
			$warnings = $this->program->swapTopic( $groupLessonId, $poolId, get_current_user_id(), $expectedDate, $expectedLessonId, $expectedPoolLessonId );
		} catch ( \InvalidArgumentException $e ) {
			$this->error( $e->getMessage() );
			return;
		}

		$this->success( array( 'warnings' => $warnings ) );
	}

	/**
	 * Убирает продолжение темы из старой КТП после снятия публикации.
	 * Нельзя, если занятие уже состоялось или
	 * по нему есть данные учеников. Params: group_lesson_id.
	 */
	public function ajaxRemoveProgramContinuation(): void {
		$this->authorize( Nonce::SaveSchedule, Capability::ManageLmsTeaching );
		$groupLessonId = $this->requireInt( 'group_lesson_id' );

		$row = $this->requireProgramRow( $groupLessonId, teachingOnly: true );
		$this->denyIfProgramLocked( $row->groupId );

		try {
			$this->program->removeContinuation( $groupLessonId, get_current_user_id() );
		} catch ( \InvalidArgumentException $e ) {
			$this->error( $e->getMessage() );
			return;
		}

		$this->success();
	}

	public function ajaxGetGroupProgram(): void {
		$this->authorize( Nonce::SaveSchedule, Capability::ManageLmsTeaching );
		$groupId = $this->requireInt( 'group_id' );

		$this->requireGroupAccess( $groupId, teachingOnly: true );

		$this->success( $this->program->getProgram( $groupId ) );
	}

	public function ajaxGetGroupActivity(): void {
		$this->authorize( Nonce::GroupActivity, Capability::ManageLmsTeaching );
		$groupId = $this->requireInt( 'group_id' );
		$page    = max( 1, $this->sanitizeInt( 'page' ) );
		$actions = ActivityFeed::fromValueOrDefault( $this->sanitizeKey( 'feed' ) )->actions();

		$this->requireGroupAccess( $groupId, teachingOnly: true );

		$events = $this->eventRepo->listByGroup( $groupId, $page, 20, $actions );

		$this->success( array(
			'events' => array_map( fn( $e ) => array(
				'action'      => $e->action,
				'actor'       => $e->actorUserId ? ( get_userdata( $e->actorUserId )->display_name ?? '' ) : '',
				'actor_role'  => (string) $e->actorRole,
				// Тема занятия / название экрана у открытий; у остальных событий пусто.
				'detail'      => $this->eventDetails->detail( $e ),
				'created_at'  => $e->createdAt,
				'is_public'   => $e->isPublic,
				// Сущность события — клиент по ней открывает саму работу/попытку.
				'entity_type' => $e->entityType,
				'entity_id'   => $e->entityId,
			), $events ),
			'total'  => $this->eventRepo->countByGroup( $groupId, $actions ),
			'page'   => $page,
		) );
	}
}
