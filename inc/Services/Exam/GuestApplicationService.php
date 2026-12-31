<?php
/**
 * Заявка гостя на экзамен: проверка формы, лимиты, согласия, временная бронь (этап 11a.1).
 *
 * @package FS_LMS
 */

declare( strict_types=1 );

namespace Inc\Services\Exam;

use Inc\Contracts\LogEventDispatcherInterface;
use Inc\DTO\Exam\ExamGuestApplicationDTO;
use Inc\DTO\Log\Events\EntityChangedEvent;
use Inc\Enums\Exam\ExamLogAction;
use Inc\Enums\Exam\ManualResolutionKind;
use Inc\Enums\Log\EntityType;
use Inc\Enums\Log\LogEvent;
use Inc\Enums\Log\OperationType;
use Inc\DTO\Exam\ExamSourceDTO;
use Inc\DTO\RequestContextDTO;
use Inc\Enums\Access\UserRole;
use Inc\Enums\Exam\ExamOutboxEvent;
use Inc\Enums\Log\ErrorCode;
use Inc\Repositories\OptionsRepositories\UserRepository;
use Inc\Repositories\WPDBRepositories\ExamEventRepository;
use Inc\Repositories\WPDBRepositories\ExamGuestApplicationRepository;
use Inc\Repositories\WPDBRepositories\ExamParticipantRepository;
use Inc\Repositories\WPDBRepositories\ExamParticipationRepository;
use Inc\Repositories\WPDBRepositories\ExamSessionRepository;
use Inc\Services\Person\ConsentService;
use Inc\Services\Security\RateLimitService;
use Inc\Services\Shared\PluginConfig;
use Inc\Shared\CodedException;
use Inc\Shared\GuestFormException;

/**
 * Заявка гостя на экзамен: проверка формы, лимиты, согласия, временная бронь (этап 11a.1).
 *
 * **Гость — не `Person`, не ученик и не пользователь WordPress.** До оплаты участника нет: заявка хранит зашифрованный черновик формы
 * ({@see GuestParticipantMaterializer} создаёт участника при подтверждении). Школа, класс и преподаватель берутся **из источника**
 * (снимок в заявке), а не из формы: то, что прислал браузер, игнорируется. Личность = ФИО и телефон вместе ({@see GuestIdentity});
 * вторая активная заявка той же личности на проведение — конфликт без подробностей (чужих данных в ответе нет).
 *
 * Лимиты: бронь с IP — не больше `examIpHourlyLimit()` в час и `examIpActiveHoldsLimit()` одновременных; по источнику —
 * `examSourceActiveHoldsLimit()` одновременных (превышение пишет `SourceLimitExceeded`). Лимиты по IP к заявке сотрудника не применяются.
 */
class GuestApplicationService {

	public const CONSENT_PD        = 'pd_processing';
	public const CONSENT_TRANSFER  = 'pd_transfer';
	public const CONSENT_MARKETING = 'marketing';

	/** Согласия, которые форма вправе передать; любые другие ключи отбрасываются. */
	private const ALLOWED_CONSENTS = array( self::CONSENT_PD, self::CONSENT_TRANSFER, self::CONSENT_MARKETING );

	private const MAX_NAME_LENGTH      = 100;
	private const MAX_MESSENGER_LENGTH = 100;
	private const MAX_SCHOOL_LENGTH    = 255;
	private const PHONE_DIGITS         = 11;

	/** Получает идентификацию, согласия и бронь отдельно от платёжного HTTP-перехода. */
	public function __construct(
		private readonly ExamGuestApplicationRepository $applications,
		private readonly ExamParticipantRepository $participants,
		private readonly ExamParticipationRepository $participations,
		private readonly ExamEventRepository $events,
		private readonly ExamSessionRepository $sessions,
		private readonly ExamHoldService $holds,
		private readonly GuestIdentity $identity,
		private readonly ConsentService $consents,
		private readonly PluginConfig $config,
		private readonly ExamOutbox $outbox,
		private readonly RateLimitService $rateLimit,
		private readonly UserRepository $users,
		private readonly GuestParticipantMaterializer $materializer,
		private readonly ExamAccessGuard $guard,
		private readonly LogEventDispatcherInterface $logEvents,
		private readonly ExamTime $time,
	) {}

	/**
	 * Принять бронь без оплаты (подарочное посещение): запись подтверждается, оплата не требуется. Права — как у разбора оплат
	 * ({@see ExamAccessGuard::canResolvePayments()}): офис и администратор — любое проведение, преподаватель — своё. Причина обязательна.
	 *
	 * @throws CodedException Нет прав или причины, бронь не действует.
	 */
	public function acceptWithoutPayment( int $actorUserId, int $applicationId, string $reason, ?int $expectedSessionId = null, bool $teacherView = false ): ExamGuestApplicationDTO {
		$reason = trim( $reason );
		if ( '' === $reason ) {
			throw new CodedException( ErrorCode::ExamInput, 'Укажите причину.' );
		}

		$application = $this->applications->find( $applicationId );
		$event       = null !== $application ? $this->events->find( $application->eventId ) : null;
		$session = null !== $application ? $this->sessions->find( $application->sessionId ) : null;
		if ( null === $application || null === $event || null === $session || ! $this->guard->canConductGuestSession( $actorUserId, $session, $event, $teacherView ) ) {
			throw new CodedException( ErrorCode::ExamAccess, 'Заявка не найдена.' );
		}

		$accepted = $this->holds->acceptWithoutPayment( $actorUserId, $applicationId, $reason, $expectedSessionId, $teacherView );
		ExamLogAction::ApplicationAccepted->record(
			array(
				'event_id'         => $accepted->eventId,
				'session_id'       => $accepted->sessionId,
				'registration_id'  => $accepted->registrationId,
				'participation_id' => $accepted->participationId,
				'participant_id'   => $accepted->participantId,
				'actor'            => $actorUserId,
				'context'          => array( 'application_id' => $applicationId, 'reason' => $reason ),
			)
		);
		$this->logEvents->dispatch(
			LogEvent::ExamPaymentResolved,
			new EntityChangedEvent( $actorUserId, OperationType::Update, EntityType::ExamApplication, $applicationId, ManualResolutionKind::AcceptedManually->label() . ': ' . $reason )
		);

		return $accepted;
	}

	/**
	 * Ручное урегулирование оплаченной заявки «мест нет» (8.8.4): перенос в сеанс, возврат вне магазина или отметка.
	 *
	 * Права и область: офис и администратор — любое проведение, преподаватель — своё ({@see ExamAccessGuard::canResolvePayments()}).
	 * **Возврат вне магазина** не вызывает refund API WooCommerce, не меняет статус заказа и не шлёт писем: деньги возвращает сотрудник вручную;
	 * сумма обязательна. Причина обязательна всегда. Результат записывается в `exam_manual_resolutions` и в журнал.
	 *
	 * @throws CodedException Недостаточно прав, решение или сумма некорректны, заявка уже урегулирована либо перенос невозможен.
	 */
	public function resolve( int $actorUserId, int $applicationId, ManualResolutionKind $kind, ?int $sessionId, string $reason, ?string $amount ): ExamGuestApplicationDTO {
		$reason = trim( $reason );
		if ( '' === $reason ) {
			throw new CodedException( ErrorCode::ExamInput, 'Укажите причину.' );
		}
		if ( ManualResolutionKind::Pending === $kind ) {
			throw new CodedException( ErrorCode::ExamInput, 'Выберите, как урегулировать заявку.' );
		}

		$application = $this->applications->find( $applicationId );
		$event       = null !== $application ? $this->events->find( $application->eventId ) : null;
		if ( null === $application || null === $event || ! $this->guard->canResolvePayments( $actorUserId, $event ) ) {
			throw new CodedException( ErrorCode::ExamAccess, 'Заявка не найдена.' );
		}

		$normalizedAmount = null;
		if ( ManualResolutionKind::RefundedOutside === $kind ) {
			$normalizedAmount = $this->normalizeAmount( (string) $amount );
		}
		if ( ManualResolutionKind::Transferred === $kind && ( null === $sessionId || $sessionId <= 0 ) ) {
			throw new CodedException( ErrorCode::ExamInput, 'Выберите сеанс.' );
		}

		$resolved = $this->holds->resolveManually( $actorUserId, $applicationId, $kind, $sessionId, $reason, $normalizedAmount );
		ExamLogAction::ApplicationResolved->record(
			array(
				'event_id'         => $resolved->eventId,
				'session_id'       => $resolved->sessionId,
				'registration_id'  => $resolved->registrationId,
				'participation_id' => $resolved->participationId,
				'participant_id'   => $resolved->participantId,
				'actor'            => $actorUserId,
				'context'          => array_filter(
					array(
						'application_id' => $applicationId,
						'kind'           => $kind->value,
						'reason'         => $reason,
						'amount'         => $normalizedAmount,
						'target_session' => $sessionId,
					),
					static fn ( mixed $value ): bool => null !== $value
				),
			)
		);
		$this->logEvents->dispatch(
			LogEvent::ExamPaymentResolved,
			new EntityChangedEvent(
				$actorUserId,
				OperationType::Update,
				EntityType::ExamApplication,
				$applicationId,
				sprintf( '%s: %s%s', $kind->label(), $reason, null !== $normalizedAmount ? ' (' . $normalizedAmount . ' ₽)' : '' )
			)
		);

		return $resolved;
	}

	/**
	 * Сумма возврата: положительное число с копейками, формат `NNN.NN`.
	 *
	 * @throws CodedException Сумма не является положительным числом в допустимом диапазоне.
	 */
	private function normalizeAmount( string $amount ): string {
		$clean = str_replace( array( ' ', ',' ), array( '', '.' ), trim( $amount ) );
		if ( '' === $clean || ! is_numeric( $clean ) || (float) $clean <= 0 || (float) $clean > 9999999.99 ) {
			throw new CodedException( ErrorCode::ExamInput, 'Укажите сумму возврата.' );
		}

		return number_format( (float) $clean, 2, '.', '' );
	}

	/**
	 * Проверяет гостевую форму и создаёт заявку с бронью в контексте гостя или сотрудника.
	 *
	 * @param array<string, mixed> $form `last_name`, `first_name`, `middle_name?`, `phone`, `messenger`, `school` (обязательна только в открытой записи), `session_id`, `consents` (список ключей)
	 *
	 * @throws GuestFormException Ошибка поля формы или вошедший ученик/родитель (`field = cabinet`).
	 * @throws CodedException     Лимит, закрытая запись, конфликт.
	 */
	public function apply( ExamSourceDTO $source, array $form, RequestContextDTO $ctx, string $requestKey, ?int $staffUserId = null, bool $teacherView = false ): ExamGuestApplicationDTO {
		if ( null === $staffUserId ) {
			$this->assertNotCenterMember( $ctx->actorUserId );
		}

		// Открытая запись: у неё нет школы-организатора, поэтому гость обязан назвать свою. Сотрудник на площадке школу не вводит.
		$fields = $this->validate( $form, $source->isPublic() && null === $staffUserId, null === $staffUserId );

		$event = $this->events->find( $source->eventId );
		if ( ! $source->isActive || null !== $source->keyRevokedAt || null === $event || 'published' !== $event->status || ! $event->guestRegistrationEnabled ) {
			throw new CodedException( ErrorCode::ExamClosed, 'Запись закрыта.' );
		}

		$session = $this->sessions->find( $fields['session_id'] );
		// Сеанс должен быть из проведения и, если у ссылки школы задан список сеансов, входить в него (проверка сервера, а не формы).
		if ( null === $session || $session->eventId !== $event->id || ( null === $staffUserId && ! $source->allowsSession( $session->id ) ) ) {
			throw new GuestFormException( ErrorCode::ExamInput, 'Выберите дату и время.', 'session_id' );
		}
		if ( null !== $staffUserId && ! $this->guard->canConductGuestSession( $staffUserId, $session, $event, $teacherView ) ) {
			throw new CodedException( ErrorCode::ExamAccess, 'Сеанс не найден.' );
		}
		// В день экзамена гость не записывается (с 00:00 суток сеанса); сотрудник на площадке — может.
		if ( null === $staffUserId && $this->time->guestSignupClosed( $session->scheduledAt, $this->time->nowUtc() ) ) {
			throw new GuestFormException( ErrorCode::ExamClosed, 'Запись на этот сеанс закрыта. Свяжитесь с центром.', 'session_id' );
		}

		$ipHash = '' !== $ctx->ip ? $this->rateLimit->ipHash( $ctx->ip ) : '';
		$this->assertLimits( $source, $event->id, $ctx->ip, $ipHash, null !== $staffUserId );

		$consentRefs = $this->recordConsents( $fields['consents'], $ctx );
		$data        = array(
			'event_id'        => $event->id,
			'session_id'      => $session->id,
			'source_id'       => $source->id,
			'identity_hash'   => $this->identity->identityHash( $fields['last_name'], $fields['first_name'], $fields['middle_name'], $fields['phone'] ),
			'request_key'     => $requestKey,
			// Из источника, не из формы: школу, класс и преподавателя гость выбрать не может.
			// Исключение — открытая запись: у неё школы нет, поэтому гость называет её сам (поле обязательное).
			'source_snapshot' => (string) wp_json_encode(
				array(
					'school_name'  => $source->isPublic() && '' !== $fields['school'] ? $fields['school'] : $source->schoolName,
					'school_key'   => $source->isPublic() && '' !== $fields['school'] ? null : $source->schoolKey, // школа введена вручную — ключа справочника нет
					'grade'        => $source->grade,
					'teacher_name' => $source->teacherName,
					'label'        => $source->label,
					// Скидка фиксируется в снимке: правка ссылки после брони цену оформленной заявки не меняет.
					'discount_percent' => $source->effectiveDiscount(),
				)
			),
			'draft_enc'       => $this->materializer->seal(
				(string) wp_json_encode(
					array(
						'last_name'   => $fields['last_name'],
						'first_name'  => $fields['first_name'],
						'middle_name' => $fields['middle_name'],
						'phone'       => $fields['phone'],
						'messenger'   => $fields['messenger'],
					)
				)
			),
			'consent_refs'    => (string) wp_json_encode( $consentRefs ),
		);
		if ( '' !== $ipHash ) {
			$data['ip_hash'] = $ipHash;
		}
		if ( null !== $staffUserId ) {
			$data['created_by_user_id'] = $staffUserId;
		}

		$application = $this->holds->capture( $data, $this->config->examHoldMinutes(), $teacherView );

		ExamLogAction::ApplicationCaptured->record(
			array_merge(
				array(
					'event_id'       => $application->eventId,
					'session_id'     => $application->sessionId,
					'participant_id' => $application->participantId,
					'subject'        => trim( $fields['last_name'] . ' ' . $fields['first_name'] . ' ' . $fields['middle_name'] ),
					'context'        => array( 'application_id' => $application->id, 'source_id' => $source->id ),
				),
				null !== $staffUserId ? array( 'actor' => $staffUserId ) : array( 'actor_type' => 'guest', 'actor_label' => 'Гость' )
			)
		);

		return $application;
	}

	/** Участник из заявки (вызывает подтверждение оплаты через {@see GuestParticipantMaterializer}). */
	public function materializeParticipant( ExamGuestApplicationDTO $application ): int {
		return $this->materializer->materialize( $application );
	}

	/**
	 * Кандидаты на дубль для сотрудника: участники **того же проведения** с совпавшим хешем ФИО или телефона.
	 * Подсказка, а не объединение и не отказ; совпадение только по телефону — кандидат, не дубль.
	 *
	 * @return list<array{participant_id: int, participation_id: int, match: string}>
	 */
	public function duplicateCandidates( int $eventId, int $participantId ): array {
		$participant = $this->participants->find( $participantId );
		if ( null === $participant ) {
			return array();
		}

		return $this->duplicateCandidatesByHashes( $eventId, (string) $participant->nameHash, (string) $participant->phoneHash, $participantId );
	}

	/**
	 * То же по хешам введённых данных — до создания участника (добавление гостя на месте).
	 *
	 * @return list<array{participant_id: int, participation_id: int, match: string}>
	 */
	public function duplicateCandidatesByHashes( int $eventId, string $nameHash, string $phoneHash, int $excludeParticipantId = 0, ?int $actorUserId = null, bool $teacherView = false ): array {
		$found = array();
		$restricted = false;
		$event = null !== $actorUserId ? $this->events->find( $eventId ) : null;
		foreach ( $this->participations->findByEvent( $eventId ) as $participation ) {
			if ( $participation->participantId === $excludeParticipantId ) {
				continue;
			}
			$other = $this->participants->find( $participation->participantId );
			if ( null === $other ) {
				continue;
			}

			$sameName  = '' !== $nameHash && $other->nameHash === $nameHash;
			$samePhone = '' !== $phoneHash && $other->phoneHash === $phoneHash;
			if ( $sameName || $samePhone ) {
				if ( null !== $actorUserId && ( null === $event || ! $this->guard->canConductGuestParticipation( $actorUserId, $participation, $event, $teacherView ) ) ) {
					$restricted = true;
					continue;
				}
				$found[] = array(
					'participant_id'   => $other->id,
					'participation_id' => $participation->id,
					'match'            => $sameName && $samePhone ? 'both' : ( $sameName ? 'name' : 'phone' ),
				);
			}
		}

		// Сохраняем предупреждение о дубле, но не раскрываем число или личность чужих участников.
		if ( $restricted ) {
			$found[] = array( 'participant_id' => 0, 'participation_id' => 0, 'match' => 'restricted' );
		}
		return $found;
	}

	/**
	 * Хеши введённых ФИО и телефона (для проверки дублей до создания заявки).
	 *
	 * @return array{name: string, phone: string}
	 */
	public function hashesOf( string $last, string $first, string $middle, string $phone ): array {
		return array(
			'name'  => $this->identity->nameHash( $last, $first, $middle ),
			'phone' => '' === trim( $phone ) ? '' : $this->identity->phoneHash( $phone ),
		);
	}

	// ── Проверки ─────────────────────────────────────────────────────────────────────────────────────

	/**
	 * Вошедший ученик или родитель центра на гостевую форму не допускается: записаться он вправе в кабинете, где действует утверждение.
	 *
	 * @throws GuestFormException Вошедший пользователь имеет роль ученика или родителя центра.
	 */
	private function assertNotCenterMember( int $userId ): void {
		if ( $userId <= 0 ) {
			return;
		}

		$role = $this->users->getById( $userId )?->role;
		if ( UserRole::FSStudent === $role || UserRole::FSParent === $role ) {
			throw new GuestFormException( ErrorCode::ExamAccess, 'Вы уже учитесь у нас: запись на экзамен — в личном кабинете.', 'cabinet' );
		}
	}

	/**
	 * Серверная проверка формы — независимо от клиента.
	 *
	 * @param array<string, mixed> $form
	 * @param bool                 $schoolRequired Школа обязательна (гость открытой записи сам называет школу).
	 * @param bool                 $contactRequired Телефон и мессенджер обязательны при самостоятельной записи.
	 *
	 * @return array{last_name: string, first_name: string, middle_name: string, phone: string, messenger: string, school: string, session_id: int, consents: list<string>}
	 *
	 * @throws GuestFormException Поля формы некорректны, сеанс не выбран или обязательное согласие отсутствует.
	 */
	private function validate( array $form, bool $schoolRequired = false, bool $contactRequired = true ): array {
		$last      = trim( (string) ( $form['last_name'] ?? '' ) );
		$first     = trim( (string) ( $form['first_name'] ?? '' ) );
		$middle    = trim( (string) ( $form['middle_name'] ?? '' ) );
		$phone     = trim( (string) ( $form['phone'] ?? '' ) );
		$messenger = trim( (string) ( $form['messenger'] ?? '' ) );
		$school    = trim( (string) ( $form['school'] ?? '' ) );
		$sessionId = (int) ( $form['session_id'] ?? 0 );

		if ( '' === $last || mb_strlen( $last ) > self::MAX_NAME_LENGTH ) {
			throw new GuestFormException( ErrorCode::ExamInput, 'Укажите фамилию (до 100 символов).', 'last_name' );
		}
		if ( '' === $first || mb_strlen( $first ) > self::MAX_NAME_LENGTH ) {
			throw new GuestFormException( ErrorCode::ExamInput, 'Укажите имя (до 100 символов).', 'first_name' );
		}
		if ( mb_strlen( $middle ) > self::MAX_NAME_LENGTH ) {
			throw new GuestFormException( ErrorCode::ExamInput, 'Отчество слишком длинное.', 'middle_name' );
		}
		if ( ( $contactRequired || '' !== $phone ) && self::PHONE_DIGITS !== strlen( $this->identity->normalizePhone( $phone ) ) ) {
			throw new GuestFormException( ErrorCode::ExamInput, 'Укажите телефон: 11 цифр.', 'phone' );
		}
		if ( ( $contactRequired && '' === $messenger ) || mb_strlen( $messenger ) > self::MAX_MESSENGER_LENGTH ) {
			throw new GuestFormException( ErrorCode::ExamInput, 'Укажите ссылку на аккаунт или логин в мессенджере (до 100 символов).', 'messenger' );
		}
		if ( $schoolRequired && '' === $school ) {
			throw new GuestFormException( ErrorCode::ExamInput, 'Укажите школу.', 'school' );
		}
		if ( mb_strlen( $school ) > self::MAX_SCHOOL_LENGTH ) {
			throw new GuestFormException( ErrorCode::ExamInput, 'Название школы слишком длинное.', 'school' );
		}
		if ( $sessionId <= 0 ) {
			throw new GuestFormException( ErrorCode::ExamInput, 'Выберите дату и время.', 'session_id' );
		}

		$consents = array_values( array_intersect( self::ALLOWED_CONSENTS, array_map( 'strval', (array) ( $form['consents'] ?? array() ) ) ) );
		if ( $contactRequired && ! in_array( self::CONSENT_PD, $consents, true ) ) {
			throw new GuestFormException( ErrorCode::ExamConsent, 'Для записи нужно согласие на обработку персональных данных.', 'consent_' . self::CONSENT_PD );
		}
		if ( $contactRequired && ! in_array( self::CONSENT_TRANSFER, $consents, true ) ) {
			throw new GuestFormException( ErrorCode::ExamConsent, 'Для записи нужно согласие на передачу результата школе.', 'consent_' . self::CONSENT_TRANSFER );
		}

		return array(
			'last_name'   => $last,
			'first_name'  => $first,
			'middle_name' => $middle,
			'phone'       => $phone,
			'messenger'   => $messenger,
			'school'      => $school,
			'session_id'  => $sessionId,
			'consents'    => $consents,
		);
	}

	/**
	 * Лимиты брони. IP — не для заявки сотрудника (он оформляет с площадки); источник — для всех.
	 *
	 * @throws CodedException Превышен лимит брони по IP или источнику (`ExamLimit`).
	 */
	private function assertLimits( ExamSourceDTO $source, int $eventId, string $ip, string $ipHash, bool $byStaff ): void {
		if ( ! $byStaff && '' !== $ipHash ) {
			if ( $this->applications->countHeldByIp( $ipHash ) >= $this->config->examIpActiveHoldsLimit() || ! $this->rateLimit->allowExamHoldCreation( $ip, $this->config->examIpHourlyLimit() ) ) {
				throw new CodedException( ErrorCode::ExamLimit, 'Слишком много заявок с этого адреса. Обратитесь к сотруднику.' );
			}
		}

		if ( $this->applications->countHeldBySource( $source->id ) >= $this->config->examSourceActiveHoldsLimit() ) {
			$this->outbox->add(
				ExamOutboxEvent::SourceLimitExceeded,
				'source',
				$source->id,
				1,
				array(
					'event_id'  => $eventId,
					'source_id' => $source->id,
				)
			);

			throw new CodedException( ErrorCode::ExamLimit, 'Слишком много заявок по этой ссылке, обратитесь к сотруднику.' );
		}
	}

	/**
	 * Фиксирует согласия гостя и возвращает ссылки на них (`тип => ID записи согласия`).
	 *
	 * @param list<string> $types
	 *
	 * @return array<string, int>
	 *
	 * @throws \RuntimeException Согласие не удалось сохранить; заявка не должна быть принята.
	 */
	private function recordConsents( array $types, RequestContextDTO $ctx ): array {
		$refs = array();
		foreach ( $types as $type ) {
			$refs[ $type ] = $this->consents->recordSelfConsent( null, $type, $ctx );
			if ( $refs[ $type ] <= 0 ) {
				// Согласие обязано быть записано: без него обработка данных гостя незаконна, заявку не принимаем.
				throw new \RuntimeException( 'Не удалось сохранить согласие на обработку данных.' );
			}
		}

		return $refs;
	}
}
