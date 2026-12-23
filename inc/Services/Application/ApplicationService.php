<?php

declare( strict_types=1 );

namespace Inc\Services\Application;

use DomainException;
use Inc\Enums\Person\ConsentType;
use Inc\Contracts\LogEventDispatcherInterface;
use Inc\DTO\Application\ApplicationCreatedDTO;
use Inc\DTO\Application\ApplicationInputDTO;
use Inc\DTO\Application\ApplicationRecordInputDTO;
use Inc\DTO\Log\Events\ApplicationStatusEvent;
use Inc\DTO\Person\ParentDataDTO;
use Inc\DTO\Person\ParentSubmissionInputDTO;
use Inc\DTO\Enrollment\StudentDataDTO;
use Inc\Enums\Enrollment\ApplicationStatus;
use Inc\Enums\Enrollment\JoinFormType;
use Inc\Enums\Log\AuditAction;
use Inc\Enums\Log\LogEvent;
use Inc\Repositories\WPDBRepositories\ApplicationRepository;
use Inc\Shared\PluginLogger;
use Inc\Services\Person\ConsentService;
use Inc\Services\Email\EmailOtpService;
use Inc\Contracts\ClockInterface;
use Inc\Services\Enrollment\FamilyEmailPolicy;
use Inc\Services\Security\CredentialsPolicy;
use Inc\Services\Security\PiiCryptoService;
use Inc\Shared\Traits\RequestContextProvider;
use Inc\Shared\Traits\TransactionRunner;
use RuntimeException;

/**
 * Class ApplicationService
 *
 * Сервис для управления заявками на обучение (двухэтапный OTP-флоу).
 *
 * @package Inc\Services
 *
 * ### Основные обязанности:
 *
 * 1. **Создание заявки** — процесс создания заявки учеником (OTP-верификация, генерация JOIN-кода).
 * 2. **Заполнение данных родителем** — обработка формы присоединения родителя по JOIN-ссылке.
 * 3. **Истечение просроченных заявок** — автоматический перевод в статус Expired.
 *
 * ### Архитектурная роль:
 *
 * Делегирует работу с БД ApplicationRepository, а вспомогательные операции —
 * JoinCodeService, PiiCryptoService, ConsentService, LogEventDispatcherInterface, EmailOtpService.
 * Использует трейты TransactionRunner (обёртка над $wpdb->query('START TRANSACTION'))
 * и RequestContextProvider (получение IP, User-Agent, actor ID).
 */
readonly class ApplicationService {

	/** Город формы заявки по умолчанию: для него школа выбирается из справочника и пишется как есть. */
	public const DEFAULT_CITY = 'Калининград';

	/**
	 * Школа для записи в заявку: у другого города он идёт префиксом («Москва - МАОУ СОШ №1»),
	 * отдельной колонки города нет.
	 */
	public static function schoolWithCity( string $city, string $school ): string {
		$city = trim( $city );
		if ( '' === $city || mb_strtolower( $city ) === mb_strtolower( self::DEFAULT_CITY ) ) {
			return $school;
		}
		return $city . ' - ' . $school;
	}

	use TransactionRunner;        // Трейт с методом inTransaction() для атомарных операций
	use RequestContextProvider;   // Трейт с методом requestContext() для получения IP/UA

	/**
	 * Конструктор сервиса.
	 *
	 * @param ApplicationRepository      $applicationRepository Репозиторий заявок
	 * @param JoinCodeService            $joinCodeService       Сервис JOIN-кодов
	 * @param PiiCryptoService           $crypto                Сервис шифрования PII
	 * @param ConsentService             $consentService        Сервис согласий
	 * @param LogEventDispatcherInterface $logEvents            Диспетчер событий логирования
	 * @param EmailOtpService            $emailOtpService       Сервис OTP-кодов
	 * @param CredentialsPolicy          $credentials           Правила логина и пароля
	 */
	public function __construct(
		private ApplicationRepository       $applicationRepository,
		private JoinCodeService             $joinCodeService,
		private PiiCryptoService            $crypto,
		private ConsentService              $consentService,
		private LogEventDispatcherInterface $logEvents,
		private EmailOtpService             $emailOtpService,
		private ClockInterface              $clock,
		private LoginAvailabilityService    $logins,
		private CredentialsPolicy           $credentials,
		private FamilyEmailPolicy           $familyEmails,
	) {}

	/**
	 * Создаёт новую заявку (шаг B — после верификации OTP).
	 *
	 * @param ApplicationInputDTO $input   Данные формы
	 * @param bool                $skipOtp Пропустить проверку OTP (заявка из доверенной сети FS_LMS_TRUSTED_IPS,
	 *                                     решение принимает только ApplicationCallbacks по реальному IP запроса)
	 *
	 * @throws RuntimeException   Если OTP-код неверен или истёк
	 * @throws DomainException    Если уже есть незавершённая заявка с таким email или логин/пароль не по правилам
	 *
	 * @return ApplicationCreatedDTO
	 */
	public function createApplication( ApplicationInputDTO $input, bool $skipOtp = false ): ApplicationCreatedDTO {
		// До verify(): успешная проверка гасит код, и из-за опечатки в пароле пришлось бы запрашивать новый.
		$this->credentials->assertLogin( $input->username );
		$this->credentials->assertPassword( $input->password );

		// verify() — проверка OTP-кода; из доверенной сети код на почту не запрашивается вовсе
		if ( ! $skipOtp && ! $this->emailOtpService->verify( $input->email, $input->otpCode ) ) {
			throw new RuntimeException( 'Неверный или истёкший код подтверждения.' );
		}

		// Хэш email для поиска существующих заявок (без расшифровки)
		$emailHash = $this->crypto->hash( $input->email );

		if ( null !== $this->applicationRepository->findActiveByEmail( $emailHash ) ) {
			throw new DomainException( 'Незавершённая заявка уже существует.' );
		}

		// Учётка WordPress или другая незавершённая заявка: логин заявки станет учёткой только при зачислении.
		if ( $this->logins->isTaken( $input->username ) ) {
			throw new DomainException( 'Этот логин уже занят.' );
		}

		// Генерация JOIN-кода. Заявка живёт `JoinCodeService::APPLICATION_TTL_DAYS`;
		// ссылка, которую ученик получил сам, действует столько же. Выданная сотрудником
		// ссылка живёт короче (`JoinCodeService::TTL_HOURS`), отсчёт стартует с копирования
		// в таблице заявок ({@see self::refreshJoinExpiry()}) — на срок заявки это не влияет.
		$joinCode      = $this->joinCodeService->generate();
		$joinCodeHash  = $this->joinCodeService->hash( $joinCode );
		$joinCodeEnc   = $this->crypto->encrypt( $joinCode );
		$expiresAt     = $this->joinCodeService->applicationExpiresAt();

		// Шифрование данных ученика
		$studentDataEnc = $this->crypto->encrypt( (string) wp_json_encode( array(
			'last_name'     => $input->lastName,
			'first_name'    => $input->firstName,
			'middle_name'   => $input->middleName,
			'full_name'     => $input->fullName(),
			'email'         => $input->email,
			'phone'         => $input->phone,
			'school'        => $input->school,
			'grade'         => $input->grade,
			'birth_date'    => $input->birthDate,
			'username'       => $input->username,
			'login_password' => $input->password,
		) ) );

		// inTransaction() — атомарное выполнение блока операций
		$ctx = $this->requestContext();

		$appId = $this->inTransaction( function () use ( $emailHash, $joinCodeHash, $joinCodeEnc, $expiresAt, $studentDataEnc, $ctx, $input ): int {
			// Создание записи заявки
			$id = $this->applicationRepository->create( new ApplicationRecordInputDTO(
				status:             ApplicationStatus::PendingParent->value,
				joinCodeHash:       $joinCodeHash,
				joinCodeEnc:        $joinCodeEnc,
				joinCodeExpiresAt:  $expiresAt,
				studentDataEnc:     $studentDataEnc,
				createdAt:          $this->clock->now( 'mysql', true ),
				updatedAt:          $this->clock->now( 'mysql', true ),
				studentEmailHash:   $emailHash,
				parentSubmittedIp:  $ctx->ip,
				subjectKey:         '' !== $input->subjectKey ? $input->subjectKey : null,
				examParticipantId:  $input->examParticipantId > 0 ? $input->examParticipantId : null,
				usernameHash:       $this->logins->hash( $input->username ),
				expiresAt:          $expiresAt,
			) );

			// Фиксация согласия на обработку ПД (сам ученик)
			try {
				$this->consentService->recordSelfConsent( $id, 'pd_processing', $ctx );
			} catch ( \RuntimeException $e ) {
				// Страница согласия ещё не настроена — пропускаем без прерывания потока.
				PluginLogger::warning( 'ConsentSkipped', $e->getMessage(), array( 'operation' => 'createApplication' ) );
			}

			return $id;
		} );

		$this->logEvents->dispatch(
			LogEvent::ApplicationCreated,
			new ApplicationStatusEvent( 0, AuditAction::CreateApplication, $appId )
		);

		// Формирование URL для присоединения родителя
		$joinUrl = home_url( '/lms/join/' . $joinCode );

		return new ApplicationCreatedDTO( $appId, $joinUrl, $expiresAt );
	}

	/**
	 * Обрабатывает заполнение данных родителя по JOIN-ссылке.
	 *
	 * @param ParentSubmissionInputDTO $input Данные формы родителя
	 *
	 * @throws DomainException Если заявка не найдена или недоступна, email родителя совпадает с email ученика
	 *
	 * @return void
	 */
	public function submitParentData( ParentSubmissionInputDTO $input ): void {
		$codeHash = $this->joinCodeService->hash( $input->joinCode );
		$app      = $this->applicationRepository->findByJoinCodeHash( $codeHash );

		// Заявка должна существовать и быть в статусе ожидания родителя
		if ( null === $app || ApplicationStatus::PendingParent !== $app->status ) {
			throw new DomainException( 'Заявка не найдена или недоступна.' );
		}

		// Срок ссылки проверяем здесь, а не полагаемся на cron `ExpireApplications`:
		// между его тиками просроченная ссылка иначе принимала бы данные родителя.
		if ( $this->joinCodeService->isExpired( $app->joinCodeExpiresAt ) ) {
			throw new DomainException( 'Срок действия ссылки истёк. Запросите новую.' );
		}

		// То же для срока самой заявки: cron `ExpireApplications` ходит раз в сутки.
		if ( $this->joinCodeService->isExpired( $app->expiresAt ) ) {
			throw new DomainException( 'Срок заявки истёк. Подайте заявку заново.' );
		}

		$offer = JoinFormType::Offer === $app->joinFormType;
		if ( $offer && ( '' === $input->offerVersion || $input->offerVersion !== $this->offerVersion() ) ) {
			throw new DomainException( 'Редакция оферты изменилась. Обновите страницу и ознакомьтесь с ней повторно.' );
		}

		if ( '' === $input->consentVersion || $input->consentVersion !== $this->parentConsentVersion() ) {
			throw new DomainException( 'Редакция согласия на обработку персональных данных изменилась. Обновите страницу и ознакомьтесь с ней повторно.' );
		}

		$ctx          = $this->requestContext();
		$hasPreParent = null !== $app->parentPersonId;
		if ( $offer && ! $hasPreParent && ! filter_var( $input->email, FILTER_VALIDATE_EMAIL ) ) {
			throw new DomainException( 'Укажите корректный email родителя.' );
		}

		// Шифрование данных родителя
		$parentDto = new ParentDataDTO(
			lastName:      $input->parentLastName,
			firstName:     $input->parentFirstName,
			middleName:    $input->parentMiddleName,
			birthDate:     $input->parentBirthDate,
			docType:       $input->docType,
			docNumber:     $input->docNumber,
			docIssuedBy:   $input->docIssuedBy,
			docIssuedDate: $input->docIssuedDate,
			inn:           $input->inn,
			address:       $input->address,
			phone:         $input->phone,
			email:         $input->email,
		);
		$parentDataEnc = $this->crypto->encrypt( (string) wp_json_encode( $parentDto->toArray() ) );

		// Слияние с исходными данными ученика (email, phone, school, grade сохраняются)
		$existingStudentDto = StudentDataDTO::fromArray( array() );
		if ( ! empty( $app->studentDataEnc ) ) {
			try {
				$existingStudentDto = StudentDataDTO::fromArray(
					json_decode( $this->crypto->decrypt( $app->studentDataEnc ), true ) ?? array()
				);
			} catch ( \Throwable ) {
				// Оставляем пустой DTO
			}
		}

		// Назначенного заранее родителя форма не меняет — его email уже проверен при назначении.
		if ( ! $hasPreParent ) {
			$this->familyEmails->assertDistinct( $existingStudentDto->email, $input->email );
		}

		$updatedStudentDto = new StudentDataDTO(
			lastName:      $input->studentLastName,
			firstName:     $input->studentFirstName,
			middleName:    $input->studentMiddleName,
			email:         $existingStudentDto->email,
			phone:         $existingStudentDto->phone,
			school:        $existingStudentDto->school,
			grade:         $existingStudentDto->grade,
			birthDate:     $input->studentBirthDate,
			docType:       $offer ? $existingStudentDto->docType : $input->studentDocType,
			docNumber:     $offer ? $existingStudentDto->docNumber : $input->studentDocNumber,
			inn:           $offer ? $existingStudentDto->inn : $input->studentInn,
			username:      $existingStudentDto->username,
			loginPassword: $existingStudentDto->loginPassword,
		);
		$studentDataEnc = $this->crypto->encrypt( (string) wp_json_encode( $updatedStudentDto->toArray() ) );

		$appId = $app->id;

		$this->inTransaction( function () use ( $appId, $parentDataEnc, $studentDataEnc, $ctx, $hasPreParent, $app, $offer, $input ): void {
			$updates = array(
				'status'              => ApplicationStatus::ReadyForReview->value,
				'student_data_enc'    => $studentDataEnc,
				'parent_submitted_ip' => $ctx->ip,
				'parent_submitted_ua' => $ctx->userAgent,
				'updated_at'          => $this->clock->now( 'mysql', true ),
			);

			// Если родитель уже назначен — не перезаписываем parent_data_enc
			if ( ! $hasPreParent ) {
				$updates['parent_data_enc'] = $parentDataEnc;
			}

			// Обновление заявки: переход в статус ReadyForReview
			if ( ! $this->applicationRepository->updatePendingJoin( $appId, (string) $app->joinCodeHash, $updates ) ) {
				throw new DomainException( 'Заявка уже отправлена или ссылка была заменена.' );
			}
			if ( ! $this->consentService->recordGuardianConsent( $appId, ConsentType::PdProcessing->value, 0, $ctx, $input->consentVersion ) ) {
				throw new RuntimeException( 'Не удалось сохранить согласие.' );
			}
			if ( $offer && ! $this->consentService->recordGuardianConsent( $appId, ConsentType::OfferRead->value, 0, $ctx, $input->offerVersion ) ) {
				throw new RuntimeException( 'Не удалось сохранить подтверждение ознакомления с офертой.' );
			}
		} );

		$this->logEvents->dispatch(
			$offer ? LogEvent::ApplicationUpdated : LogEvent::ParentSigned,
			new ApplicationStatusEvent( 0, $offer ? AuditAction::SubmitOfferForm : AuditAction::SubmitParentData, $appId )
		);

		// Триггер для внешних действий (например, уведомление администратора)
		do_action( 'fs_lms_application_ready', $appId );
	}

	public function parentConsentVersion(): string {
		return $this->consentService->getCurrentVersion( ConsentType::PdProcessing->value );
	}

	public function offerVersion(): string {
		return $this->consentService->getCurrentVersion( ConsentType::PublicOffer->value );
	}

	/** Return an already issued JOIN link without extending either lifetime. */
	public function readIssuedJoin( int $applicationId, JoinFormType $type ): ApplicationCreatedDTO {
		$app = $this->applicationRepository->find( $applicationId );
		if ( null === $app ) {
			throw new \InvalidArgumentException( 'Заявка не найдена.' );
		}
		if ( ApplicationStatus::PendingParent !== $app->status || ! $app->joinIssued || $type !== $app->joinFormType ) {
			throw new DomainException( 'Выданная ссылка изменилась. Обновите страницу.' );
		}
		if ( $this->joinCodeService->isExpired( $app->expiresAt ) ) {
			throw new DomainException( 'Срок заявки истёк.' );
		}
		if ( empty( $app->joinCodeExpiresAt ) || $this->joinCodeService->isExpired( $app->joinCodeExpiresAt ) ) {
			throw new DomainException( 'Срок ссылки истёк. Продлите её.' );
		}
		if ( JoinFormType::Offer === $type ) {
			if ( empty( $app->subjectKey ) ) {
				throw new DomainException( 'В заявке не указано направление.' );
			}
			$this->offerVersion();
		}
		if ( empty( $app->joinCodeEnc ) ) {
			throw new DomainException( 'Ссылка недоступна.' );
		}
		$code = $this->crypto->decrypt( $app->joinCodeEnc );
		if ( '' === $code ) {
			throw new DomainException( 'Ссылка недоступна.' );
		}
		return new ApplicationCreatedDTO( $applicationId, home_url( '/lms/join/' . $code ), $app->joinCodeExpiresAt );
	}

	/**
	 * Заново заводит счётчик жизни JOIN-ссылки: 72 часа с этого момента
	 * (`JoinCodeService::TTL_HOURS`), но не дольше срока самой заявки. Зовётся,
	 * когда сотрудник копирует ссылку в таблице заявок — отсчёт идёт от передачи
	 * ссылки родителю; повторное копирование сбрасывает счётчик.
	 *
	 * Срок заявки (`expires_at`) при этом не меняется: истёкшая ссылка заявку
	 * не закрывает, её просто выдают заново.
	 *
	 * @param int $applicationId ID заявки
	 *
	 * @throws \InvalidArgumentException Заявка не найдена
	 * @throws DomainException           Заявка уже не ждёт родителя (ссылка неактуальна)
	 *
	 * @return ApplicationCreatedDTO Ссылка и новый срок действия.
	 */
	public function refreshJoinExpiry( int $applicationId, JoinFormType $type, bool $renew = false, ?bool $expectedIssued = null ): ApplicationCreatedDTO {
		$app = $this->applicationRepository->find( $applicationId );
		if ( null === $app ) {
			throw new \InvalidArgumentException( 'Заявка не найдена.' );
		}

		// Родитель уже заполнил анкету — ссылка своё отработала, продлевать нечего.
		if ( ApplicationStatus::PendingParent !== $app->status ) {
			throw new DomainException( 'По этой заявке ссылка уже не действует.' );
		}

		if ( $this->joinCodeService->isExpired( $app->expiresAt ) ) {
			throw new DomainException( 'Срок заявки истёк.' );
		}
		if ( null !== $expectedIssued && ( $expectedIssued !== $app->joinIssued || ( $expectedIssued && ! $renew && $type === $app->joinFormType ) ) ) {
			throw new DomainException( 'Состояние выданной ссылки изменилось. Обновите страницу.' );
		}
		if ( $renew && ( ! $app->joinIssued || $type !== $app->joinFormType ) ) {
			throw new DomainException( 'Тип выданной ссылки изменился. Обновите страницу.' );
		}
		if ( JoinFormType::Offer === $type ) {
			if ( empty( $app->subjectKey ) ) {
				throw new DomainException( 'В заявке не указано направление.' );
			}
			$this->offerVersion();
		}
		$code = $type === $app->joinFormType ? $this->crypto->decrypt( (string) $app->joinCodeEnc ) : $this->joinCodeService->generate();
		$expiresAt = $this->joinCodeService->expiresAt( $app->expiresAt );
		$updates = array(
			'join_code_expires_at' => $expiresAt,
			'join_issued' => 1,
			'updated_at' => $this->clock->now( 'mysql', true ),
		);
		if ( $type !== $app->joinFormType ) {
			$updates['join_form_type'] = $type->value;
			$updates['join_code_hash'] = $this->joinCodeService->hash( $code );
			$updates['join_code_enc'] = $this->crypto->encrypt( $code );
		}
		$updated = null === $expectedIssued
			? $this->applicationRepository->updatePendingJoin( $applicationId, (string) $app->joinCodeHash, $updates )
			: $this->applicationRepository->updatePendingJoin( $applicationId, (string) $app->joinCodeHash, $updates, $expectedIssued );
		if ( ! $updated ) {
			$current = $this->applicationRepository->find( $applicationId );
			if ( null === $current || ApplicationStatus::PendingParent !== $current->status || $current->joinCodeHash !== $this->joinCodeService->hash( $code ) || $current->joinCodeExpiresAt !== $expiresAt || ! $current->joinIssued ) {
				throw new DomainException( 'Заявка изменилась. Обновите страницу.' );
			}
		}
		return new ApplicationCreatedDTO( $applicationId, home_url( '/lms/join/' . $code ), $expiresAt );
	}

	/**
	 * Переводит просроченные заявки в статус Expired.
	 *
	 * Истекают только заявки, которые ждут родителя: заполненная родителем заявка
	 * ждёт сотрудника, и её срок уже ничего не ограничивает. Временный доступ
	 * ученика снимают подписчики хука `fs_lms_application_expired`.
	 *
	 * @return int Количество обработанных заявок
	 */
	public function expireStale(): int {
		$apps  = $this->applicationRepository->findExpiredPending();
		$count = 0;

		foreach ( $apps as $app ) {
			$this->changeStatus( $app->id, ApplicationStatus::Expired );

			$this->logEvents->dispatch(
				LogEvent::ApplicationExpired,
				new ApplicationStatusEvent( 0, AuditAction::ExpireApplication, $app->id )
			);

			// Generic-сейм для опциональных модулей (напр. AdSync deprovision). Без подписчиков — no-op.
			do_action( 'fs_lms_application_expired', $app->id );

			$count++;
		}

		return $count;
	}

	/**
	 * Меняет статус заявки, проверив допустимость перехода.
	 *
	 * Правило перехода описано в {@see ApplicationStatus::canTransitionTo()};
	 * репозиторий только пишет, поэтому владелец правила — этот сервис.
	 *
	 * @param int               $id     ID заявки
	 * @param ApplicationStatus $status Целевой статус
	 *
	 * @throws \InvalidArgumentException Заявка не найдена или переход запрещён
	 */
	public function changeStatus( int $id, ApplicationStatus $status ): bool {
		$application = $this->applicationRepository->find( $id );

		if ( null === $application ) {
			throw new \InvalidArgumentException( "Заявка с ID {$id} не найдена." );
		}

		if ( null !== $application->promoGuestId && ApplicationStatus::Trash === $application->status ) {
			throw new DomainException( 'Промозаявка закрыта.' );
		}

		if ( ! $application->status->canTransitionTo( $status ) ) {
			throw new \InvalidArgumentException(
				sprintf(
					"Запрещённый переход статуса для заявки #%d: из '%s' в '%s'.",
					$id,
					$application->status->value,
					$status->value
				)
			);
		}

		return $this->applicationRepository->setStatus( $id, $status );
	}

	/**
	 * Возвращает заявку из корзины: в ReadyForReview, если родитель её заполнил,
	 * иначе в PendingParent — со свежим сроком заявки, иначе давно поданная заявка
	 * истекла бы на ближайшем тике cron.
	 *
	 * @param int $id ID заявки
	 *
	 * @throws \InvalidArgumentException Заявка не найдена или не в корзине
	 */
	public function restoreFromTrash( int $id ): void {
		$app = $this->applicationRepository->find( $id );

		if ( null === $app ) {
			throw new \InvalidArgumentException( "Заявка с ID {$id} не найдена." );
		}

		$target = ! empty( $app->parentDataEnc )
			? ApplicationStatus::ReadyForReview
			: ApplicationStatus::PendingParent;

		$this->changeStatus( $id, $target );

		if ( ApplicationStatus::PendingParent === $target ) {
			$this->applicationRepository->update( $id, array(
				'expires_at' => $this->joinCodeService->applicationExpiresAt(),
				'updated_at' => $this->clock->now( 'mysql', true ),
			) );
		}
	}

	/**
	 * Физически удаляет заявку — только из корзины.
	 *
	 * @param int $id ID заявки
	 *
	 * @throws \InvalidArgumentException Заявка не найдена
	 * @throws \LogicException           Заявка не в корзине
	 */
	public function deleteFromTrash( int $id ): bool {
		$application = $this->applicationRepository->find( $id );

		if ( null === $application ) {
			throw new \InvalidArgumentException( "Заявка с ID {$id} не найдена." );
		}

		if ( ApplicationStatus::Trash !== $application->status ) {
			throw new \LogicException(
				sprintf( "Физическое удаление разрешено только для заявок в статусе 'trash'. Текущий статус: '%s'.", $application->status->value )
			);
		}

		$deleted = $this->applicationRepository->delete( $id );
		if ( $deleted ) {
			do_action( 'fs_lms_application_permanently_deleted', $id, $application->studentPersonId );
		}
		return $deleted;
	}
}
