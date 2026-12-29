<?php

declare( strict_types=1 );

namespace Inc\Services\Profile;

use Inc\DTO\Course\GroupLessonDTO;
use Inc\DTO\Profile\NotificationDTO;
use Inc\Enums\Access\UserRole;
use Inc\Enums\Course\AccessMode;
use Inc\Enums\Profile\NotificationType;
use Inc\Enums\Wp\PageRoutes;
use Inc\Managers\Course\LessonManager;
use Inc\Managers\Person\UserManager;
use Inc\Repositories\OptionsRepositories\UserRepository;
use Inc\Repositories\WPDBRepositories\GroupsRepository;
use Inc\Repositories\WPDBRepositories\NotificationRepository;
use Inc\Repositories\WPDBRepositories\PersonRepository;
use Inc\Repositories\WPDBRepositories\StudentRecordRepository;
use Inc\Services\Course\EffectiveTeacherResolver;
use Inc\Services\Course\LessonWorkLink;

/**
 * Class NotificationService
 *
 * Домен in-app уведомлений кабинета: адресация получателей + вставка +
 * рендер текста плитки для клиента. Единственная точка русских строк
 * (`toClientArray()`) — клиент выбирает по `type` только иконку/цвет.
 *
 * ### Адресные хелперы
 *
 * Обратного метода «ребёнок → родитель» в кодовой базе нет — {@see self::guardianUserIds()}
 * инкапсулирует двухшаговый паттерн ({@see \Inc\Callbacks\Person\PersonViewCallbacks}):
 * активные записи ученика → `parentPersonId` → `PersonRepository::find()` → `wpUserId`.
 *
 * `lessonTeacherUserId()` — тонкая обёртка над {@see EffectiveTeacherResolver::forLesson()}
 * (разовый `teacher_user_id` занятия › активная замена › `groups.teacher_id`).
 *
 * @package Inc\Services\Profile
 */
readonly class NotificationService {

	public function __construct(
		private NotificationRepository    $notifications,
		private StudentRecordRepository   $studentRecords,
		private PersonRepository          $personRepository,
		private GroupsRepository          $groups,
		private LessonManager             $lessons,
		private EffectiveTeacherResolver  $effectiveTeacher,
		private UserRepository            $users,
		private UserManager               $userManager,
		private LessonWorkLink            $workLink,
	) {}

	/**
	 * Вставляет уведомление каждому получателю (идемпотентно по dedupe-ключу).
	 * Для реально вставленных строк дёргает `do_action('fs_lms_notification_created')`
	 * — точка расширения для внешних подписчиков (core на них не ссылается).
	 *
	 * @param int[]                $userIds WP user id получателей (0/дубли отфильтровываются)
	 * @param array<string,mixed>  $payload Снапшот данных для текста плитки
	 */
	public function push(
		array            $userIds,
		NotificationType $type,
		string           $dedupeKey,
		array            $payload = array(),
		string           $url = '',
		?int             $groupId = null,
		?string          $entityType = null,
		?int             $entityId = null
	): void {
		foreach ( $this->uniqueValidIds( $userIds ) as $userId ) {
			$inserted = $this->notifications->insertIgnore(
				$userId,
				$type->value,
				$dedupeKey,
				$payload,
				$url,
				$groupId,
				$entityType,
				$entityId
			);

			if ( $inserted ) {
				do_action( 'fs_lms_notification_created', $userId, $type->value, $payload );
			}
		}
	}

	/**
	 * Заменяет старую плитку по тому же dedupe-ключу свежей непрочитанной
	 * (кейс переоценки работы: новый балл должен быть замечен заново).
	 *
	 * @param int[] $userIds
	 * @param array<string,mixed> $payload
	 */
	public function pushFresh(
		array            $userIds,
		NotificationType $type,
		string           $dedupeKey,
		array            $payload = array(),
		string           $url = '',
		?int             $groupId = null,
		?string          $entityType = null,
		?int             $entityId = null
	): void {
		$this->retract( $userIds, $dedupeKey );
		$this->push( $userIds, $type, $dedupeKey, $payload, $url, $groupId, $entityType, $entityId );
	}

	/**
	 * Накопительная плитка: если по ключу уже есть уведомление, числовые поля
	 * `$counters` складываются с прежними, и плитка перевыпускается свежей
	 * непрочитанной. Одна плитка на ключ вместо ленты однотипных (курс правят
	 * урок за уроком — преподавателю приходит «добавлено уроков: 3»).
	 *
	 * @param array<string,int>   $counters Приращения счётчиков
	 * @param array<string,mixed> $payload  Остальные поля плитки
	 */
	public function pushAccumulated(
		int              $userId,
		NotificationType $type,
		string           $dedupeKey,
		array            $counters,
		array            $payload = array(),
		string           $url = '',
		?int             $groupId = null
	): void {
		$previous = $this->notifications->findByDedupe( $userId, $dedupeKey )?->payload ?? array();
		foreach ( $counters as $key => $increment ) {
			$payload[ $key ] = (int) ( $previous[ $key ] ?? 0 ) + $increment;
		}

		$this->pushFresh( array( $userId ), $type, $dedupeKey, $payload, $url, $groupId );
	}

	/**
	 * Отзывает уведомление по dedupe-ключу (например, исправление ошибочной
	 * отметки «отсутствовал» на «присутствовал»).
	 *
	 * @param int[] $userIds
	 */
	public function retract( array $userIds, string $dedupeKey ): void {
		$this->notifications->deleteByDedupe( $this->uniqueValidIds( $userIds ), $dedupeKey );
	}

	/**
	 * Администраторы платформы (роль «LMS: Администратор платформы») — адресаты
	 * сигналов о преподавателях и учениках, требующих вмешательства.
	 *
	 * @return int[]
	 */
	public function adminUserIds(): array {
		return array_map( static fn( $user ): int => $user->id, $this->users->getByRole( UserRole::FSOffice ) );
	}

	/** Проверяет роль при чтении, в том числе для уведомлений, отправленных ранее. */
	public function canViewMissingTopic( int $userId ): bool {
		return in_array( UserRole::FSOffice->value, $this->userManager->find( $userId )?->roles ?? array(), true );
	}

	/** Отображаемое имя пользователя (преподавателя) для текста плитки; пусто — учётки нет. */
	public function userDisplayName( int $userId ): string {
		return (string) ( $this->userManager->find( $userId )?->display_name ?? '' );
	}

	/** WP user id ученика по person id (null — не привязан к учётке). */
	public function studentUserId( int $personId ): ?int {
		return $this->personRepository->find( $personId )?->wpUserId;
	}

	/**
	 * WP user id родителей ученика (обычно один; несколько — если ученик
	 * фигурирует в нескольких активных записях с разными parent_person_id).
	 *
	 * @return int[]
	 */
	public function guardianUserIds( int $studentPersonId ): array {
		$parentPersonIds = array_unique( array_map(
			static fn( $record ) => $record->parentPersonId,
			$this->studentRecords->findActiveByStudent( $studentPersonId )
		) );

		return $this->wpUserIdsForPersons( $parentPersonIds );
	}

	/**
	 * WP user id всех активных учеников группы.
	 *
	 * @return int[]
	 */
	public function groupStudentUserIds( int $groupId ): array {
		$studentPersonIds = array_map(
			static fn( $record ) => $record->studentPersonId,
			$this->studentRecords->findActiveByGroupId( $groupId )
		);

		return $this->wpUserIdsForPersons( $studentPersonIds );
	}

	/**
	 * WP user id учеников занятия: individual — единственный ученик занятия,
	 * group — все активные ученики группы.
	 *
	 * @return int[]
	 */
	public function lessonStudentUserIds( GroupLessonDTO $lesson ): array {
		if ( $lesson->kind->isIndividual() ) {
			if ( null === $lesson->studentPersonId ) {
				return array();
			}
			$userId = $this->studentUserId( $lesson->studentPersonId );
			return null !== $userId ? array( $userId ) : array();
		}

		return $this->groupStudentUserIds( $lesson->groupId );
	}

	/**
	 * Person id учеников занятия (до конвертации в WP user id) — нужно cron-продюсеру
	 * дедлайнов для проверки «уже сдал» ({@see \Inc\Repositories\WPDBRepositories\SubmissionRepository::listByStudentAndGroupLesson()}
	 * работает по person id, не по WP user id).
	 *
	 * @return int[]
	 */
	public function lessonStudentPersonIds( GroupLessonDTO $lesson ): array {
		if ( $lesson->kind->isIndividual() ) {
			return null !== $lesson->studentPersonId ? array( $lesson->studentPersonId ) : array();
		}

		return array_map(
			static fn( $record ) => $record->studentPersonId,
			$this->studentRecords->findActiveByGroupId( $lesson->groupId )
		);
	}

	/** Фактический преподаватель занятия (разовый override › замена › препод группы). */
	public function lessonTeacherUserId( GroupLessonDTO $lesson ): ?int {
		return $this->effectiveTeacher->forLesson( $lesson );
	}

	/**
	 * Основной преподаватель группы (`groups.teacher_id`) — адресат событий уровня
	 * группы (состав КТП, новые ученики): замена временна, группу ведёт он.
	 */
	public function groupTeacherUserId( int $groupId ): ?int {
		$teacherId = $this->groups->findById( $groupId )?->teacher_id;

		return null !== $teacherId && (int) $teacherId > 0 ? (int) $teacherId : null;
	}

	/** Открытая группа (Эпик 15): расписания и журнала посещаемости там нет. */
	public function isOpenGroup( int $groupId ): bool {
		return AccessMode::Open === AccessMode::fromValueOrDefault(
			(string) ( $this->groups->findById( $groupId )?->access_mode ?? '' )
		);
	}

	/** Independent course participation must not produce schedule/enrollment alerts. */
	public function isSelfPacedGroup( int $groupId ): bool {
		return (int) ( $this->groups->findById( $groupId )?->self_paced_course_id ?? 0 ) > 0;
	}

	/** Общая (дополнительная) группа: поштучных плиток преподавателю нет. */
	public function isSharedGroup( int $groupId ): bool {
		return 1 === (int) ( $this->groups->findById( $groupId )?->is_shared ?? 0 );
	}

	/** Тема занятия для текста плитки: заголовок урока, иначе `label` строки (паттерн {@see \Inc\Services\Profile\LearnerService}). */
	public function lessonTopic( GroupLessonDTO $lesson ): string {
		$content = $lesson->lessonId ? $this->lessons->get( $lesson->lessonId ) : null;
		return $content?->topic ?? ( $lesson->label ?? '' );
	}

	/** Название группы для текста плитки. */
	public function groupName( int $groupId ): string {
		return (string) ( $this->groups->findById( $groupId )?->name ?? '' );
	}

	/**
	 * Снапшот-имя ученика (PII-safe) в занятиях указанной группы — как в Эпике 3.
	 * Пусто, если у ученика нет активной записи в этой группе.
	 */
	public function studentSnapshotName( int $studentPersonId, int $groupId ): string {
		foreach ( $this->studentRecords->findActiveByStudent( $studentPersonId ) as $record ) {
			if ( $record->groupId === $groupId ) {
				return trim( "{$record->snapshotLastName} {$record->snapshotFirstName}" );
			}
		}

		return '';
	}

	/**
	 * Deep-link в плеер урока занятия, при возможности — сразу к шагу нужной работы
	 * (`?step=`), как в {@see \Inc\Services\Profile\LearnerService::deadlines()}.
	 */
	public function lessonWorkUrl( GroupLessonDTO $lesson, int $workId ): string {
		return $this->workLink->forRow( $lesson, $workId );
	}

	/**
	 * Представление уведомления для AJAX-ответа. Русские title/body — из
	 * `type` + `payload` (единственная точка текстов); клиент выбирает
	 * только иконку/цвет по `type`/`tone`.
	 *
	 * @return array{id:int, type:string, tone:string, title:string, body:string, url:string, time:string, unread:bool}
	 */
	public function toClientArray( NotificationDTO $n ): array {
		$url = $n->url;
		$payload = $n->payload;
		if ( ! empty( $payload['group_name'] ) && null !== $n->groupId ) {
			$user = get_userdata( $n->recipientUserId );
			$role = $user ? UserRole::primaryForCabinet( (array) $user->roles ) : null;
			if ( in_array( $role, array( UserRole::FSStudent, UserRole::FSParent ), true ) && $this->isSharedGroup( $n->groupId ) ) {
				$payload['group_name'] = '';
			}
		}
		if (
			in_array( $n->type, array( NotificationType::ReviewNeeded, NotificationType::HomeworkSubmitted ), true )
			&& 'submission' === $n->entityType
			&& null !== $n->entityId
			&& $n->entityId > 0
		) {
			// Also repairs links in notices created before the deep-link was added.
			$url = (string) add_query_arg(
				array( 'screen' => 'works', 'submission' => $n->entityId ),
				PageRoutes::UserProfile->url()
			);
		}

		// Старые уведомления без группы в адресе не должны открывать случайный список работ.
		if ( NotificationType::ReviewOverdue === $n->type && $n->groupId ) {
			$url = (string) add_query_arg( array( 'screen' => 'works', 'gid' => $n->groupId ), PageRoutes::UserProfile->url() );
		}
		if ( in_array( $n->type, array( NotificationType::JournalOverdue, NotificationType::JournalNotFilled ), true ) && $n->groupId && ! str_contains( $url, 'gid=' ) ) {
			$url = (string) add_query_arg( array( 'screen' => 'journal', 'gid' => $n->groupId ), PageRoutes::UserProfile->url() );
		}

		return array(
			'id'     => $n->id,
			'type'   => $n->type->value,
			'tone'   => $n->type->tone(),
			'title'  => $n->type->title(),
			'body'   => $this->renderBody( $n->type, $payload ),
			'url'    => $url,
			'time'   => $n->createdAt,
			'unread' => $n->isUnread(),
		);
	}

	/**
	 * @param int[] $ids
	 * @return int[]
	 */
	private function uniqueValidIds( array $ids ): array {
		return array_values( array_unique( array_filter(
			array_map( 'intval', $ids ),
			static fn( int $id ): bool => $id > 0
		) ) );
	}

	/**
	 * @param int[] $personIds
	 * @return int[]
	 */
	private function wpUserIdsForPersons( array $personIds ): array {
		$personIds = array_values( array_unique( array_filter( array_map( 'intval', $personIds ) ) ) );
		if ( empty( $personIds ) ) {
			return array();
		}

		$userIds = array();
		foreach ( $this->personRepository->findByIds( $personIds ) as $person ) {
			if ( null !== $person->wpUserId ) {
				$userIds[ $person->wpUserId ] = true;
			}
		}

		return array_map( 'intval', array_keys( $userIds ) );
	}

	/** @param array<string,mixed> $p */
	private function renderBody( NotificationType $type, array $p ): string {
		$topic = (string) ( $p['topic'] ?? '' );
		$group = (string) ( $p['group_name'] ?? '' );
		$tail  = '' !== $group ? " · {$group}" : '';

		return match ( $type ) {
			NotificationType::VideoUploaded,
			NotificationType::DeadlineSoon,
			NotificationType::DeadlineMissed,
			NotificationType::LessonSoon,
			NotificationType::LessonOpened,
			NotificationType::WorkReturned => '' !== $topic ? "«{$topic}»{$tail}" : ltrim( $tail, ' ·' ),

			NotificationType::WorkGraded,
			NotificationType::AttemptGraded => '' !== $topic
				? sprintf( '«%s»: %s%s', $topic, $this->renderScore( $p ), $tail )
				: sprintf( '%s%s', $this->renderScore( $p ), $tail ),

			NotificationType::ReviewNeeded,
			NotificationType::HomeworkSubmitted,
			NotificationType::StudentJoined,
			NotificationType::AttendanceMissed => sprintf(
				'%s%s',
				(string) ( $p['student_name'] ?? '' ),
				'' !== $topic ? " — «{$topic}»{$tail}" : $tail
			),

			NotificationType::SubstituteAssigned => trim( sprintf(
				'%s%s',
				$group,
				'' !== (string) ( $p['valid_from'] ?? '' ) ? sprintf( ', %s – %s', (string) $p['valid_from'], (string) ( $p['valid_to'] ?? '' ) ) : ''
			) ),

			NotificationType::SubstituteAssignedStudent => trim( sprintf(
				'%s%s%s',
				(string) ( $p['teacher_name'] ?? '' ),
				$tail,
				'' !== (string) ( $p['valid_from'] ?? '' ) ? sprintf( ', %s – %s', (string) $p['valid_from'], (string) ( $p['valid_to'] ?? '' ) ) : ''
			) ),

			NotificationType::ExtraLessonScheduled,
			NotificationType::ExtraLessonCancelled => trim( sprintf(
				'%s%s%s',
				(string) ( $p['when'] ?? '' ),
				'' !== $topic ? " — «{$topic}»" : '',
				$tail
			) ),

			NotificationType::RoomChanged => trim( sprintf(
				'%s%s',
				sprintf( '%s → %s', (string) ( $p['old_room'] ?? '—' ), (string) ( $p['new_room'] ?? '—' ) ),
				$tail
			) ),

			NotificationType::CourseAccessGranted => sprintf( '«%s» · %s', $topic, (string) ( $p['access'] ?? '' ) ),

			NotificationType::ProgramUpdated => trim( sprintf(
				'%s%s',
				implode( ', ', array_filter( array(
					(int) ( $p['added'] ?? 0 ) > 0 ? sprintf( 'добавлено уроков: %d', (int) $p['added'] ) : '',
					(int) ( $p['removed'] ?? 0 ) > 0 ? sprintf( 'убрано уроков: %d', (int) $p['removed'] ) : '',
				) ) ),
				$tail
			) ),

			NotificationType::JournalNotFilled => '' !== $topic
				? sprintf( 'Отметьте посещаемость: «%s»%s', $topic, $tail )
				: trim( 'Отметьте посещаемость' . $tail ),

			NotificationType::RecordingMissing => '' !== $topic
				? sprintf( 'Прикрепите запись занятия: «%s»%s', $topic, $tail )
				: trim( 'Прикрепите запись занятия' . $tail ),

			NotificationType::AbsenceStreak => sprintf(
				'%s — пропущено подряд занятий: %d%s',
				(string) ( $p['student_name'] ?? '' ),
				(int) ( $p['count'] ?? 0 ),
				$tail
			),

			NotificationType::MissingTopicTeacher => trim( $tail, " ·" ),
			NotificationType::MissingTopic => trim( (string) ( $p['teacher_name'] ?? '' ) . $tail ),
			NotificationType::JournalOverdue,
			NotificationType::TeacherAbsent => sprintf(
				'%s%s',
				(string) ( $p['teacher_name'] ?? '' ),
				'' !== $topic ? " — «{$topic}»{$tail}" : $tail
			),

			NotificationType::HomeworkStreak => sprintf(
				'%s — не сдано подряд домашних работ: %d%s',
				(string) ( $p['student_name'] ?? '' ),
				(int) ( $p['count'] ?? 0 ),
				$tail
			),

			NotificationType::ReviewOverdue => sprintf(
				'%s: %s%s',
				(string) ( $p['teacher_name'] ?? '' ),
				(string) ( $p['student_name'] ?? '' ),
				'' !== $topic ? " — «{$topic}»{$tail}" : $tail
			),

			NotificationType::TrialAccess => 'Внимание! Вам предоставлен временный доступ. Для получения полного доступа к платформе родитель должен заполнить персональные данные в форме по ссылке из личных сообщений.',

			NotificationType::ExamRegistrationOpened => $this->examTitle( $p ),

			NotificationType::ExamRegistrationConfirmed,
			NotificationType::ExamRegistrationChanged,
			NotificationType::ExamTomorrow,
			NotificationType::ExamSoon,
			NotificationType::ExamEntryOpened => $this->examTitle( $p ) . $this->examWhen( $p ) . $this->examRoom( $p ),

			NotificationType::ExamRegistrationCancelled,
			NotificationType::ExamSessionCancelled => $this->examTitle( $p ) . $this->examReason( $p ),

			NotificationType::ExamMissed => $this->examTitle( $p ) . $this->examWhen( $p ),

			NotificationType::ExamWorkAccepted => $this->examTitle( $p ) . '. Работа ожидает утверждения преподавателем.',

			NotificationType::ExamWorkSubmitted => sprintf( 'Экзамен сдан: %s · %s', (string) ( $p['participant_name'] ?? '' ), $this->examTitle( $p ) ),

			NotificationType::ExamApproved => $this->examTitle( $p ) . ': ' . (string) ( $p['score_caption'] ?? '' ),

			NotificationType::ExamResultCorrected => $this->examTitle( $p ) . $this->examReason( $p ),

			NotificationType::ExamExtended => $this->examTitle( $p )
				. ( '' !== (string) ( $p['time_end'] ?? '' ) ? '. Новое время завершения: ' . (string) $p['time_end'] : '' )
				. $this->examReason( $p ),

			NotificationType::ExamSessionMoved => $this->examTitle( $p )
				. ( '' !== (string) ( $p['date'] ?? '' ) ? '. Новая дата: ' . (string) $p['date'] . ( '' !== (string) ( $p['time'] ?? '' ) ? ', ' . (string) $p['time'] : '' ) : '' )
				. $this->examRoom( $p )
				. $this->examReason( $p ),

			NotificationType::ExamGuestAcceptedManually => sprintf( '%s · %s · %s', $this->examTitle( $p ), (string) ( $p['session_label'] ?? '' ), (string) ( $p['actor_name'] ?? '' ) ),

			NotificationType::ExamPaymentNeedsHelp,
			NotificationType::ExamReconcileFailed => sprintf(
				'Заказ №%s · %s · %s',
				(string) ( $p['order_number'] ?? '' ),
				$this->examTitle( $p ),
				(string) ( $p['participant_name'] ?? '' )
			),

			NotificationType::ExamSourceLimit => $this->examTitle( $p ) . ' · ' . (string) ( $p['source_label'] ?? '' ),

			NotificationType::ExamStaffRegistration => sprintf( '%s · %s', (string) ( $p['participant_name'] ?? '' ), trim( $this->examTitle( $p ) . $this->examWhen( $p ) ) ),

			NotificationType::AttemptReset => '' !== $topic
				? "Можете решить «{$topic}» заново{$tail}"
				: trim( "Можете пройти заново{$tail}" ),
		};
	}

	/** «Название проведения» в кавычках; пусто, если названия нет. @param array<string,mixed> $p */
	private function examTitle( array $p ): string {
		$title = (string) ( $p['event_title'] ?? '' );

		return '' !== $title ? "«{$title}»" : '';
	}

	/** « · 12.03, 10:00» — дата и время сеанса. @param array<string,mixed> $p */
	private function examWhen( array $p ): string {
		$date = (string) ( $p['date'] ?? '' );
		$time = (string) ( $p['time'] ?? '' );
		if ( '' === $date ) {
			return '';
		}

		return ' · ' . $date . ( '' !== $time ? ', ' . $time : '' );
	}

	/** « · кабинет» или пусто. @param array<string,mixed> $p */
	private function examRoom( array $p ): string {
		$room = (string) ( $p['room'] ?? '' );

		return '' !== $room ? ' · ' . $room : '';
	}

	/** «. Причина: …» или пусто (без причины — только название). @param array<string,mixed> $p */
	private function examReason( array $p ): string {
		$reason = trim( (string) ( $p['reason'] ?? '' ) );

		return '' !== $reason ? '. Причина: ' . $reason : '';
	}

	/** @param array<string,mixed> $p */
	private function renderScore( array $p ): string {
		if ( ! isset( $p['score'] ) ) {
			return '';
		}

		return isset( $p['max_score'] )
			? sprintf( '%s из %s баллов', $p['score'], $p['max_score'] )
			: sprintf( '%s баллов', $p['score'] );
	}
}
