<?php

declare( strict_types=1 );

namespace Inc\Callbacks\Course;

use Inc\Core\BaseController;
use Inc\Enums\Access\Capability;
use Inc\Enums\Wp\Nonce;
use Inc\Services\Course\GroupAccessGuard;
use Inc\Services\Group\IndividualLessonService;
use Inc\Services\Group\ProgramCompositionService;
use Inc\Shared\Traits\Authorizer;
use Inc\Shared\Traits\ProgramAccess;
use Inc\Shared\Traits\Sanitizer;

/**
 * Class IndividualLessonCallbacks
 *
 * AJAX индивидуальных занятий (Эпик 4, D3): создание, список слотов группы,
 * подбор урока и правка занятия.
 *
 * @package Inc\Callbacks\Course
 */
class IndividualLessonCallbacks extends BaseController {

	use Authorizer;
	use ProgramAccess;
	use Sanitizer;

	/**
	 * @param IndividualLessonService   $individual Индивидуальные занятия
	 * @param ProgramCompositionService $program    Строки программы (доступ к занятию)
	 * @param GroupAccessGuard          $guard      Доступ к группе
	 */
	public function __construct(
		private readonly IndividualLessonService   $individual,
		private readonly ProgramCompositionService $program,
		private readonly GroupAccessGuard          $guard,
	) {
		parent::__construct();
	}

	protected function accessGuard(): GroupAccessGuard {
		return $this->guard;
	}

	protected function programService(): ProgramCompositionService {
		return $this->program;
	}

	/**
	 * Создаёт индивидуальное занятие на одного ученика (Эпик 4).
	 * Дополнительное занятие вне расписания для части группы: вместо `student_person_id` приходит
	 * список `student_person_ids[]` — на каждого создаётся своё занятие с общими датой, кабинетом и темой.
	 * Params: group_id, student_person_id | student_person_ids[], scheduled_at [, ends_at, lesson_id, label, teacher_user_id, room_id, broadcast_url]
	 */
	public function ajaxCreateIndividualLesson(): void {
		$this->authorize( Nonce::SaveSchedule, Capability::ManageLmsTeaching );
		$groupId         = $this->requireInt( 'group_id' );
		$studentIds      = $this->sanitizeIntList( 'student_person_ids' );
		$studentPersonId = $studentIds ? 0 : $this->requireInt( 'student_person_id' );
		$scheduledAt     = $this->sanitizeText( 'scheduled_at' );
		$endsAt          = $this->sanitizeText( 'ends_at' ) ?: null;
		$lessonId        = $this->optionalInt( 'lesson_id' );
		$label           = $this->sanitizeText( 'label' ) ?: null;
		$teacherUserId   = $this->optionalInt( 'teacher_user_id' );
		$roomId          = $this->optionalInt( 'room_id' );
		$userId          = get_current_user_id();

		if ( '' === $scheduledAt ) {
			$this->error( __( 'Не указана дата занятия.', 'fs-lms' ) );
		}
		$this->requireGroupAccess( $groupId, teachingOnly: true );

		try {
			$broadcastUrl = $this->sanitizeHttpUrlOrNull( 'broadcast_url' );
			if ( $studentIds ) {
				$ids = $this->individual->createExtraLessons(
					$groupId, $studentIds, $scheduledAt, $endsAt, $lessonId, $label, $teacherUserId, $userId, $roomId, $broadcastUrl
				);
				$this->success( array( 'group_lesson_ids' => $ids ) );
				return;
			}
			$id = $this->individual->createIndividualLesson(
				$groupId, $studentPersonId, $scheduledAt, $endsAt, $lessonId, $label, $teacherUserId, $userId, $roomId
			);
		} catch ( \InvalidArgumentException $e ) {
			$this->error( $e->getMessage() );
			return;
		}

		$this->success( array( 'group_lesson_id' => $id ) );
	}

	/**
	 * НБ-9: индивидуальные занятия группы для режима КТП «Индивидуальные занятия»
	 * (ФИО + дата + урок/тема). Params: group_id.
	 */
	public function ajaxGetIndividualSlots(): void {
		$this->authorize( Nonce::SaveSchedule, Capability::ManageLmsTeaching );
		$groupId = $this->requireInt( 'group_id' );

		$this->requireGroupAccess( $groupId, teachingOnly: true );

		$this->success( array( 'items' => $this->individual->getIndividualProgram( $groupId ) ) );
	}

	/**
	 * НБ-9: уроки предмета группы (курс-первыми) для назначения инд. занятию.
	 * Params: group_id [, search, course_only] — `course_only`: только темы курса группы (доп. занятие).
	 */
	public function ajaxGetLessonCandidates(): void {
		$this->authorize( Nonce::SaveSchedule, Capability::ManageLmsTeaching );
		$groupId = $this->requireInt( 'group_id' );
		$search  = $this->sanitizeText( 'search' );
		$courseOnly = $this->sanitizeBool( 'course_only' );

		$this->requireGroupAccess( $groupId, teachingOnly: true );

		$this->success( array( 'lessons' => $this->individual->lessonCandidatesForGroup( $groupId, $search, $courseOnly ) ) );
	}

	/**
	 * НБ-9: привязывает урок банка к индивидуальному занятию.
	 * Params: group_lesson_id, lesson_id.
	 */
	public function ajaxAssignIndividualLesson(): void {
		$this->authorize( Nonce::SaveSchedule, Capability::ManageLmsTeaching );
		$groupLessonId = $this->requireInt( 'group_lesson_id' );
		$lessonId      = $this->requireInt( 'lesson_id' );
		$userId        = get_current_user_id();

		$this->requireProgramRow( $groupLessonId, __( 'Нет доступа к занятию.', 'fs-lms' ), teachingOnly: true );

		try {
			$this->individual->assignLessonToIndividual( $groupLessonId, $lessonId, $userId );
		} catch ( \InvalidArgumentException $e ) {
			$this->error( $e->getMessage() );
			return;
		}

		$this->success();
	}

	/**
	 * Правка индивидуального занятия (B2): дата/время, кабинет, ученик, урок (тема).
	 * Отсутствующие/пустые поля не меняются; room_id='0' очищает кабинет.
	 */
	public function ajaxUpdateIndividualLesson(): void {
		$this->authorize( Nonce::SaveSchedule, Capability::ManageLmsTeaching );
		$groupLessonId   = $this->requireInt( 'group_lesson_id' );
		$scheduledAt     = $this->optionalText( 'scheduled_at' );
		$endsAt          = $this->optionalText( 'ends_at' );
		$roomId          = $this->optionalInt( 'room_id' );
		$studentPersonId = $this->optionalInt( 'student_person_id' );
		$lessonId        = $this->optionalInt( 'lesson_id' );
		$userId          = get_current_user_id();

		$this->requireProgramRow( $groupLessonId, __( 'Нет доступа к занятию.', 'fs-lms' ), teachingOnly: true );

		try {
			$this->individual->updateIndividualLesson( $groupLessonId, $scheduledAt, $endsAt, $roomId, $studentPersonId, $lessonId, $userId );
		} catch ( \InvalidArgumentException $e ) {
			$this->error( $e->getMessage() );
			return;
		}

		$this->success();
	}

	/**
	 * Правка дополнительного занятия для части группы целиком (карточка в календаре КТП):
	 * состав учеников, дата/время, кабинет, тема. Минимум один ученик; room_id='0' снимает кабинет.
	 * Params: group_id, extra_key, student_person_ids[], scheduled_at [, ends_at, room_id, lesson_id, broadcast_url]
	 * `broadcast_url` пуст — у занятия снова ссылка группы.
	 */
	public function ajaxUpdateExtraLessons(): void {
		$this->authorize( Nonce::SaveSchedule, Capability::ManageLmsTeaching );
		$groupId     = $this->requireInt( 'group_id' );
		$extraKey    = $this->requireKey( 'extra_key' );
		$studentIds  = $this->sanitizeIntList( 'student_person_ids' );
		$scheduledAt = $this->sanitizeText( 'scheduled_at' );
		$endsAt      = $this->sanitizeText( 'ends_at' ) ?: null;
		$roomId      = $this->optionalInt( 'room_id' );
		$lessonId    = $this->optionalInt( 'lesson_id' );
		$userId      = get_current_user_id();

		if ( '' === $scheduledAt ) {
			$this->error( __( 'Не указана дата занятия.', 'fs-lms' ) );
		}
		$this->requireGroupAccess( $groupId, teachingOnly: true );

		try {
			$broadcastUrl = $this->sanitizeHttpUrlOrNull( 'broadcast_url' );
			$this->individual->updateExtraLessons( $groupId, $extraKey, $studentIds, $scheduledAt, $endsAt, $roomId, $lessonId, $userId, $broadcastUrl );
		} catch ( \InvalidArgumentException $e ) {
			$this->error( $e->getMessage() );
			return;
		}

		$this->success();
	}

	/**
	 * Отмена дополнительного занятия целиком (карточка календаря КТП); ученики оповещаются.
	 * Params: group_id, extra_key
	 */
	public function ajaxDeleteExtraLessons(): void {
		$this->authorize( Nonce::SaveSchedule, Capability::ManageLmsTeaching );
		$groupId  = $this->requireInt( 'group_id' );
		$extraKey = $this->requireKey( 'extra_key' );
		$this->requireGroupAccess( $groupId, teachingOnly: true );

		try {
			$this->individual->deleteExtraLessons( $groupId, $extraKey, get_current_user_id() );
		} catch ( \InvalidArgumentException $e ) {
			$this->error( $e->getMessage() );
			return;
		}

		$this->success();
	}

	/**
	 * Необязательное числовое поле: отсутствует или пустая строка → null.
	 *
	 * @param string $key Ключ в $_POST
	 */
	private function optionalInt( string $key ): ?int {
		return $this->sanitizeIntOrNull( $key );
	}

	/**
	 * Необязательное строковое поле: отсутствует или пустая строка → null.
	 *
	 * @param string $key Ключ в $_POST
	 */
	private function optionalText( string $key ): ?string {
		return $this->sanitizeTextOrNull( $key );
	}
}
