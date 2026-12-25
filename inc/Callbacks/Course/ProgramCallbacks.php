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
 * AJAX состава КТП: назначение курса, дублирование и продолжение темы, порядок,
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

		$this->requireGroupAccess( $groupId );
		$this->denyIfProgramLocked( $groupId );

		try {
			$added = $this->assignmentService->assign( $groupId, $courseId, $userId, $policy );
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

		$this->requireGroupAccess( $groupId );

		$this->success( array( 'courses' => $this->assignmentService->coursesForGroup( $groupId ) ) );
	}

	/**
	 * Публикует КТП группы (T1.8): фиксирует структуру и расписание — дальнейшие
	 * правки программы блокируются до снятия публикации. Params: group_id.
	 */
	public function ajaxPublishProgram(): void {
		$this->authorizeAny( Nonce::SaveSchedule, array( Capability::ManageLmsTeaching, Capability::AssignGroupCourses ) );
		$groupId = $this->requireInt( 'group_id' );
		$userId  = get_current_user_id();

		$this->requireGroupAccess( $groupId );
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

		$this->requireGroupAccess( $groupId );

		$this->program->unpublishProgram( $groupId, $userId );
		$this->success( array( 'locked' => false, 'locked_at' => null ) );
	}

	/**
	 * Продолжает тему на вторую дату (T12.6, D14): связанная строка встаёт сразу
	 * за исходной и остаётся без даты для ручного размещения.
	 * Требуется снять публикацию. Params: group_lesson_id.
	 */
	public function ajaxContinueProgramLesson(): void {
		$this->authorize( Nonce::SaveSchedule, Capability::ManageLmsTeaching );
		$groupLessonId = $this->requireInt( 'group_lesson_id' );
		$userId        = get_current_user_id();

		$row = $this->requireProgramRow( $groupLessonId, teachingOnly: true );
		$this->denyIfProgramLocked( $row->groupId );

		$id = $this->program->continueLesson( $groupLessonId, $userId );
		if ( 0 === $id ) {
			$this->error( __( 'Нельзя продолжить: тема не найдена, уже является продолжением или уже продолжена.', 'fs-lms' ) );
			return;
		}

		$this->success( array( 'group_lesson_id' => $id ) );
	}

	/**
	 * Меняет тему проведённого занятия на тему из пула («провели не ту тему»): дата, посещаемость
	 * и запись занятия остаются, прежняя тема возвращается в пул. Как и «Продолжить», разрешено в
	 * опубликованной КТП (T1.8) — это ход учебного года. Доступно всем, кто правит КТП группы.
	 * Решения и оценки учеников едут вместе с темой, посещаемость остаётся на занятии; в ответе `warnings`.
	 * Params: group_lesson_id (занятие на дате), pool_group_lesson_id (тема из пула).
	 */
	public function ajaxReplaceProgramTopic(): void {
		$this->authorize( Nonce::SaveSchedule, Capability::ManageLmsTeaching );
		$groupLessonId = $this->requireInt( 'group_lesson_id' );
		$poolId        = $this->requireInt( 'pool_group_lesson_id' );

		$row = $this->requireProgramRow( $groupLessonId, teachingOnly: true );
		$this->denyIfProgramLocked( $row->groupId );

		try {
			$warnings = $this->program->swapTopic( $groupLessonId, $poolId, get_current_user_id() );
		} catch ( \InvalidArgumentException $e ) {
			$this->error( $e->getMessage() );
			return;
		}

		$this->success( array( 'warnings' => $warnings ) );
	}

	/**
	 * Убирает продолжение темы — вторую дату, созданную «Продолжить на другую дату»:
	 * окно освобождается, даты остальных тем сохраняются. Как и само продолжение,
	 * требует снятия публикации. Нельзя, если занятие уже состоялось или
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

		$this->success( $this->sanitizeBool( 'compact' ) ? $this->program->activityLessonChoices( $groupId ) : $this->program->getProgram( $groupId ) );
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
