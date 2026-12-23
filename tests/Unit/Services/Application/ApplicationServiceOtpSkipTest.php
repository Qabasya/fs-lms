<?php

declare(strict_types=1);

namespace Unit\Services\Application;

use Inc\Contracts\ClockInterface;
use Inc\Contracts\LogEventDispatcherInterface;
use Inc\DTO\Application\ApplicationInputDTO;
use Inc\DTO\Application\ApplicationDTO;
use Inc\Enums\Enrollment\JoinFormType;
use Inc\DTO\Person\ParentSubmissionInputDTO;
use Inc\Repositories\WPDBRepositories\ApplicationRepository;
use Inc\Services\Application\ApplicationService;
use Inc\Services\Application\JoinCodeService;
use Inc\Services\Application\LoginAvailabilityService;
use Inc\Services\Email\EmailOtpService;
use Inc\Services\Enrollment\FamilyEmailPolicy;
use Inc\Services\Person\ConsentService;
use Inc\Services\Security\CredentialsPolicy;
use Inc\Services\Security\PiiCryptoService;
use PHPUnit\Framework\TestCase;

/**
 * Заявка из доверенной сети (FS_LMS_TRUSTED_IPS, офис) создаётся без OTP:
 * флаг skipOtp решает только ApplicationCallbacks по реальному IP запроса.
 */
class ApplicationServiceOtpSkipTest extends TestCase {

	private ApplicationRepository $repository;
	private EmailOtpService $otp;
	private ApplicationService $service;
	private ConsentService $consents;

	protected function setUp(): void {
		parent::setUp();

		$this->repository = $this->createMock( ApplicationRepository::class );
		$this->otp        = $this->createMock( EmailOtpService::class );

		$joinCodes = $this->createStub( JoinCodeService::class );
		$joinCodes->method( 'generate' )->willReturn( '123456' );
		$joinCodes->method( 'hash' )->willReturn( 'hash' );
		$joinCodes->method( 'expiresAt' )->willReturn( '2030-01-01 00:00:00' );
		$joinCodes->method( 'applicationExpiresAt' )->willReturn( '2030-01-01 00:00:00' );
		$joinCodes->method( 'isExpired' )->willReturnCallback( static fn( ?string $date ): bool => '2000-01-01 00:00:00' === $date );

		$crypto = $this->createStub( PiiCryptoService::class );
		$crypto->method( 'encrypt' )->willReturn( 'enc' );
		$crypto->method( 'hash' )->willReturn( 'email_hash' );
		$crypto->method( 'decrypt' )->willReturn( 'old-code' );

		$clock = $this->createStub( ClockInterface::class );
		$clock->method( 'now' )->willReturn( '2026-10-31 12:00:00' );

		$logins = $this->createStub( LoginAvailabilityService::class );
		$logins->method( 'isTaken' )->willReturn( false );
		$logins->method( 'hash' )->willReturn( 'login_hash' );

		$this->consents = $this->createMock( ConsentService::class );
		$this->service = new ApplicationService(
			$this->repository,
			$joinCodes,
			$crypto,
			$this->consents,
			$this->createStub( LogEventDispatcherInterface::class ),
			$this->otp,
			$clock,
			$logins,
			$this->createStub( CredentialsPolicy::class ),
			$this->createStub( FamilyEmailPolicy::class ),
		);
	}

	private function input(): ApplicationInputDTO {
		return new ApplicationInputDTO(
			lastName:   'Иванов',
			firstName:  'Иван',
			middleName: '',
			email:      'ivan@test.com',
			phone:      '+79000000000',
			school:     'Школа №1',
			grade:      9,
			birthDate:  '2011-01-01',
			otpCode:    '',
			ip:         '10.0.0.1',
			userAgent:  'test',
			username:   'ivanov',
			password:   'Pass%123',
			subjectKey: 'inf_ege',
		);
	}

	public function test_trusted_ip_creates_application_without_otp_verification(): void {
		$this->otp->expects( $this->never() )->method( 'verify' );
		$this->repository->method( 'findActiveByEmail' )->willReturn( null );
		$this->repository->expects( $this->once() )->method( 'create' )->willReturn( 42 );

		$result = $this->service->createApplication( $this->input(), true );

		$this->assertSame( 42, $result->applicationId );
	}

	public function test_default_flow_still_verifies_otp(): void {
		$this->otp->expects( $this->once() )->method( 'verify' )->with( 'ivan@test.com', '123456' )->willReturn( true );
		$this->repository->method( 'findActiveByEmail' )->willReturn( null );
		$this->repository->expects( $this->once() )->method( 'create' )->willReturn( 43 );

		$input  = new ApplicationInputDTO(
			lastName: 'Иванов', firstName: 'Иван', middleName: '', email: 'ivan@test.com',
			phone: '+79000000000', school: 'Школа №1', grade: 9, birthDate: '2011-01-01',
			otpCode: '123456', ip: '8.8.8.8', userAgent: 'test', username: 'ivanov2', password: 'Pass%123',
		);
		$result = $this->service->createApplication( $input );

		$this->assertSame( 43, $result->applicationId );
	}

	public function test_wrong_otp_rejects_application_by_default(): void {
		$this->otp->expects( $this->once() )->method( 'verify' )->willReturn( false );
		$this->repository->expects( $this->never() )->method( 'create' );

		$this->expectException( \RuntimeException::class );
		$this->service->createApplication( $this->input() );
	}

	private function pendingJoin( string $type = 'contract', ?string $subject = 'inf_ege', bool $issued = false, ?string $linkExpiry = '2030-01-01 00:00:00', ?string $appExpiry = '2030-02-01 00:00:00' ): ApplicationDTO {
		return ApplicationDTO::fromArray( array(
			'id' => 42, 'status' => 'pending_parent', 'join_form_type' => $type, 'join_issued' => (int) $issued,
			'join_code_hash' => 'old-hash', 'join_code_enc' => 'old-enc',
			'join_code_expires_at' => $linkExpiry, 'expires_at' => $appExpiry,
			'subject_key' => $subject, 'created_at' => '', 'updated_at' => '',
		) );
	}

	public function test_copy_issued_link_does_not_mutate_expiry(): void {
		$this->repository->method( 'find' )->willReturn( $this->pendingJoin( issued: true, linkExpiry: '2030-01-05 00:00:00' ) );
		$this->repository->expects( self::never() )->method( 'updatePendingJoin' );
		$result = $this->service->readIssuedJoin( 42, JoinFormType::Contract );
		self::assertStringEndsWith( '/lms/join/old-code', $result->joinUrl );
		self::assertSame( '2030-01-05 00:00:00', $result->expiresAt );
	}

	public function test_copy_unissued_expired_or_changed_link_is_rejected(): void {
		$this->repository->method( 'find' )->willReturnOnConsecutiveCalls(
			$this->pendingJoin(),
			$this->pendingJoin( issued: true, linkExpiry: '2000-01-01 00:00:00' ),
			$this->pendingJoin( issued: true, appExpiry: '2000-01-01 00:00:00' ),
			$this->pendingJoin( 'offer', issued: true )
		);
		$this->repository->expects( self::never() )->method( 'updatePendingJoin' );
		foreach ( array( 'Выданная ссылка', 'Срок ссылки', 'Срок заявки', 'Выданная ссылка' ) as $message ) {
			try {
				$this->service->readIssuedJoin( 42, JoinFormType::Contract );
				self::fail( 'Ожидался отказ.' );
			} catch ( \DomainException $e ) {
				self::assertStringContainsString( $message, $e->getMessage() );
			}
		}
	}

	public function test_stale_create_cannot_renew_issued_link(): void {
		$this->repository->method( 'find' )->willReturn( $this->pendingJoin( issued: true ) );
		$this->repository->expects( self::never() )->method( 'updatePendingJoin' );
		$this->expectException( \DomainException::class );
		$this->service->refreshJoinExpiry( 42, JoinFormType::Contract, false, false );
	}

	public function test_switching_to_offer_replaces_code_and_type(): void {
		$this->repository->method( 'find' )->willReturn( $this->pendingJoin() );
		$this->consents->expects( self::once() )->method( 'getCurrentVersion' )->with( 'public_offer' )->willReturn( 'version' );
		$this->repository->expects( self::once() )->method( 'updatePendingJoin' )->with(
			42, 'old-hash', self::callback( static fn( array $updates ): bool =>
				1 === $updates['join_issued'] && 'offer' === $updates['join_form_type'] && 'hash' === $updates['join_code_hash'] && 'enc' === $updates['join_code_enc']
			)
		)->willReturn( true );
		$result = $this->service->refreshJoinExpiry( 42, JoinFormType::Offer );
		self::assertStringEndsWith( '/lms/join/123456', $result->joinUrl );
	}

	public function test_recopy_same_form_keeps_code(): void {
		$this->repository->method( 'find' )->willReturn( $this->pendingJoin() );
		$this->repository->expects( self::once() )->method( 'updatePendingJoin' )->with(
			42, 'old-hash', self::callback( static fn( array $updates ): bool => ! isset( $updates['join_code_hash'], $updates['join_form_type'] ) )
		)->willReturn( true );
		self::assertStringEndsWith( '/lms/join/old-code', $this->service->refreshJoinExpiry( 42, JoinFormType::Contract )->joinUrl );
	}

	public function test_renew_offer_keeps_code_and_type(): void {
		$this->repository->method( 'find' )->willReturn( $this->pendingJoin( 'offer', issued: true ) );
		$this->consents->method( 'getCurrentVersion' )->willReturn( 'version' );
		$this->repository->expects( self::once() )->method( 'updatePendingJoin' )->with(
			42, 'old-hash', self::callback( static fn( array $updates ): bool =>
				1 === $updates['join_issued'] && ! isset( $updates['join_code_hash'], $updates['join_form_type'] )
			)
		)->willReturn( true );
		self::assertStringEndsWith( '/lms/join/old-code', $this->service->refreshJoinExpiry( 42, JoinFormType::Offer, true )->joinUrl );
	}

	public function test_stale_renew_cannot_switch_form_type(): void {
		$this->repository->method( 'find' )->willReturn( $this->pendingJoin( 'offer', issued: true ) );
		$this->repository->expects( self::never() )->method( 'updatePendingJoin' );
		$this->expectException( \DomainException::class );
		$this->service->refreshJoinExpiry( 42, JoinFormType::Contract, true );
	}

	public function test_offer_requires_direction(): void {
		$this->repository->method( 'find' )->willReturn( $this->pendingJoin( subject: null ) );
		$this->repository->expects( self::never() )->method( 'updatePendingJoin' );
		$this->expectException( \DomainException::class );
		$this->service->refreshJoinExpiry( 42, JoinFormType::Offer );
	}

	public function test_stale_offer_version_cannot_submit(): void {
		$this->repository->method( 'findByJoinCodeHash' )->willReturn( $this->pendingJoin( 'offer' ) );
		$this->consents->method( 'getCurrentVersion' )->willReturn( 'new-version' );
		$this->repository->expects( self::never() )->method( 'updatePendingJoin' );
		$this->expectException( \DomainException::class );
		$this->service->submitParentData( new ParentSubmissionInputDTO(
			'code', 'Иванов', 'Иван', '', '', '', '', '', '', '', 'Адрес', '+79001234567', 'parent@example.com',
			'Иванов', 'Пётр', '', '2010-01-01', '', '', '', 'old-version'
		) );
	}

	public function test_stale_parent_consent_cannot_submit_contract(): void {
		$this->assertStaleParentConsentRejected( 'contract' );
	}

	public function test_stale_parent_consent_cannot_submit_offer(): void {
		$this->assertStaleParentConsentRejected( 'offer' );
	}

	private function assertStaleParentConsentRejected( string $formType ): void {
		$this->repository->method( 'findByJoinCodeHash' )->willReturn( $this->pendingJoin( $formType ) );
		$this->consents->method( 'getCurrentVersion' )->willReturn( 'version' );
		$this->repository->expects( self::never() )->method( 'updatePendingJoin' );
		$this->consents->expects( self::never() )->method( 'recordGuardianConsent' );
		foreach ( array( '', 'old-version' ) as $consentVersion ) {
			try {
				$this->service->submitParentData( new ParentSubmissionInputDTO(
					'code', 'Иванов', 'Иван', '', '', '', '', '', '', '', 'Адрес', '+79001234567', 'parent@example.com',
					'Иванов', 'Пётр', '', '2010-01-01', '', '', '', 'version', $consentVersion
				) );
				self::fail( 'Ожидался отказ при несовпадении редакции согласия.' );
			} catch ( \DomainException $e ) {
				self::assertStringContainsString( 'Редакция согласия', $e->getMessage() );
			}
		}
	}

	public function test_offer_records_consent_and_acknowledgement_after_conditional_update(): void {
		$GLOBALS['wpdb'] = new \wpdb();
		$this->repository->method( 'findByJoinCodeHash' )->willReturn( $this->pendingJoin( 'offer' ) );
		$this->consents->method( 'getCurrentVersion' )->willReturn( 'version' );
		$this->repository->expects( self::once() )->method( 'updatePendingJoin' )->with(
			42, 'old-hash', self::callback( static fn( array $updates ): bool => 'ready_for_review' === $updates['status'] )
		)->willReturn( true );
		$types = array();
		$this->consents->expects( self::exactly( 2 ) )->method( 'recordGuardianConsent' )->willReturnCallback(
			static function ( ?int $appId, string $type, int $forPersonId, $context, ?string $version = null ) use ( &$types ): int {
				$types[$type] = $version;
				return 1;
			}
		);
		$this->service->submitParentData( new ParentSubmissionInputDTO(
			'code', 'Иванов', 'Иван', '', '', '', '', '', '', '', 'Адрес', '+79001234567', 'parent@example.com',
			'Иванов', 'Пётр', '', '2010-01-01', '', '', '', 'version', 'version'
		) );
		self::assertSame( array( 'pd_processing' => 'version', 'offer_read' => 'version' ), $types );
	}
}
