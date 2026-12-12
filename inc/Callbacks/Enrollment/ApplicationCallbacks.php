<?php

declare( strict_types=1 );

namespace Inc\Callbacks\Enrollment;

use Inc\Enums\Person\ConsentType;
use Inc\Core\BaseController;
use Inc\DTO\Application\ApplicationInputDTO;
use Inc\DTO\Application\ApplyTrackInputDTO;
use Inc\DTO\Application\JoinTrackInputDTO;
use Inc\DTO\Enrollment\StudentDataDTO;
use Inc\DTO\Person\ParentSubmissionInputDTO;
use Inc\Enums\Enrollment\ApplicationStatus;
use Inc\Enums\Enrollment\ApplyFormEvent;
use Inc\Enums\Enrollment\JoinFormEvent;
use Inc\Enums\Enrollment\JoinFormType;
use Inc\Enums\Log\ErrorCode;
use Inc\Enums\Auth\AuthAction;
use Inc\Enums\Auth\AuthResult;
use Inc\Enums\Auth\CaptchaFailure;
use Inc\Enums\Auth\CaptchaScope;
use Inc\Enums\Wp\Nonce;
use Inc\Repositories\OptionsRepositories\SubjectRepository;
use Inc\Repositories\WPDBRepositories\ApplicationRepository;
use Inc\Repositories\WPDBRepositories\PersonDocumentsRepository;
use Inc\Services\Exam\ApplyPrefillLinkService;
use Inc\Services\Application\ApplicationService;
use Inc\Services\Application\ApplyFormTrackingService;
use Inc\Services\Application\JoinCodeService;
use Inc\Services\Application\JoinFormTrackingService;
use Inc\Services\Application\LoginAvailabilityService;
use Inc\Services\Captcha\CaptchaService;
use Inc\Services\Email\EmailOtpService;
use Inc\Services\Log\AuthLogWriter;
use Inc\Services\Security\FormGuardService;
use Inc\Services\Security\PiiCryptoService;
use Inc\Services\Security\RateLimitService;
use Inc\Services\Shared\PluginConfig;
use Inc\Shared\Traits\RequestContextProvider;
use Inc\Shared\Traits\Sanitizer;

/**
 * Class ApplicationCallbacks
 *
 * AJAX-коллбеки публичной формы зачисления (двухэтапный OTP-флоу).
 *
 * @package Inc\Callbacks
 *
 * ### Основные обязанности:
 *
 * 1. **Подготовка JOIN-страницы** — валидация кода, расшифровка данных ученика.
 * 2. **Шаг A (OTP)** — отправка одноразового кода на email.
 * 3. **Шаг B (создание заявки)** — верификация OTP и создание заявки в БД.
 * 4. **Отправка данных родителя** — заполнение анкеты по JOIN-ссылке.
 *
 * ### Архитектурная роль:
 *
 * Делегирует бизнес-логику ApplicationService, EmailOtpService, CaptchaService и др.
 * Реализует двухэтапный процесс создания заявки с OTP-подтверждением email.
 */
class ApplicationCallbacks extends BaseController {

	use Sanitizer;
	// IP — как у входа (с учётом fs_lms_trusted_proxies), чтобы лимиты и белые IP видели один адрес.
	use RequestContextProvider;

	/**
	 * Конструктор коллбеков.
	 *
	 * @param ApplicationService   $applicationService    Сервис работы с заявками
	 * @param EmailOtpService      $emailOtpService       Сервис OTP-кодов
	 * @param CaptchaService       $captchaService        Сервис капчи
	 * @param RateLimitService     $rateLimitService      Сервис ограничения запросов
	 * @param JoinCodeService      $joinCodeService       Сервис JOIN-кодов
	 * @param ApplicationRepository $applicationRepository Репозиторий заявок
	 * @param PiiCryptoService     $crypto                Сервис шифрования PII
	 */
	public function __construct(
		private readonly ApplicationService           $applicationService,
		private readonly EmailOtpService              $emailOtpService,
		private readonly CaptchaService               $captchaService,
		private readonly RateLimitService             $rateLimitService,
		private readonly JoinCodeService              $joinCodeService,
		private readonly ApplicationRepository        $applicationRepository,
		private readonly PiiCryptoService             $crypto,
		private readonly AuthLogWriter                $authLog,
		private readonly PluginConfig                 $pluginConfig,
		private readonly FormGuardService             $formGuard,
		private readonly PersonDocumentsRepository    $personDocumentsRepository,
		private readonly SubjectRepository            $subjects,
		private readonly LoginAvailabilityService     $logins,
		private readonly JoinFormTrackingService      $joinTracking,
		private readonly ApplyFormTrackingService     $applyTracking,
		private readonly ApplyPrefillLinkService      $prefillLinks,
	) {
		parent::__construct();
	}

	/**
	 * Валидирует JOIN-код, расшифровывает данные ученика и передаёт их
	 * в шаблон через set_query_var. Возвращает false с пояснением для страницы недоступной ссылки.
	 *
	 * @return bool
	 */
	public function prepareJoinPage(): bool {
		// get_query_var() — получает кастомный параметр из URL
		$code = get_query_var( 'fs_lms_join_code', '' );
		set_query_var( 'fs_lms_link_message', 'Эта ссылка недействительна или больше не доступна. Обратитесь к администратору за новой ссылкой.' );

		// Тестовый дебаг-режим: /lms/join/000 → тестовые данные без БД
		if ( $this->pluginConfig->isTestEnv() && '000' === $code ) {
			set_query_var( 'fs_lms_student_data', StudentDataDTO::fromArray( array(
				'full_name'  => 'Тестов Тест Тестович',
				'birth_date' => '2010-05-15',
				'school'     => 'Тестовая школа №1',
				'grade'      => 7,
				'email'      => 'test-student@example.com',
				'phone'      => '+78005553535',
			) ) );
			set_query_var( 'fs_lms_join_code',     $code );
			set_query_var( 'fs_lms_app_id',        0 );
			if ( ! $this->prepareParentConsent() ) {
				return false;
			}
			set_query_var( 'fs_lms_parent_data',   null );
			set_query_var( 'fs_lms_parent_locked', false );
			set_query_var( 'fs_lms_join_visit',    '' );
			return true;
		}

		// Проверка формата JOIN-кода
		if ( '' === $code || ! $this->joinCodeService->isValidFormat( $code ) ) {
			return false;
		}

		$hash = $this->joinCodeService->hash( $code );
		$app  = $this->applicationRepository->findByJoinCodeHash( $hash );

		// Заявка должна существовать и находиться в статусе ожидания родителя
		if ( null === $app ) {
			return false;
		}
		if ( ApplicationStatus::Expired === $app->status || ( ApplicationStatus::PendingParent === $app->status && ( $this->joinCodeService->isExpired( $app->joinCodeExpiresAt ) || $this->joinCodeService->isExpired( $app->expiresAt ) ) ) ) {
			set_query_var( 'fs_lms_link_message', 'Срок действия ссылки истёк. Пожалуйста, обратитесь к администратору, чтобы получить новую ссылку.' );
			return false;
		}
		if ( ApplicationStatus::PendingParent !== $app->status ) {
			if ( in_array( $app->status, array( ApplicationStatus::ReadyForReview, ApplicationStatus::Enrolling, ApplicationStatus::Converted ), true ) ) {
				set_query_var( 'fs_lms_link_message', 'Анкета по этой ссылке уже отправлена. Повторно заполнять её не нужно. Если требуется изменить данные, обратитесь к администратору.' );
			}
			return false;
		}

		$offer = JoinFormType::Offer === $app->joinFormType;
		set_query_var( 'fs_lms_join_offer', $offer );
		if ( $offer ) {
			try {
				$version = $this->applicationService->offerVersion();
				set_query_var( 'fs_lms_offer_version', $version );
				set_query_var( 'fs_lms_offer_url', $this->resolveConsentUrl( ConsentType::PublicOffer->value, $version ) );
				set_query_var( 'fs_lms_join_subject', $this->subjects->getByKey( $app->subjectKey ?? '' )?->name ?? '' );
			} catch ( \RuntimeException $e ) {
				return false;
			}
		}

		try {
			// Расшифровка и декодирование данных ученика
			$decoded = json_decode( $this->crypto->decrypt( $app->studentDataEnc ), true ) ?? array();

			// Для восстановленных заявок (привязан существующий ученик) накладываем
			// актуальные PII из person_documents поверх снапшота: снапшот мог быть
			// сделан до того, как админ дозаполнил данные (например, паспорт).
			if ( ! $offer && null !== $app->studentPersonId ) {
				$decoded = $this->overlayLiveStudentDocs( $app->studentPersonId, $decoded );
			}

			if ( $offer ) {
				unset( $decoded['doc_type'], $decoded['doc_number'], $decoded['inn'] );
			}
			$studentData = StudentDataDTO::fromArray( $decoded );
		} catch ( \Throwable $e ) {
			return false;
		}

		// Логируем факт просмотра ссылки; визит связывает его с событиями формы из браузера
		$visit = $this->joinTracking->newVisit();
		$this->joinTracking->recordOpened( $app->id, $visit, $this->requestContext()->userAgent );

		// Если родитель уже назначен — расшифровываем его данные для предзаполнения формы
		$parentData   = null;
		$parentLocked = false;
		if ( $app->parentPersonId !== null && ! empty( $app->parentDataEnc ) ) {
			try {
				$parentData   = json_decode( $this->crypto->decrypt( $app->parentDataEnc ), true ) ?? array();
				$parentLocked = true;
				if ( $offer ) {
					unset( $parentData['doc_type'], $parentData['doc_number'], $parentData['doc_issued_by'], $parentData['doc_issued_date'], $parentData['inn'], $parentData['birth_date'] );
				}
			} catch ( \Throwable ) {
				$parentData = null;
			}
		}

		if ( ! $this->prepareParentConsent() ) {
			return false;
		}

		// Передаём данные в шаблон через query vars
		set_query_var( 'fs_lms_student_data',  $studentData );
		set_query_var( 'fs_lms_join_code',     $code );
		set_query_var( 'fs_lms_app_id',        $app->id );
		set_query_var( 'fs_lms_parent_data',   $parentData );
		set_query_var( 'fs_lms_parent_locked', $parentLocked );
		set_query_var( 'fs_lms_join_visit',    $visit );

		return true;
	}

	/**
	 * Событие формы родителя от браузера (join-tracking.js) — в журнал «Зачисления».
	 *
	 * Ответ всегда успешный и пустой: трекинг не должен ничего сообщать о заявке
	 * и ничего ломать на странице.
	 *
	 * @return void
	 */
	public function ajaxTrackJoinForm(): void {
		Nonce::JoinTrack->verify();

		$event = JoinFormEvent::tryFrom( $this->sanitizeKey( 'event' ) );
		$code  = $this->sanitizeText( 'join_code' );

		if (
			null === $event
			|| ! $this->joinCodeService->isValidFormat( $code )
			|| ! $this->rateLimitService->allowJoinTrack( $this->requestContext()->ip )
		) {
			$this->success();
		}

		$this->joinTracking->track( new JoinTrackInputDTO(
			joinCode: $code,
			event:    $event,
			visit:    substr( $this->sanitizeKey( 'visit' ), 0, 16 ),
			fields:   array_slice( $this->sanitizeKeyList( 'fields' ), 0, 30 ),
			filled:   max( 0, $this->sanitizeInt( 'filled' ) ),
			total:    max( 0, $this->sanitizeInt( 'total' ) ),
			seconds:  max( 0, $this->sanitizeInt( 'seconds' ) ),
			submits:  max( 0, $this->sanitizeInt( 'submits' ) ),
			message:  $this->joinTracking->clipMessage( $this->sanitizeText( 'message' ) ),
		) );

		$this->success();
	}

	/**
	 * Событие формы заявки от браузера (apply-tracking.js) — в журнал «Аутентификация».
	 *
	 * Ответ всегда успешный и пустой: трекинг ничего не сообщает и ничего не ломает.
	 *
	 * @return void
	 */
	public function ajaxTrackApplyForm(): void {
		Nonce::ApplyTrack->verify();

		$event = ApplyFormEvent::tryFrom( $this->sanitizeKey( 'event' ) );

		if ( null === $event || ! $this->rateLimitService->allowApplyTrack( $this->requestContext()->ip ) ) {
			$this->success();
		}

		$this->applyTracking->track( new ApplyTrackInputDTO(
			event:   $event,
			visit:   substr( $this->sanitizeKey( 'visit' ), 0, 16 ),
			stage:   'otp' === $this->sanitizeKey( 'stage' ) ? 'otp' : 'form',
			fields:  array_slice( $this->sanitizeKeyList( 'fields' ), 0, 30 ),
			filled:  max( 0, $this->sanitizeInt( 'filled' ) ),
			total:   max( 0, $this->sanitizeInt( 'total' ) ),
			seconds: max( 0, $this->sanitizeInt( 'seconds' ) ),
			submits: max( 0, $this->sanitizeInt( 'submits' ) ),
			message: $this->applyTracking->clipMessage( $this->sanitizeText( 'message' ) ),
			captcha: CaptchaFailure::tryFrom( $this->sanitizeKey( 'captcha' ) ),
		) );

		$this->success();
	}

	/**
	 * Накладывает актуальные PII ученика из person_documents поверх данных снапшота заявки.
	 *
	 * Снапшот (studentDataEnc) фиксируется в момент восстановления и может устареть,
	 * если админ дозаполнил документы позже. Для восстановленных заявок берём живые
	 * значения; отсутствующие/нерасшифровываемые поля оставляем как в снапшоте.
	 *
	 * @param int                  $personId ID ученика
	 * @param array<string, mixed> $data     Данные из снапшота заявки
	 *
	 * @return array<string, mixed>
	 */
	private function overlayLiveStudentDocs( int $personId, array $data ): array {
		$docs = $this->personDocumentsRepository->findByPersonId( $personId );
		if ( null === $docs ) {
			return $data;
		}

		if ( $docs->docType ) {
			$data['doc_type'] = $docs->docType;
		}

		foreach ( array(
			'email'      => $docs->emailEnc,
			'phone'      => $docs->phoneEnc,
			'doc_number' => $docs->docNumberEnc,
			'inn'        => $docs->innEnc,
		) as $key => $enc ) {
			if ( ! $enc ) {
				continue;
			}
			try {
				$data[ $key ] = $this->crypto->decrypt( $enc );
			} catch ( \Throwable $e ) {
				// Не молчим: возможная смена ключа шифрования — оставляем значение из снапшота.
				\Inc\Shared\PluginLogger::warning( 'JoinPrefill', "Не удалось расшифровать поле {$key} ученика #{$personId}", array( 'error' => $e->getMessage() ) );
			}
		}

		return $data;
	}

	/**
	 * Возвращает URL текущей версии согласия для отображения в форме.
	 * Если страница не опубликована — возвращает пустую строку.
	 */
	private function prepareParentConsent(): bool {
		try {
			$version = $this->applicationService->parentConsentVersion();
		} catch ( \RuntimeException $e ) {
			set_query_var( 'fs_lms_link_message', 'Согласие на обработку персональных данных временно недоступно. Обратитесь к администратору.' );
			return false;
		}

		set_query_var( 'fs_lms_consent_version', $version );
		set_query_var( 'fs_lms_consent_url', $this->resolveConsentUrl( ConsentType::PdProcessing->value, $version ) );
		return true;
	}

	private function resolveConsentUrl( string $typeKey, string $version ): string {
		return home_url( '/lms/consent/' . $typeKey . '/' . $version . '/' );
	}

	/** Свежая метка формы и nonce вне кеша страниц; персональных данных в ответе нет. */
	public function ajaxGetApplySession(): void {
		nocache_headers();
		$this->success( array(
			'form_token' => $this->formGuard->timestampToken(),
			'nonces'     => array(
				'apply'          => Nonce::Apply->create(),
				'verify_otp'     => Nonce::VerifyOtp->create(),
				'check_username' => Nonce::CheckUsernameAvailable->create(),
				'track'          => Nonce::ApplyTrack->create(),
			),
		) );
	}

	/**
	 * Шаг A: проверяет капчу, отправляет OTP-код на email.
	 *
	 * @return void
	 */
	public function ajaxSendOtpCode(): void {
		Nonce::Apply->verify();

		$ip = $this->requestContext()->ip;

		// Дешёвая бот-защита: honeypot + тайминг формы — до траты бюджета на капчу/письма.
		$honeypot   = $this->sanitizeText( $this->formGuard->honeypotField() );
		$formToken  = $this->sanitizeText( 'form_token' );
		$guardReason = $this->formGuard->rejectionReason( $honeypot, $formToken );
		if ( null !== $guardReason ) {
			$visit = substr( $this->sanitizeKey( 'visit' ), 0, 16 );
			$this->applyTracking->recordGuardFailure( $guardReason, $visit );
			$this->fail( ErrorCode::Ajax, 'Не удалось подтвердить отправку формы. Попробуйте ещё раз.', array( 'guard_reason' => $guardReason ), array( 'auth_logged' => true ) );
		}

		// Ограничение частоты запросов по IP (свой счётчик — не общий с созданием заявки)
		if ( ! $this->rateLimitService->allowOtpSend( $ip ) ) {
			$this->error( 'Слишком много запросов. Попробуйте позже.' );
		}

		$email = $this->sanitizeText( 'email' );
		$visit = substr( $this->sanitizeKey( 'visit' ), 0, 16 );

		// Капча пропускается только в тестовом окружении
		if ( ! $this->pluginConfig->isTestEnv() ) {
			$captchaToken   = $this->sanitizeText( 'captcha_token' );
			$captchaFailure = CaptchaFailure::tryFrom( $this->sanitizeKey( 'captcha_unavailable' ) );

			if ( ! $this->captchaService->check( $captchaToken, $ip, CaptchaScope::Apply, $captchaFailure, $email, $visit )->isAllowed() ) {
				$this->error(
					'' === $captchaToken && null !== $captchaFailure && $captchaFailure->allowsFallback()
						? 'Слишком много попыток без проверки капчи. Отключите VPN или попробуйте позже.'
						: 'Проверка капчи не пройдена. Попробуйте отключить VPN'
				);
			}
		}

		// Из доверенной сети (заявку заполняют в офисе) код на почту не нужен:
		// шаг OTP пропускается, письмо не тратится; капча и ловушка выше остаются.
		if ( $this->pluginConfig->isTrustedIp( $ip ) ) {
			$this->authLog->recordEvent( AuthAction::OtpTrustedIp, AuthResult::Success, null, array_filter( array( 'visit' => $visit ) ), $email );
			$this->success( array( 'otp_required' => false ) );
		}

		// Ограничение отправок OTP на один адрес (анти-бомбинг, окно — сутки)
		if ( ! $this->rateLimitService->allowOtpSendForEmail( $email ) ) {
			$this->error( 'Слишком много отправок кода на эту почту. Попробуйте завтра.' );
		}

		// Проверка возможности повторной отправки
		if ( ! $this->emailOtpService->canResend( $email ) ) {
			$this->error( 'Повторная отправка возможна через 60 секунд.' );
		}

		// Отправка OTP-кода
		$this->emailOtpService->sendCode( $email );
		$this->authLog->recordEvent( AuthAction::OtpSent, AuthResult::Success, null, array_filter( array( 'visit' => $visit ) ), $email );

		// Маскирование email для отображения в интерфейсе
		$masked = (string) preg_replace( '/(?<=.).(?=[^@]*@)/', '*', $email );
		$this->success( array( 'masked_email' => $masked ) );
	}

	/**
	 * Шаг B: верифицирует OTP, создаёт заявку.
	 *
	 * @return void
	 */
	public function ajaxCreateApplication(): void {
		Nonce::VerifyOtp->verify();

		$ip = $this->requestContext()->ip;

		if ( ! $this->rateLimitService->allowApplicationCreation( $ip ) ) {
			$this->error( 'Слишком много запросов. Попробуйте позже.' );
		}

		// Сбор и валидация данных формы
		$lastName   = $this->requireText( 'last_name' );
		$firstName  = $this->requireText( 'first_name' );
		$middleName = $this->sanitizeText( 'middle_name' );
		$email      = $this->requireText( 'email' );
		$phone      = $this->requireText( 'phone' );
		$school     = ApplicationService::schoolWithCity( $this->sanitizeText( 'city' ), $this->sanitizeText( 'school' ) );
		$grade      = $this->sanitizeInt( 'grade' );
		$birthDate  = $this->requireText( 'birth_date' );
		// Из доверенной сети OTP не запрашивается (см. ajaxSendOtpCode) — поле может быть пустым.
		$skipOtp  = $this->pluginConfig->isTrustedIp( $ip );
		$otpCode  = $skipOtp ? $this->sanitizeText( 'otp_code' ) : $this->requireText( 'otp_code' );
		$username = $this->requireText( 'username' );
		// Без sanitize_text_field: она вырезает «%» с двумя hex-цифрами за ним (Pass%12ab → Passab).
		// Допустимые символы проверяет CredentialsPolicy в ApplicationService.
		$password = $this->unslashRawString( 'password' );
		if ( '' === $password ) {
			$this->error( 'Поле обязательно для заполнения' );
		}
		$ua         = $this->requestContext()->userAgent;

		// Направление: обязательное поле формы, ключ должен существовать среди активных предметов.
		$subjectKey = $this->requireKey( 'subject_key', 'POST', 'Выберите направление.' );
		$subject    = $this->subjects->getByKey( $subjectKey );
		if ( null === $subject || $subject->archived ) {
			$this->error( 'Направление не найдено. Обновите страницу и попробуйте снова.' );
		}

		$dto = new ApplicationInputDTO(
			lastName:        $lastName,
			firstName:       $firstName,
			middleName:      $middleName,
			email:           $email,
			phone:           $phone,
			school:          $school,
			grade:           $grade,
			birthDate:       $birthDate,
			otpCode:         $otpCode,
			ip:              $ip,
			userAgent:       $ua,
			username:        $username,
			password:        $password,
			subjectKey:      $subjectKey,
			// Подпись и срок токена проверяет сервис; неверный токен просто игнорируется (заявка как обычная).
			examParticipantId: (int) ( $this->prefillLinks->participantId( $this->sanitizeText( 'guest_token' ) ) ?? 0 ),
		);

		try {
			$result = $this->applicationService->createApplication( $dto, $skipOtp );
		} catch ( \DomainException $e ) {
			$this->error( $e->getMessage() );
		} catch ( \RuntimeException $e ) {
			$this->error( $e->getMessage() );
		}

		// Факт «без OTP из доверенной сети» уже записан на шаге A (OtpTrustedIp), не дублируем.
		if ( ! $skipOtp ) {
			$this->authLog->record( $email, AuthAction::OtpVerified, AuthResult::Success );
		}

		/**
		 * Generic-сейм для опциональных модулей (напр. AdSync): заявка создана.
		 * Без подписчиков — no-op.
		 */
		do_action( 'fs_lms_application_created', $result->applicationId );

		$response = array(
			'join_url'   => $result->joinUrl,
			'expires_at' => $result->expiresAt,
		);

		/**
		 * Generic-сейм: модуль может дописать данные в ответ apply (напр. статус AD-провижна).
		 *
		 * @param array $response Ответ AJAX.
		 * @param int   $applicationId ID созданной заявки.
		 */
		$response = (array) apply_filters( 'fs_lms_apply_response', $response, $result->applicationId );

		$this->success( $response );
	}

	/**
	 * Родитель отправляет свои данные по JOIN-ссылке.
	 *
	 * @return void
	 */
	public function ajaxSubmitParentData(): void {
		Nonce::ParentSubmit->verify();

		// Проверяем, назначен ли родитель заранее (поля родителя тогда не обязательны)
		$joinCode     = $this->requireText( 'join_code' );
		$parentLocked = false;
		$app          = $this->applicationRepository->findByJoinCodeHash( $this->joinCodeService->hash( $joinCode ) );
		if ( $app !== null && $app->parentPersonId !== null ) {
			$parentLocked = true;
		}

		$offer = $app?->joinFormType === JoinFormType::Offer;
		if ( ! $this->sanitizeBool( 'consent_parent' ) ) {
			$this->error( 'Подтвердите обязательные согласия.' );
			return;
		}

		if ( $offer && ! $this->sanitizeBool( 'offer_read' ) ) {
			$this->error( 'Подтвердите ознакомление с публичной офертой.' );
			return;
		}

		// Сбор данных формы родителя
		$dto = new ParentSubmissionInputDTO(
			joinCode:           $joinCode,
			parentLastName:     $parentLocked ? $this->sanitizeText( 'parent_last_name' ) : $this->requireText( 'parent_last_name' ),
			parentFirstName:    $parentLocked ? $this->sanitizeText( 'parent_first_name' ) : $this->requireText( 'parent_first_name' ),
			parentMiddleName:   $this->sanitizeText( 'parent_middle_name' ),
			parentBirthDate:    $offer ? '' : ( $parentLocked ? $this->sanitizeText( 'parent_birth_date' ) : $this->requireText( 'parent_birth_date' ) ),
			docType:            $offer ? '' : ( $parentLocked ? $this->sanitizeKey( 'doc_type' ) : $this->requireKey( 'doc_type' ) ),
			docNumber:          $offer ? '' : ( $parentLocked ? $this->sanitizeText( 'doc_number' ) : $this->requireText( 'doc_number' ) ),
			docIssuedBy:        $offer ? '' : ( $this->sanitizeText( 'doc_issued_by' ) ),
			docIssuedDate:      $offer ? '' : ( $this->sanitizeText( 'doc_issued_date' ) ),
			inn:                $offer ? '' : ( $this->sanitizeText( 'inn' ) ),
			address:            $offer && ! $parentLocked ? $this->requireText( 'address' ) : $this->sanitizeText( 'address' ),
			phone:              $offer && ! $parentLocked ? $this->requireText( 'phone' ) : $this->sanitizeText( 'phone' ),
			email:              $parentLocked ? $this->sanitizeText( 'email' ) : $this->requireText( 'email' ),
			studentLastName:    $this->requireText( 'student_last_name' ),
			studentFirstName:   $this->requireText( 'student_first_name' ),
			studentMiddleName:  $this->sanitizeText( 'student_middle_name' ),
			studentBirthDate:   $this->requireText( 'student_birth_date' ),
			studentDocType:     $offer ? '' : ( $this->requireKey( 'student_doc_type' ) ),
			studentDocNumber:   $offer ? '' : ( $this->requireText( 'student_doc_number' ) ),
			studentInn:         $offer ? '' : ( $this->sanitizeText( 'student_inn' ) ),
			offerVersion:       $offer ? $this->sanitizeText( 'offer_version' ) : '',
			consentVersion:     $this->sanitizeText( 'consent_version' ),
		);

		try {
			$this->applicationService->submitParentData( $dto );
		} catch ( \DomainException | \RuntimeException $e ) {
			$this->error( $e->getMessage() );
			return;
		}

		$this->success( array( 'message' => 'Заявка принята к рассмотрению.' ) );
	}

	public function ajaxCheckUsernameAvailable(): void {
		Nonce::CheckUsernameAvailable->verify();

		$ip = $this->requestContext()->ip;

		// Нонс общий для всех посетителей страницы — от перебора защищает только лимит по IP.
		if ( ! $this->rateLimitService->allowUsernameCheck( $ip ) ) {
			$this->error( 'Слишком много запросов. Попробуйте позже.' );
		}

		$username = $this->sanitizeText( 'username' );

		if ( '' === $username ) {
			$this->error( 'Логин не указан.' );
		}

		// Занят и учёткой, и логином другой незавершённой заявки — иначе вторая заявка упадёт при зачислении.
		$this->success( array( 'available' => ! $this->logins->isTaken( $username ) ) );
	}

	public function ajaxCheckEmailAvailable(): void {
		Nonce::CheckEmailAvailable->verify();

		$ip = $this->requestContext()->ip;

		// Ответ подтверждает факт регистрации по email (ПД) — лимит жёстче, чем у логина.
		if ( ! $this->rateLimitService->allowEmailCheck( $ip ) ) {
			$this->error( 'Слишком много запросов. Попробуйте позже.' );
		}

		$email = $this->sanitizeEmail( 'email' );

		if ( '' === $email ) {
			$this->error( 'Email не указан.' );
		}

		$this->success( array( 'available' => ! email_exists( $email ) ) );
	}
}
