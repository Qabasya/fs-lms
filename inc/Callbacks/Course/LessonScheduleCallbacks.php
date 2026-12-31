<?php

declare( strict_types=1 );

namespace Inc\Callbacks\Course;

use Inc\Core\BaseController;
use Inc\Enums\Access\Capability;
use Inc\Enums\Wp\Nonce;
use Inc\Services\Course\GroupAccessGuard;
use Inc\Services\Group\GroupCalendarService;
use Inc\Services\Group\ProgramCompositionService;
use Inc\Services\Group\LessonScheduleService;
use Inc\Services\Group\ScheduledLessonAuthoringService;
use Inc\Shared\PluginLogger;
use Inc\Shared\Traits\Authorizer;
use Inc\Shared\Traits\ProgramAccess;
use Inc\Shared\Traits\Sanitizer;

/**
 * Class LessonScheduleCallbacks
 *
 * AJAX дат КТП: ручная постановка занятия на дату, возврат темы в банк
 * и чтение календаря группы.
 *
 * @package Inc\Callbacks\Course
 *
 * Состав программы — {@see ProgramCallbacks}.
 */
class LessonScheduleCallbacks extends BaseController {

	use Authorizer;
	use ProgramAccess;
	use Sanitizer;

	/**
	 * @param LessonScheduleService     $schedule Ручное управление датами
	 * @param GroupCalendarService      $calendar Представление КТП и свободные кабинеты
	 * @param ProgramCompositionService $program  Строки программы и состояние публикации
	 * @param GroupAccessGuard          $guard    Доступ к группе
	 */
	public function __construct(
		private readonly LessonScheduleService     $schedule,
		private readonly GroupCalendarService      $calendar,
		private readonly ProgramCompositionService $program,
		private readonly GroupAccessGuard          $guard,
		private readonly ?ScheduledLessonAuthoringService $authoring = null,
	) {
		parent::__construct();
	}

	private function authoringGroup( bool $write = true ): int {
		$this->authorizeAll( Nonce::SaveSchedule, array( Capability::ManageLmsTeaching, Capability::AuthorLmsCourses ) );
		$groupId = $this->requireInt( 'group_id' );
		$this->requireGroupAccess( $groupId, teachingOnly: true );
		if ( $write ) {
			$this->denyIfProgramLocked( $groupId );
		}
		if ( ! $this->authoring ) {
			$this->error( 'Редактор недоступен.' );
		}
		return $groupId;
	}

	public function ajaxGetScheduledLessonContext(): void {
		$groupId = $this->authoringGroup();
		$this->authoringResponse( fn() => $this->authoring->context( $groupId, $this->requireInt( 'course_id' ), $this->requireText( 'scheduled_at' ), get_current_user_id() ) );
	}

	public function ajaxCreateScheduledLessonDraft(): void {
		$groupId = $this->authoringGroup();
		$this->authoringResponse( fn() => $this->authoring->create( $groupId, $this->requireInt( 'course_id' ), $this->requireKey( 'module_id' ), $this->requireText( 'scheduled_at' ), $this->requireText( 'title' ), get_current_user_id() ) );
	}

	public function ajaxGetScheduledLessonDraft(): void {
		$groupId = $this->authoringGroup( false );
		$this->authoringResponse( fn() => $this->authoring->resume( $groupId, $this->requireInt( 'lesson_id' ), get_current_user_id() ) );
	}

	public function ajaxFinishScheduledLessonDraft(): void {
		$groupId = $this->authoringGroup();
		$this->authoringResponse( fn() => $this->authoring->finish( $groupId, $this->requireInt( 'lesson_id' ), get_current_user_id(), $this->sanitizeBool( 'publish_requested' ) ) );
	}

	private function authoringResponse( callable $action ): void {
		try {
			$data = $action();
		} catch ( \InvalidArgumentException $e ) {
			$this->error( $e->getMessage() );
			return;
		} catch ( \Throwable $e ) {
			PluginLogger::exception( 'ScheduledLessonAuthoring', $e );
			$this->error( 'Не удалось сохранить урок. Повторите операцию.' );
			return;
		}
		$this->success( $data );
	}

	protected function accessGuard(): GroupAccessGuard {
		return $this->guard;
	}

	protected function programService(): ProgramCompositionService {
		return $this->program;
	}


	/**
	 * Закрепляет тему на дату (drag-drop темы на день календаря). `ends_at`
	 * опционален (Этап 4: модалка урока вне расписания сама считает конец занятия
	 * по выбранным времени/длительности) — без него сервис вычисляет его сам
	 * из слота периода или встречи того же дня недели.
	 * Для подтверждённой замены передаётся ID занятия на этом интервале.
	 * Params: group_lesson_id, scheduled_at, ends_at?, replace_group_lesson_id?, expected_scheduled_at?, expected_lesson_id?, expected_replace_lesson_id?
	 */
	public function ajaxPinLesson(): void {
		$this->authorize( Nonce::SaveSchedule, Capability::ManageLmsTeaching );
		$groupLessonId = $this->requireInt( 'group_lesson_id' );
		$scheduledAt   = $this->sanitizeText( 'scheduled_at' );
		$endsAt        = $this->sanitizeText( 'ends_at' );
		$replaceId     = $this->sanitizeInt( 'replace_group_lesson_id' );
		$expectedDate  = isset( $_POST['expected_scheduled_at'] ) ? $this->sanitizeText( 'expected_scheduled_at' ) : null;
		$expectedLessonId = isset( $_POST['expected_lesson_id'] ) ? $this->sanitizeInt( 'expected_lesson_id' ) : null;
		$expectedReplaceLessonId = isset( $_POST['expected_replace_lesson_id'] ) ? $this->sanitizeInt( 'expected_replace_lesson_id' ) : null;
		$userId        = get_current_user_id();

		$row = $this->requireProgramRow( $groupLessonId, teachingOnly: true );
		$this->denyIfProgramLocked( $row->groupId );

		if ( 'together' === $this->sanitizeKey( 'on_conflict' ) ) {
			$this->error( __( 'На одно занятие можно назначить только одну тему.', 'fs-lms' ) );
		}
		if ( '' === $scheduledAt ) {
			$this->error( __( 'Не указана дата.', 'fs-lms' ) );
		}

		try {
			$warnings = $this->schedule->pinToDate( $groupLessonId, $scheduledAt, $userId, '' !== $endsAt ? $endsAt : null, $replaceId, $expectedDate, $expectedLessonId, $expectedReplaceLessonId );
		} catch ( \InvalidArgumentException $e ) {
			$this->error( $e->getMessage() );
			return;
		}

		$this->success( array( 'warnings' => $warnings ) );
	}

	/**
	 * Возвращает тему в пул «Темы курса» (drag размещённой темы обратно в банк):
	 * дата снимается, остальные занятия остаются на своих датах. Params: group_lesson_id
	 */
	public function ajaxUnpinLesson(): void {
		$this->authorize( Nonce::SaveSchedule, Capability::ManageLmsTeaching );
		$groupLessonId = $this->requireInt( 'group_lesson_id' );
		$expectedDate  = isset( $_POST['expected_scheduled_at'] ) ? $this->sanitizeText( 'expected_scheduled_at' ) : null;
		$expectedLessonId = isset( $_POST['expected_lesson_id'] ) ? $this->sanitizeInt( 'expected_lesson_id' ) : null;
		$userId        = get_current_user_id();

		$row = $this->requireProgramRow( $groupLessonId, teachingOnly: true );
		$this->denyIfProgramLocked( $row->groupId );

		try {
			$this->schedule->returnToPool( $groupLessonId, $userId, $expectedDate, $expectedLessonId );
		} catch ( \InvalidArgumentException $e ) {
			$this->error( $e->getMessage() );
			return;
		}

		$this->success();
	}

	/**
	 * Календарь КТП группы: слоты периода, выходные и размещённые темы.
	 * Params: group_id, live_only (только окна занятий за сегодня для преподавателя)
	 */
	public function ajaxGetGroupCalendar(): void {
		$this->authorizeAny( Nonce::SaveSchedule, array( Capability::ManageLmsTeaching, Capability::AssignGroupCourses ) );
		$groupId = $this->requireInt( 'group_id' );

		if ( $this->sanitizeBool( 'live_only' ) ) {
			$this->requireGroupAccess( $groupId, teachingOnly: true );
			$this->success( $this->calendar->liveForToday( $groupId ) );
			return;
		}
		if ( $this->sanitizeBool( 'planning_view' ) ) {
			$this->requirePlanningAccess( $groupId );
			$this->success( $this->calendar->getCalendar( $groupId, false ) );
			return;
		}
		$this->requireGroupAccess( $groupId );
		$this->success( $this->calendar->getCalendar( $groupId, $this->guard->canTeachGroup( $groupId, get_current_user_id(), $this->sanitizeBool( 'teacher_view' ) ) ) );
	}

	/**
	 * Свободные кабинеты для индивидуального занятия (Эпик 11 T11.3): по предмету
	 * группы + окну времени. Params: group_id, scheduled_at [, ends_at, shared] — `shared`: доп. занятие, кабинет делится с другими занятиями.
	 */
	public function ajaxGetFreeRooms(): void {
		$this->authorize( Nonce::SaveSchedule, Capability::ManageLmsTeaching );
		$groupId     = $this->requireInt( 'group_id' );
		$scheduledAt = $this->sanitizeText( 'scheduled_at' );
		$endsAt      = $this->sanitizeText( 'ends_at' ) ?: null;
		$shared      = $this->sanitizeBool( 'shared' );

		if ( '' === $scheduledAt ) {
			$this->error( __( 'Не указана дата занятия.', 'fs-lms' ) );
		}
		$this->requireGroupAccess( $groupId, teachingOnly: true );

		$this->success( array( 'rooms' => $this->calendar->freeRoomsForGroup( $groupId, $scheduledAt, $endsAt, $shared ) ) );
	}
}
