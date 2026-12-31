<?php

declare( strict_types=1 );

namespace Inc\Callbacks\Group;

use Inc\Contracts\LogEventDispatcherInterface;
use Inc\Core\BaseController;
use Inc\DTO\Log\Events\EntityChangedEvent;
use Inc\Enums\Access\Capability;
use Inc\Enums\Access\UserRole;
use Inc\Enums\Course\AccessMode;
use Inc\Enums\Course\GroupType;
use Inc\Enums\Enrollment\EnrollmentStatus;
use Inc\Enums\Log\EntityType;
use Inc\Enums\Log\LogEvent;
use Inc\Enums\Wp\Nonce;
use Inc\Enums\Log\OperationType;
use Inc\Services\Enrollment\OpenGroupEnrollmentService;
use Inc\Services\Group\GroupModeService;
use Inc\Services\Group\MeetingsNormalizer;
use Inc\Repositories\OptionsRepositories\UserRepository;
use Inc\Repositories\WPDBRepositories\GroupsRepository;
use Inc\Repositories\WPDBRepositories\PersonRepository;
use Inc\Repositories\WPDBRepositories\StudentRecordRepository;
use Inc\Shared\Traits\Authorizer;
use Inc\Shared\Traits\AjaxResponse;
use Inc\Shared\Traits\Sanitizer;

/**
 * Class StudentGroupCallbacks
 *
 * AJAX-обработчики для управления группами студентов.
 *
 * @package Inc\Callbacks
 *
 * ### Основные обязанности:
 *
 * 1. **Создание группы** — сохранение новой учебной группы (название, период, предмет, расписание).
 * 2. **Получение студентов группы** — список активных студентов, привязанных к группе.
 * 3. **Удаление группы** — удаление группы (студенты открепляются, но не удаляются).
 *
 * ### Архитектурная роль:
 *
 * Делегирует работу с группами GroupsRepository, а со студентами — StudentRecordRepository.
 * Использует WeekDay enum для валидации дней недели в расписании.
 */
class StudentGroupCallbacks extends BaseController {

	use Authorizer;      // Трейт с методами authorize(), error(), success()
	use AjaxResponse;    // Трейт с методами success(), error()
	use Sanitizer;       // Трейт с методами sanitizeInt(), sanitizeText(), requireKey(), requireText()

	/**
	 * Конструктор коллбеков.
	 *
	 * @param GroupsRepository       $groupsRepository       Репозиторий групп
	 * @param StudentRecordRepository $studentRecordRepository Репозиторий записей студентов
	 * @param PersonRepository       $personRepository       Репозиторий лиц
	 */
	public function __construct(
		private readonly GroupsRepository            $groupsRepository,
		private readonly StudentRecordRepository     $studentRecordRepository,
		private readonly PersonRepository            $personRepository,
		private readonly LogEventDispatcherInterface $logEvents,
		private readonly UserRepository              $userRepository,
		private readonly OpenGroupEnrollmentService  $openGroupEnrollment,
		private readonly GroupModeService            $groupMode,
	) {
		parent::__construct();
	}

	/**
	 * Ссылка на трансляцию занятий группы из формы: пусто — трансляции нет, иначе
	 * только http(s) (любая платформа). Невалидный адрес — ошибка, а не молчаливая потеря.
	 */
	private function broadcastUrl(): ?string {
		try {
			return $this->sanitizeHttpUrlOrNull( 'broadcast_url' );
		} catch ( \InvalidArgumentException ) {
			$this->error( 'Ссылка на трансляцию должна начинаться с http:// или https://' );
		}
	}

	/**
	 * «Основной» кабинет группы = кабинет первого занятия расписания, где он задан
	 * (Эпик 10). Кабинет теперь привязан к строке расписания (`meetings[].room`),
	 * `groups.room_id` хранит основной для колонки/фильтра/фолбэка.
	 *
	 * @param array<int,array<string,mixed>> $schedule нормализованные meetings
	 */
	private function primaryRoom( array $schedule ): ?int {
		foreach ( $schedule as $meeting ) {
			if ( ! empty( $meeting['room'] ) ) {
				return (int) $meeting['room'];
			}
		}
		return null;
	}

	/**
	 * Сохраняет (создаёт) новую группу студентов.
	 *
	 * @return void
	 */
	public function ajaxSaveStudentGroup(): void {
		$this->authorize( Nonce::Manager );

		// Валидация обязательных полей
		$title              = $this->requireText( 'title', error: 'Название группы обязательно для заполнения.' );
		$academic_period_id = $this->requireKey( 'period_id', error: 'Необходимо указать учебный период.' );
		$subject_key        = $this->requireKey( 'subject_id', error: 'Необходимо указать предмет.' );
		$teacher_id         = $this->sanitizeInt( 'teacher_id' ) ?: null;

		// Обработка расписания из JSON
		$schedule_json = $this->sanitizeText( 'schedule_json' );
		// wp_unslash() — удаляет экранирование слешей
		$raw_entries   = is_string( $schedule_json ) ? json_decode( wp_unslash( $schedule_json ), true ) : null;
		$schedule      = array();

		if ( is_array( $raw_entries ) ) {
			$schedule = MeetingsNormalizer::normalizeList( $this->sanitizeScheduleEntries( $raw_entries ) );
		}
		$room_id       = $this->primaryRoom( $schedule );
		$broadcast_url = $this->broadcastUrl();

		if ( $this->groupsRepository->existsByNameAndPeriod( $title, $academic_period_id ) ) {
			$this->error( 'Группа с таким названием в этом периоде уже существует.' );
		}

		// Режим «открытая» задаётся только при создании (Эпик 15): без расписания, программа
		// публикуется целиком при назначении курса. «Индивидуальная» — тоже без расписания:
		// занятия ставятся в КТП вручную; режим можно сменить позже (GroupModeService).
		try {
			$type = $this->submittedGroupType();
			if ( $type->isLegacy() ) {
				throw new \InvalidArgumentException( 'Старое сочетание типов нельзя использовать для новой группы.' );
			}
		} catch ( \InvalidArgumentException $e ) {
			$this->error( $e->getMessage() );
			return;
		}
		$access_mode = $type->accessMode();
		$is_shared = $type->isShared();
		if ( GroupType::IndividualFixed === $type && ! MeetingsNormalizer::isValidFixedSchedule( $schedule ) ) {
			$this->error( 'Для фиксированного графика укажите хотя бы одно занятие в неделю.' );
			return;
		}

		// Создание группы в БД
		$id = $this->groupsRepository->create( array(
			'subject_key'        => $subject_key,
			'academic_period_id' => $academic_period_id,
			'name'               => $title,
			'teacher_id'         => $teacher_id,
			'room_id'            => $type->hasSchedule() ? $room_id : null,
			'meetings'           => (string) wp_json_encode( $type->hasSchedule() ? $schedule : array() ),
			'access_mode'        => $access_mode->value,
			'is_shared'          => $is_shared ? 1 : 0,
			'individual_schedule_fixed' => GroupType::IndividualFixed === $type ? 1 : 0,
			'broadcast_url'      => $broadcast_url,
		) );

		if ( ! $id ) {
			$this->error( 'Не удалось создать группу.' );
		}

		$this->logEvents->dispatch(
			LogEvent::GroupCreated,
			new EntityChangedEvent( get_current_user_id(), OperationType::Create, EntityType::Group, $id )
		);

		$this->success( array( 'id' => $id, 'title' => $title ) );
	}

	/**
	 * Получает список активных студентов в указанной группе.
	 *
	 * @return void
	 */
	public function ajaxGetStudentsByGroup(): void {
		$this->authorize( Nonce::Manager );

		$group_id = $this->sanitizeInt( 'group_id' );

		// findActiveByGroupId() — поиск активных записей студентов в группе
		$records = $this->studentRecordRepository->findActiveByGroupId( $group_id );

		$students = array();
		foreach ( $records as $record ) {
			$person = $this->personRepository->find( $record->studentPersonId );
			$wpUser = $person?->wpUserId ? get_userdata( $person->wpUserId ) : null;
			$students[] = array(
				'id'   => $record->studentPersonId,
				'name' => $wpUser ? $wpUser->display_name : ( $person?->fullName() ?: "Person #{$record->studentPersonId}" ),
			);
		}

		$this->success( $students );
	}

	public function ajaxGetGroupStudentsDetail(): void {
		$this->authorize( Nonce::Manager );

		$group_id = $this->sanitizeInt( 'group_id' );
		$records  = $this->studentRecordRepository->findAllByGroup( $group_id );
		// Повторное зачисление создаёт новую запись; историю отчисления сохраняем,
		// но не показываем её рядом с текущим обучением того же ученика.
		$active_ids = array_fill_keys( array_map(
			fn( $r ) => $r->studentPersonId,
			array_filter( $records, fn( $r ) => EnrollmentStatus::Active === $r->status )
		), true );
		$records = array_values( array_filter( $records, fn( $r ) =>
			EnrollmentStatus::Expelled !== $r->status || ! isset( $active_ids[ $r->studentPersonId ] )
		) );

		$parent_ids = array_values( array_unique(
			array_filter( array_map( fn( $r ) => $r->parentPersonId, $records ) )
		) );
		$parent_map = $this->personRepository->findByIds( $parent_ids );

		usort( $records, function ( $a, $b ) {
			$aOrd = EnrollmentStatus::Active === $a->status ? 0 : 1;
			$bOrd = EnrollmentStatus::Active === $b->status ? 0 : 1;
			if ( $aOrd !== $bOrd ) {
				return $aOrd <=> $bOrd;
			}
			return strcmp(
				$a->snapshotLastName . ' ' . $a->snapshotFirstName,
				$b->snapshotLastName . ' ' . $b->snapshotFirstName
			);
		} );

		$active_count = count( array_filter( $records, fn( $r ) => EnrollmentStatus::Active === $r->status ) );

		$students = array_map( function ( $record ) use ( $parent_map ) {
			$parent = $parent_map[ $record->parentPersonId ] ?? null;
			return array(
				'name'        => trim( $record->snapshotLastName . ' ' . $record->snapshotFirstName . ' ' . ( $record->snapshotMiddleName ?? '' ) ),
				'parent_name' => $parent ? $parent->fullName() : '—',
				'status'      => $record->isTrial ? 'Временный доступ' : $record->status->label(),
				'status_key'  => $record->status->value,
				'contract_no' => $record->contractNo ?? '—',
			);
		}, $records );

		$this->success( array( 'active_count' => $active_count, 'students' => $students ) );
	}

	public function ajaxUpdateStudentGroup(): void {
		$this->authorize( Nonce::Manager );

		$id = $this->sanitizeInt( 'id' );
		if ( ! $id ) {
			$this->error( 'ID группы не указан.' );
		}

		$teacher_id    = $this->sanitizeInt( 'teacher_id' ) ?: null;
		$schedule_json = $this->sanitizeText( 'schedule_json' );
		$raw_entries   = is_string( $schedule_json ) ? json_decode( wp_unslash( $schedule_json ), true ) : null;
		$schedule      = array();

		if ( is_array( $raw_entries ) ) {
			$schedule = MeetingsNormalizer::normalizeList( $this->sanitizeScheduleEntries( $raw_entries ) );
		}
		$room_id = $this->primaryRoom( $schedule );

		$group = $this->groupsRepository->findById( $id );
		if ( ! $group ) {
			$this->error( 'Группа не найдена.' );
		}

		if ( (int) ( $group->self_paced_course_id ?? 0 ) > 0 ) {
			$this->error( 'Служебная группа изменяется только через настройки курса.' );
			return;
		}

		// Смена режима «по расписанию» ↔ «индивидуальная» (открытая не меняется): расписание
		// индивидуальной группы пусто, его очищает сама смена режима.
		try {
			$type = $this->submittedGroupType( $group );
			$target = $type->accessMode();
			$fields = array( 'teacher_id' => $teacher_id, 'broadcast_url' => $this->broadcastUrl() );
			if ( $type->hasSchedule() ) {
				$fields['room_id'] = $room_id;
				$fields['meetings'] = (string) wp_json_encode( $schedule );
			}
			$changed = $this->groupMode->change( $id, $target, $type, $fields );
		} catch ( \DomainException | \InvalidArgumentException $e ) {
			$this->error( $e->getMessage() );
			return;
		}

		if ( $changed ) {
			$this->logEvents->dispatch(
				LogEvent::GroupUpdated,
				new EntityChangedEvent( get_current_user_id(), OperationType::Update, EntityType::Group, $id )
			);
		}

		$this->success( array( 'id' => $id ) );
	}

	/**
	 * Пикер учеников для добавления в открытую группу (Эпик 15).
	 *
	 * Ищет по WP-пользователям роли ученика (display_name/email/login — они не
	 * шифруются, в отличие от ПДн в persons) и отфильтровывает уже активных в группе.
	 *
	 * @return void
	 */
	public function ajaxSearchStudentsForGroup(): void {
		$this->authorize( Nonce::Manager, Capability::EnrollStudent );

		$group_id = $this->sanitizeInt( 'group_id' );
		$query    = $this->sanitizeText( 'query' );

		$result = array();
		foreach ( $this->userRepository->searchByRole( UserRole::FSStudent, $query ) as $user ) {
			$person = $this->personRepository->findByWpUserId( $user->id );
			if ( null === $person ) {
				continue;
			}
			if ( $group_id && $this->studentRecordRepository->existsActive( $person->id, $group_id ) ) {
				continue;
			}
			$result[] = array(
				'person_id' => $person->id,
				'name'      => $user->displayName,
			);
		}

		$this->success( $result );
	}

	/**
	 * Лёгкая запись существующих учеников в ОТКРЫТУЮ группу (Эпик 15).
	 *
	 * Гард по режиму группы и события зачисления — в OpenGroupEnrollmentService.
	 *
	 * @return void
	 */
	public function ajaxAddStudentsToOpenGroup(): void {
		$this->authorize( Nonce::Manager, Capability::EnrollStudent );

		$group_id = $this->sanitizeInt( 'group_id' );
		$ids      = array_filter( array_map( 'intval', explode( ',', $this->sanitizeText( 'student_person_ids' ) ) ) );

		if ( ! $group_id || empty( $ids ) ) {
			$this->error( 'Не выбраны ученики.' );
		}

		try {
			$summary = $this->openGroupEnrollment->enrollMany( $ids, $group_id, get_current_user_id() );
		} catch ( \InvalidArgumentException $e ) {
			$this->error( $e->getMessage() );
			return;
		}

		$this->success( $summary );
	}

	/**
	 * Предпросмотр массового добавления: ученики предмета («направления»), которых ещё нет в группе.
	 * Ответ — ID для порционной записи через {@see self::ajaxAddStudentsToOpenGroup()} и счётчики.
	 *
	 * @return void
	 */
	public function ajaxPlanSubjectStudentsForGroup(): void {
		$this->authorize( Nonce::Manager, Capability::EnrollStudent );

		$group_id    = $this->sanitizeInt( 'group_id' );
		$subject_key = $this->requireKey( 'subject_key', error: 'Выберите предмет.' );

		if ( ! $group_id ) {
			$this->error( 'Группа не указана.' );
			return;
		}

		try {
			$plan = $this->openGroupEnrollment->planFromSubject( $subject_key, $group_id );
		} catch ( \InvalidArgumentException $e ) {
			$this->error( $e->getMessage() );
			return;
		}

		$this->success( $plan );
	}

	/** Тип на границе формы; старый транспорт access_mode/is_shared тоже проверяется. */
	private function submittedGroupType( ?object $group = null ): GroupType {
		if ( $this->hasParam( 'group_type' ) ) {
			return GroupType::tryFrom( $this->sanitizeKey( 'group_type' ) )
				?? throw new \InvalidArgumentException( 'Выберите тип группы.' );
		}
		$mode = $this->hasParam( 'access_mode' )
			? AccessMode::tryFrom( $this->sanitizeKey( 'access_mode' ) )
			: AccessMode::fromValueOrDefault( (string) ( $group->access_mode ?? '' ) );
		if ( null === $mode ) {
			throw new \InvalidArgumentException( 'Выберите тип группы.' );
		}
		$shared = $this->hasParam( 'is_shared' )
			? $this->sanitizeBool( 'is_shared' )
			: 1 === (int) ( $group->is_shared ?? 0 );
		return GroupType::fromStorage( $mode->value, $shared, ! empty( $group->individual_schedule_fixed ) );
	}

	/**
	 * Санитизирует сырые записи расписания формы к `{day,start,end}`.
	 * Канонизацию (weekday/time/duration_min) и отброс невалидных дней делает MeetingsNormalizer.
	 *
	 * @param array<mixed> $rawEntries
	 * @return array<int, array{day:string,start:string,end:string}>
	 */
	private function sanitizeScheduleEntries( array $rawEntries ): array {
		$sanitized = array();
		foreach ( $rawEntries as $entry ) {
			if ( ! is_array( $entry ) ) {
				continue;
			}
			$sanitized[] = array(
				'day'   => $this->sanitizeKeyValue( $entry['day'] ?? '' ),
				'start' => $this->sanitizeTextValue( $entry['start'] ?? '' ),
				'end'   => $this->sanitizeTextValue( $entry['end'] ?? '' ),
				'room'  => (int) ( $entry['room'] ?? 0 ),
			);
		}

		return $sanitized;
	}
}
