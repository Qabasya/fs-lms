<?php
/**
 * Источники приглашений: школа, класс (9 или 11), школьный преподаватель — и пригласительная ссылка к ним (SPEC §6, §8).
 *
 * @package FS_LMS
 */

declare( strict_types=1 );

namespace Inc\Services\Exam;

use Inc\Contracts\LogEventDispatcherInterface;
use Inc\DTO\Exam\ExamEventDTO;
use Inc\DTO\Exam\ExamSourceDTO;
use Inc\DTO\Log\Events\EntityChangedEvent;
use Inc\Enums\Exam\ExamDirection;
use Inc\Enums\Exam\ExamEventStatus;
use Inc\Enums\Exam\ExamLogAction;
use Inc\Enums\Exam\ExamTokenPurpose;
use Inc\Enums\Log\EntityType;
use Inc\Enums\Log\ErrorCode;
use Inc\Enums\Log\LogEvent;
use Inc\Enums\Log\OperationType;
use Inc\Enums\Wp\PageRoutes;
use Inc\Managers\Assessment\AssessmentManager;
use Inc\Repositories\WPDBRepositories\ExamEventRepository;
use Inc\Repositories\WPDBRepositories\ExamGuestApplicationRepository;
use Inc\Repositories\WPDBRepositories\ExamSessionRepository;
use Inc\Repositories\WPDBRepositories\ExamSourceRepository;
use Inc\Shared\CodedException;
use Inc\Services\Email\EmailService;
use Inc\Shared\PluginLogger;
use Inc\Shared\Traits\TransactionRunner;

/**
 * Источники приглашений: школа, класс (9 или 11), школьный преподаватель — и пригласительная ссылка к ним (SPEC §6, §8).
 *
 * Гость попадает на форму только по ссылке источника. Ключ ссылки хранится **только** в `exam_access_tokens` (хеш), в источнике —
 * счётчик поколения и отметка отзыва. Открытый ключ существует только в ответе выдачи и перевыпуска и нигде не сохраняется.
 *
 * Каждая операция требует права на проведение (`canManageEvent`) и право `ManageExamGuests`. Выдача, перевыпуск и отзыв идут в транзакции
 * под блокировкой строки источника: два одновременных выпуска не оставят два действующих ключа. Изменения пишутся в журнал сущностей.
 */
class ExamSourceService {

	use TransactionRunner;

	/** Получает источники, ключи и гостевые сессии для согласованного управления приглашениями. */
	public function __construct(
		private readonly ExamSourceRepository $sources,
		private readonly ExamEventRepository $events,
		private readonly ExamGuestApplicationRepository $applications,
		private readonly ExamAccessGuard $guard,
		private readonly ExamAccessTokenService $tokens,
		private readonly ExamFormatRegistry $formats,
		private readonly AssessmentManager $assessments,
		private readonly LogEventDispatcherInterface $logEvents,
		private readonly ExamTime $time,
		private readonly GuestSessionService $guestSessions,
		private readonly ExamSessionRepository $sessions,
		private readonly EmailService $email,
	) {}

	/**
	 * Источники проведения для управления (включая отключённые). Ключей и хешей в ответе нет: только «ссылка есть» и поколение.
	 *
	 * @return list<array<string, mixed>>
	 *
	 * @throws CodedException Проведение отсутствует или управление его гостями недоступно пользователю.
	 */
	public function list( int $actorUserId, int $eventId ): array {
		$this->requireEvent( $actorUserId, $eventId );

		// Служебный источник открытой записи в список школ не входит: им управляет переключатель проведения.
		$schools = array_filter( $this->sources->listByEvent( $eventId ), static fn ( ExamSourceDTO $source ): bool => ! $source->isPublic() );

		$registered = $this->sources->countRegisteredByEvent( $eventId );

		return array_values( array_map( fn ( ExamSourceDTO $source ): array => $this->payload( $source, $registered[ $source->id ] ?? 0 ), $schools ) );
	}

	/**
	 * Состояние открытой записи проведения: включена ли и по какому адресу гости сами выбирают класс.
	 *
	 * @return array{enabled: bool, url: string}
	 *
	 * @throws CodedException Проведение отсутствует или управление его гостями недоступно пользователю.
	 */
	public function publicRegistration( int $actorUserId, int $eventId ): array {
		$this->requireEvent( $actorUserId, $eventId );
		$source = $this->sources->findPublicByEvent( $eventId );

		return array(
			'enabled' => null !== $source && $source->isActive,
			'url'     => PageRoutes::ExamSignup->url(),
		);
	}

	/**
	 * Включает или выключает открытую запись: гость без ссылки школы выбирает на `/exam-signup/` класс (9 — ОГЭ, 11 — ЕГЭ) и записывается сам.
	 * Служебный источник создаётся при первом включении; отчёты школам по таким гостям не формируются, данные остаются для статистики.
	 *
	 * @return array{enabled: bool, url: string}
	 *
	 * @throws CodedException Нет доступа либо не задан основной вариант проведения (от него зависит класс).
	 */
	public function setPublicRegistration( int $actorUserId, int $eventId, bool $enabled ): array {
		$event = $this->requireEvent( $actorUserId, $eventId );
		$grade = $enabled ? $this->directionOf( $event )->grade() : 0;

		$this->inTransactionWithRetry(
			function () use ( $actorUserId, $event, $enabled, $grade ): void {
				// Блокировка проведения — точка сериализации: два одновременных включения не создадут два служебных источника.
				$this->events->findForUpdate( $event->id );
				$existing = $this->sources->findPublicByEvent( $event->id );
				if ( null === $existing ) {
					if ( $enabled ) {
						$this->createPublicSource( $actorUserId, $event, $grade );
					}
					return;
				}

				$source = $this->lockSource( $existing->id, $event->id );
				$data   = array( 'is_active' => $enabled ? 1 : 0 );
				if ( $enabled ) {
					$data['grade'] = $grade;
				}
				if ( ( $source->isActive !== $enabled || ( $enabled && $source->grade !== $grade ) ) && ! $this->sources->update( $source->id, $data, $source->version ) ) {
					throw $this->stale();
				}
				$this->audit( $actorUserId, OperationType::Update, LogEvent::ExamSourceUpdated, $source->id, 'открытая запись: ' . ( $enabled ? 'включена' : 'отключена' ) );
				$this->log( ExamLogAction::PublicRegistrationToggled, $actorUserId, $event->id, $source->id, array( 'enabled' => $enabled ) );
			}
		);

		return $this->publicRegistration( $actorUserId, $event->id );
	}

	/** Создаёт служебный источник открытой записи и действующий ключ приглашения: ключ нужен только для сверки поколения сессий, гостям не отдаётся. */
	private function createPublicSource( int $actorUserId, ExamEventDTO $event, int $grade ): void {
		$now = $this->time->nowUtc();
		$id  = $this->sources->insert(
			array(
				'event_id'               => $event->id,
				'school_key'             => ExamSourceDTO::PUBLIC_KEY,
				'school_name'            => 'Открытая запись',
				'school_name_normalized' => 'открытая запись',
				'grade'                  => $grade,
				'teacher_name'           => '—',
				'label'                  => 'Открытая запись',
				'created_by_user_id'     => $actorUserId,
				'version'                => 1,
				'created_at'             => $now,
				'updated_at'             => $now,
			)
		);
		$this->tokens->issue( ExamTokenPurpose::Invitation, $id, $actorUserId );
		$this->audit( $actorUserId, OperationType::Create, LogEvent::ExamSourceCreated, $id, 'открытая запись: включена' );
		$this->log( ExamLogAction::PublicRegistrationToggled, $actorUserId, $event->id, $id, array( 'enabled' => true ) );
	}

	/**
	 * Создаёт или правит источник. Правка не меняет уже оформленные заявки: у них свой снимок источника.
	 *
	 * @param array<string, mixed> $input `school_name`, `teacher_name`, `grade`, `discount_percent?` (скидка по ссылке, 0/25/50/75/100; 100 — запись без оплаты).
	 *
	 * @throws CodedException Нет доступа, поля школы или класс некорректны либо версия источника устарела.
	 * @throws \RuntimeException Сохранённый источник не найден при повторном чтении.
	 */
	public function save( int $actorUserId, int $eventId, array $input, ?int $sourceId, ?int $expectedVersion ): ExamSourceDTO {
		$event = $this->requireEvent( $actorUserId, $eventId );

		$school  = $this->clean( (string) ( $input['school_name'] ?? '' ) );
		$teacher = $this->clean( (string) ( $input['teacher_name'] ?? '' ) );
		$grade   = (int) ( $input['grade'] ?? 0 );

		if ( '' === $school ) {
			throw new CodedException( ErrorCode::ExamInput, 'Укажите школу.' );
		}
		if ( '' === $teacher ) {
			throw new CodedException( ErrorCode::ExamInput, 'Укажите ФИО преподавателя.' );
		}
		if ( 9 !== $grade && 11 !== $grade ) {
			throw new CodedException( ErrorCode::ExamInput, 'Класс — 9 или 11.' );
		}
		$direction = $this->directionOf( $event );
		if ( $direction->grade() !== $grade ) {
			throw new CodedException( ErrorCode::ExamInput, 'Класс не соответствует направлению проведения.' );
		}

		// Ключ — только у школы из справочника; свободный ввод его не имеет и школ по похожей строке не объединяет.
		$schoolKey = trim( (string) ( $input['school_key'] ?? '' ) );
		if ( '' !== $schoolKey && 1 !== preg_match( '/^[a-z0-9_-]{1,100}$/', $schoolKey ) ) {
			throw new CodedException( ErrorCode::ExamInput, 'Некорректный ключ школы.' );
		}

		$fields = array(
			'school_key'             => '' !== $schoolKey ? $schoolKey : null,
			'school_name'            => $school,
			'school_name_normalized' => mb_strtolower( $school ),
			'grade'                  => $grade,
			'teacher_name'           => $teacher,
			'label'                  => $school . ', ' . $grade . ' класс',
		);
		if ( array_key_exists( 'teacher_email', $input ) ) {
			$email = trim( (string) $input['teacher_email'] );
			if ( '' !== $email && ( strlen( $email ) > 254 || ! filter_var( $email, FILTER_VALIDATE_EMAIL ) ) ) {
				throw new CodedException( ErrorCode::ExamInput, 'Укажите корректный email преподавателя.' );
			}
			$fields['teacher_email'] = '' !== $email ? $email : null;
		}
		// Скидка по ссылке: меняется только когда поле прислано (правка без него не сбрасывает её).
		if ( array_key_exists( 'discount_percent', $input ) ) {
			$discount = (int) $input['discount_percent'];
			if ( ! in_array( $discount, ExamSourceDTO::DISCOUNT_STEPS, true ) ) {
				throw new CodedException( ErrorCode::ExamInput, 'Выберите скидку из списка.' );
			}
			$fields['discount_percent'] = $discount;
		}
		// Сеансы ссылки: меняются только когда поле прислано; пустой список снимает ограничение (все сеансы).
		if ( array_key_exists( 'session_ids', $input ) ) {
			$fields['session_ids'] = $this->encodeSessionIds( $eventId, (array) $input['session_ids'] );
		}

		if ( null === $sourceId ) {
			$now = $this->time->nowUtc();
			$id  = $this->sources->insert(
				array_merge(
					$fields,
					array(
						'event_id'           => $eventId,
						'created_by_user_id' => $actorUserId,
						'version'            => 1,
						'created_at'         => $now,
						'updated_at'         => $now,
					)
				)
			);
			$this->audit( $actorUserId, OperationType::Create, LogEvent::ExamSourceCreated, $id, $school );
			$this->log( ExamLogAction::SourceSaved, $actorUserId, $eventId, $id, array( 'created' => true, 'school' => $school ) );

			// Ссылка выдаётся сразу: отдельного шага «Создать ссылку» нет.
			$this->issueLink( $actorUserId, $id );

			return $this->reload( $id );
		}

		if ( null === $expectedVersion ) {
			throw $this->stale();
		}

		return $this->inTransactionWithRetry(
			function () use ( $actorUserId, $eventId, $sourceId, $fields, $expectedVersion ): ExamSourceDTO {
				$source = $this->lockSource( $sourceId, $eventId );
				if ( $source->version !== $expectedVersion || ! $this->sources->update( $sourceId, $fields, $expectedVersion ) ) {
						throw $this->stale();
				}
				$this->audit( $actorUserId, OperationType::Update, LogEvent::ExamSourceUpdated, $sourceId, $source->schoolName );
				$this->log(
					ExamLogAction::SourceSaved,
					$actorUserId,
					$eventId,
					$sourceId,
					array(
						'created' => false,
						'school'  => $source->schoolName,
						'changes' => $this->changes(
							array(
								'school_name'      => array( $source->schoolName, $fields['school_name'] ),
								'teacher_name'     => array( $source->teacherName, $fields['teacher_name'] ),
								'grade'            => array( $source->grade, $fields['grade'] ),
								'discount_percent' => array( $source->discountPercent, $fields['discount_percent'] ?? $source->discountPercent ),
								'session_ids'      => array( implode( ',', $source->allowedSessionIds ?? array() ), array_key_exists( 'session_ids', $fields ) ? implode( ',', json_decode( (string) $fields['session_ids'], true ) ?: array() ) : implode( ',', $source->allowedSessionIds ?? array() ) ),
							)
						),
					)
				);

				return $this->reload( $sourceId );
			}
		);
	}

	/** Reserve the current invitation under the source lock, then send outside the transaction. */
	public function sendInvitation( int $actor, int $sourceId, int $version, int $generation, string $recipient ): array {
		$eventId = $this->eventIdOf( $actor, $sourceId );
		$event = $this->requireEvent( $actor, $eventId );
		if ( ExamEventStatus::Published->value !== $event->status || ! $event->guestRegistrationEnabled || ( $event->registrationClosesAt && $event->registrationClosesAt <= $this->time->nowUtc() ) ) {
			throw new CodedException( ErrorCode::ExamState, 'Запись на это проведение недоступна.' );
		}
		$claim = $this->inTransactionWithRetry( function () use ( $actor, $sourceId, $eventId, $version, $generation, $recipient ): array {
			$source = $this->lockSource( $sourceId, $eventId );
			if ( ! $source->isActive || $source->keyGeneration !== $generation || $source->teacherEmail !== $recipient || ! filter_var( $recipient, FILTER_VALIDATE_EMAIL ) || ! $this->tokens->hasActive( ExamTokenPurpose::Invitation, $sourceId ) ) {
				throw new CodedException( ErrorCode::ExamState, 'Адресат или ссылка изменились. Обновите список.' );
			}
			$previous = $this->mailStatus( $source );
			if ( in_array( $previous['status'], array( 'sent', 'sending' ), true ) ) {
				return array( 'done' => $previous );
			}
			if ( $source->version !== $version ) {
				throw $this->stale();
			}
			$url = $this->storedUrl( $sourceId );
			if ( '' === $url ) {
				throw new CodedException( ErrorCode::ExamState, 'Перевыпустите ссылку приглашения.' );
			}
			$state = array( 'status' => 'sending', 'generation' => $generation, 'email' => $recipient, 'at' => $this->time->nowUtc(), 'actor' => $actor, 'claim' => $source->version );
			if ( ! $this->sources->update( $sourceId, array( 'invitation_mail' => wp_json_encode( $state ) ), $source->version ) ) {
				throw $this->stale();
			}
			return array( 'state' => $state, 'url' => $url, 'teacher' => $source->teacherName, 'grade' => $source->grade );
		} );
		if ( isset( $claim['done'] ) ) {
			return $claim['done'];
		}
		$state = $claim['state'];
		try {
			$state['status'] = $this->email->sendExamInvitation( $recipient, $event->title, $claim['teacher'], $claim['grade'], $claim['url'] ) ? 'sent' : 'failed';
		} catch ( \Throwable $error ) {
			$state['status'] = 'unknown';
			PluginLogger::exception( 'ExamInvitation', $error, array( 'source_id' => $sourceId ) );
		}
		$state['at'] = $this->time->nowUtc();
		$this->inTransactionWithRetry( function () use ( $sourceId, $eventId, $state ): void {
			$source = $this->lockSource( $sourceId, $eventId );
			if ( ( $source->invitationMail['claim'] ?? null ) === $state['claim'] && ! $this->sources->update( $sourceId, array( 'invitation_mail' => wp_json_encode( $state ) ), $source->version ) ) {
				throw $this->stale();
			}
		} );
		$this->log( ExamLogAction::SourceInvitationMailed, $actor, $eventId, $sourceId, array( 'status' => $state['status'], 'generation' => $generation ) );
		return array( 'status' => $state['status'], 'at' => $state['at'] );
	}

	private function mailStatus( ExamSourceDTO $source ): array {
		$state = $source->invitationMail;
		if ( ( $state['generation'] ?? null ) !== $source->keyGeneration || ( $state['email'] ?? null ) !== $source->teacherEmail ) {
			return array( 'status' => 'unsent', 'at' => null );
		}
		$status = (string) ( $state['status'] ?? 'unsent' );
		$at = (string) ( $state['at'] ?? '' );
		if ( 'sending' === $status && strtotime( $at . ' UTC' ) < strtotime( $this->time->nowUtc() . ' UTC' ) - 600 ) {
			$status = 'unknown';
		}
		return array( 'status' => $status, 'at' => $at );
	}

	/**
	 * Выдаёт первую ссылку источника. Если действующая ссылка уже есть — отказ: старую ссылку заменяет только {@see reissueLink()}
	 * с подтверждением, чтобы случайный повторный клик не отозвал ссылку, уже отправленную школе.
	 *
	 * @return string Адрес формы с ключом — единственный раз.
	 *
	 * @throws CodedException Источник недоступен или действующая ссылка уже существует.
	 */
	public function issueLink( int $actorUserId, int $sourceId ): string {
		$eventId = $this->eventIdOf( $actorUserId, $sourceId );

		return $this->inTransactionWithRetry(
			function () use ( $actorUserId, $sourceId, $eventId ): string {
				$source = $this->lockSource( $sourceId, $eventId );
				if ( $this->tokens->hasActive( ExamTokenPurpose::Invitation, $sourceId ) ) {
						throw new CodedException( ErrorCode::ExamState, 'Ссылка уже создана: чтобы заменить её, перевыпустите.' );
				}

				return $this->publishKey( $actorUserId, $source, 'ссылка создана', ExamLogAction::SourceLinkIssued );
			}
		);
	}

	/**
	 * Заменяет ссылку: прежний ключ отзывается сразу, поколение растёт — открытые по старой ссылке формы теряют доступ.
	 * Оплаченные записи и действующие брони не затрагиваются.
	 *
	 * @return string Адрес формы с новым ключом — единственный раз.
	 *
	 * @throws CodedException Источник отсутствует, принадлежит другому проведению или недоступен пользователю.
	 */
	public function reissueLink( int $actorUserId, int $sourceId ): string {
		$eventId = $this->eventIdOf( $actorUserId, $sourceId );

		return $this->inTransactionWithRetry(
			function () use ( $actorUserId, $sourceId, $eventId ): string {
				$source = $this->lockSource( $sourceId, $eventId );

				return $this->publishKey( $actorUserId, $source, 'ссылка перевыпущена', ExamLogAction::SourceLinkReissued );
			}
		);
	}

	/**
	 * Отзывает ссылку без выпуска новой: новые заявки по ней невозможны, оплаченные записи и действующие брони остаются.
	 *
	 * @throws CodedException Источник отсутствует, принадлежит другому проведению или недоступен пользователю.
	 */
	public function revokeLink( int $actorUserId, int $sourceId ): void {
		$eventId = $this->eventIdOf( $actorUserId, $sourceId );

		$this->inTransactionWithRetry(
			function () use ( $actorUserId, $sourceId, $eventId ): void {
				$source = $this->lockSource( $sourceId, $eventId );
				$this->tokens->revoke( ExamTokenPurpose::Invitation, $sourceId );
				$this->guestSessions->revokeBySource( $sourceId );
				$this->sources->setKeyRevokedAt( $sourceId, $this->time->nowUtc() );
				$this->audit( $actorUserId, OperationType::Update, LogEvent::ExamSourceUpdated, $sourceId, $source->schoolName . ': ссылка отозвана' );
				$this->log( ExamLogAction::SourceLinkRevoked, $actorUserId, $eventId, $sourceId, array( 'school' => $source->schoolName ) );
			}
		);
	}

	/**
	 * Удаляет источник вместе со ссылкой (удаление предназначено для тестовых ссылок).
	 * Источник с действующими данными (открытая заявка, действующая запись, школьный отчёт) не удаляется; отменённые и истёкшие заявки и записи не мешают.
	 *
	 * @throws CodedException Источник недоступен или на него есть ссылки из заявок, записей или отчётов.
	 */
	public function deleteSource( int $actorUserId, int $sourceId ): void {
		$eventId = $this->eventIdOf( $actorUserId, $sourceId );

		$this->inTransactionWithRetry(
			function () use ( $actorUserId, $sourceId, $eventId ): void {
				$source = $this->lockSource( $sourceId, $eventId );
				if ( $this->sources->hasLiveReferences( $sourceId ) ) {
					throw new CodedException( ErrorCode::ExamState, 'По этой ссылке есть действующие заявки, записи или школьные отчёты, поэтому удалить её нельзя. Отмените записи или дождитесь окончания брони.' );
				}
				// Ссылка гаснет вместе с источником: отдельный отзыв перед удалением не нужен.
				$this->tokens->revoke( ExamTokenPurpose::Invitation, $sourceId );
				$this->guestSessions->revokeBySource( $sourceId );
				$this->sources->delete( $sourceId );
				$this->audit( $actorUserId, OperationType::Delete, LogEvent::ExamSourceDeleted, $sourceId, $source->schoolName );
				$this->log( ExamLogAction::SourceDeleted, $actorUserId, $eventId, $sourceId, array( 'school' => $source->schoolName ) );
			}
		);
	}

	/**
	 * Включает или отключает источник (отключённый новых заявок не принимает).
	 *
	 * @throws CodedException Источник недоступен либо его версия изменилась до обновления.
	 */
	public function setActive( int $actorUserId, int $sourceId, bool $active ): void {
		$eventId = $this->eventIdOf( $actorUserId, $sourceId );

		$this->inTransactionWithRetry(
			function () use ( $actorUserId, $sourceId, $eventId, $active ): void {
				$source = $this->lockSource( $sourceId, $eventId );
				if ( $source->isActive !== $active && ! $this->sources->update( $sourceId, array( 'is_active' => $active ? 1 : 0 ), $source->version ) ) {
						throw $this->stale();
				}
				$this->audit( $actorUserId, OperationType::Update, LogEvent::ExamSourceUpdated, $sourceId, $source->schoolName . ( $active ? ': включён' : ': отключён' ) );
				$this->log( ExamLogAction::SourceToggled, $actorUserId, $eventId, $sourceId, array( 'active' => $active, 'school' => $source->schoolName ) );
			}
		);
	}

	// ---------------------------------------------------------------------------------------------------------------------------------

	/** Выпускает ключ под блокировкой источника: прежний отзывается, поколение растёт, отметка отзыва снимается. */
	private function publishKey( int $actorUserId, ExamSourceDTO $source, string $auditNote, ExamLogAction $logAction ): string {
		$event = $this->events->find( $source->eventId );
		$plain = $this->tokens->issue( ExamTokenPurpose::Invitation, $source->id, $actorUserId, $event?->registrationClosesAt );
		// Открытые по прежней ссылке формы после обновления страницы дают 404.
		$this->guestSessions->revokeBySource( $source->id );
		$this->sources->bumpGeneration( $source->id );
		$this->sources->setKeyRevokedAt( $source->id, null );
		$this->audit( $actorUserId, OperationType::Update, LogEvent::ExamSourceUpdated, $source->id, $source->schoolName . ': ' . $auditNote );
		$this->log( $logAction, $actorUserId, $source->eventId, $source->id, array( 'school' => $source->schoolName ) );

		return $this->signupUrl( $plain );
	}

	/** Адрес ссылки действующего приглашения из зашифрованного ключа; пусто — ключа нет (ссылка выпущена до хранения или нет ключа шифрования). */
	private function storedUrl( int $sourceId ): string {
		$plain = $this->tokens->invitationKey( $sourceId );

		return null !== $plain ? $this->signupUrl( $plain ) : '';
	}

	/** Адрес формы гостя с ключом. Единственное место, где собирается ссылка. */
	private function signupUrl( string $plain ): string {
		return (string) add_query_arg( array( 'k' => $plain ), PageRoutes::ExamSignup->url() );
	}

	/**
	 * Готовит публичные поля источника для кабинета, не включая секрет ссылки.
	 *
	 * @return array<string, mixed>
	 */
	private function payload( ExamSourceDTO $source, int $registered = 0 ): array {
		return array(
			'id'           => $source->id,
			'school_name'  => $source->schoolName,
			'school_key'   => (string) ( $source->schoolKey ?? '' ),
			'teacher_name' => $source->teacherName,
			'teacher_email' => $source->teacherEmail,
			'invitation_mail' => $this->mailStatus( $source ),
			'grade'        => $source->grade,
			'is_active'    => $source->isActive,
			'discount_percent' => $source->effectiveDiscount(),
			'revoked'      => null !== $source->keyRevokedAt,
			'has_link'     => $this->tokens->hasActive( ExamTokenPurpose::Invitation, $source->id ),
			'url'          => $this->storedUrl( $source->id ),
			'generation'   => $source->keyGeneration,
			'active_holds' => $this->applications->countHeldBySource( $source->id ),
			'registered'   => $registered,
			'session_ids'  => $source->allowedSessionIds ?? array(),
			'version'      => $source->version,
		);
	}

	/**
	 * Сеансы ссылки в виде JSON для хранения: чужие и несуществующие сеансы отбрасываются, пустой список — `null` (все сеансы).
	 *
	 * @param array<int|string, mixed> $ids
	 */
	private function encodeSessionIds( int $eventId, array $ids ): ?string {
		$own = array_map( static fn ( $session ): int => $session->id, $this->sessions->findByEvent( $eventId ) );
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $ids ), static fn ( int $id ): bool => in_array( $id, $own, true ) ) ) );
		sort( $ids );

		return array() === $ids ? null : (string) wp_json_encode( $ids );
	}

	/**
	 * Направление проведения — направление формата его основного варианта: от него зависит допустимый класс.
	 *
	 * @throws CodedException Не задан основной вариант с известным направлением экзамена.
	 */
	private function directionOf( ExamEventDTO $event ): ExamDirection {
		$assessment = null !== $event->defaultAssessmentId ? $this->assessments->get( $event->defaultAssessmentId ) : null;
		$format     = null !== $assessment ? $this->formats->for( $assessment->kind, $assessment->subjectKey ) : null;
		if ( null === $format ) {
			throw new CodedException( ErrorCode::ExamInput, 'Выберите основной вариант проведения: от него зависит класс.' );
		}

		return $format->direction;
	}

	/**
	 * Проведение, которым пользователь вправе управлять, плюс право на гостей.
	 *
	 * @throws CodedException Проведение отсутствует или пользователь не вправе управлять его гостями.
	 */
	private function requireEvent( int $actorUserId, int $eventId ): ExamEventDTO {
		$event = $this->events->find( $eventId );
		if ( null === $event || ! $this->guard->canManageEventGuests( $actorUserId, $event ) ) {
			throw new CodedException( ErrorCode::ExamAccess, 'Нет доступа к этому проведению.' );
		}

		return $event;
	}

	/**
	 * Проведение источника, прочитанное до транзакции (для проверки права и порядка блокировок).
	 *
	 * @throws CodedException Источник отсутствует или его проведение недоступно пользователю.
	 */
	private function eventIdOf( int $actorUserId, int $sourceId ): int {
		$source = $this->sources->find( $sourceId );
		if ( null === $source ) {
			throw new CodedException( ErrorCode::ExamAccess, 'Источник не найден.' );
		}
		if ( $source->isPublic() ) {
			throw new CodedException( ErrorCode::ExamState, 'Открытая запись включается переключателем в настройках проведения.' );
		}
		$this->requireEvent( $actorUserId, $source->eventId );

		return $source->eventId;
	}

	/**
	 * Блокирующее чтение источника — первый оператор транзакции.
	 *
	 * @throws CodedException Источник отсутствует либо больше не относится к ожидаемому проведению.
	 */
	private function lockSource( int $sourceId, int $eventId ): ExamSourceDTO {
		$source = $this->sources->findForUpdate( $sourceId );
		if ( null === $source || $source->eventId !== $eventId ) {
			throw new CodedException( ErrorCode::ExamAccess, 'Источник не найден.' );
		}

		return $source;
	}

	/**
	 * Перечитывает источник после изменения.
	 *
	 * @throws \RuntimeException Если сохранённый источник не найден.
	 */
	private function reload( int $sourceId ): ExamSourceDTO {
		$source = $this->sources->find( $sourceId );
		if ( null === $source ) {
			throw new \RuntimeException( 'Источник не найден после сохранения.' );
		}

		return $source;
	}

	/**
	 * Сообщает о действии с источником записи в журнал «Экзамены»: источник — в контексте, у журнала своей колонки для него нет.
	 *
	 * @param array<string, mixed> $context
	 */
	private function log( ExamLogAction $action, int $actorUserId, int $eventId, int $sourceId, array $context = array() ): void {
		$action->record(
			array(
				'event_id' => $eventId,
				'actor'    => $actorUserId,
				'context'  => array_merge( array( 'source_id' => $sourceId ), $context ),
			)
		);
	}

	/**
	 * Что изменилось при сохранении: поле → [было, стало], только различающиеся пары. Для журнала «Экзамены».
	 *
	 * @param array<string, array{0: mixed, 1: mixed}> $pairs
	 *
	 * @return array<string, array{0: mixed, 1: mixed}>
	 */
	private function changes( array $pairs ): array {
		return array_filter( $pairs, static fn ( array $pair ): bool => (string) $pair[0] !== (string) $pair[1] );
	}

	/**
	 * Публикует изменение источника через общий диспетчер журнала.
	 */
	private function audit( int $actorUserId, OperationType $operation, LogEvent $event, int $sourceId, string $label ): void {
		$this->logEvents->dispatch( $event, new EntityChangedEvent( $actorUserId, $operation, EntityType::ExamSource, $sourceId, $label ) );
	}

	/**
	 * Создаёт отказ устаревшей версии источника для повторного открытия формы.
	 */
	private function stale(): CodedException {
		return new CodedException( ErrorCode::ExamStale, 'Данные изменились: обновите страницу и повторите.' );
	}

	/** Строка из формы: края обрезаны, внутренние пробелы схлопнуты. */
	private function clean( string $value ): string {
		return trim( (string) preg_replace( '/\s+/u', ' ', $value ) );
	}
}
