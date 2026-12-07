<?php

declare( strict_types=1 );

namespace Tests\Unit\Services\Enrollment;

use Inc\Contracts\ClockInterface;
use Inc\DTO\Application\ApplicationDTO;
use Inc\DTO\Application\ApplicationRecordInputDTO;
use Inc\DTO\Enrollment\TrialAccessResultDTO;
use Inc\Repositories\WPDBRepositories\ApplicationRepository;
use Inc\Repositories\WPDBRepositories\ExamLockRepository;
use Inc\Services\Application\JoinCodeService;
use Inc\Services\Application\LoginAvailabilityService;
use Inc\Services\Enrollment\ExamGuestTrialService;
use Inc\Services\Enrollment\TrialAccessService;
use Inc\Services\Exam\ApplyPrefillLinkService;
use Inc\Services\Security\CredentialsPolicy;
use Inc\Services\Security\PiiCryptoService;
use PHPUnit\Framework\TestCase;

class ExamGuestTrialServiceTest extends TestCase {

	private ApplicationRepository $apps;
	private TrialAccessService $trial;
	private ExamGuestTrialService $service;

	protected function setUp(): void {
		$this->apps = $this->createMock( ApplicationRepository::class );
		$this->trial = $this->createMock( TrialAccessService::class );
		$guests = $this->createStub( ApplyPrefillLinkService::class );
		$guests->method( 'guestFields' )->willReturn( array(
			'last_name' => 'Иванов', 'first_name' => 'Иван', 'grade' => '11', 'subject_key' => 'inf_ege',
		) );
		$locks = $this->createStub( ExamLockRepository::class );
		$locks->method( 'acquire' )->willReturn( true );
		$crypto = $this->createStub( PiiCryptoService::class );
		$crypto->method( 'encrypt' )->willReturnArgument( 0 );
		$this->service = new ExamGuestTrialService(
			$this->apps, $guests, $this->createStub( LoginAvailabilityService::class ),
			new CredentialsPolicy(), new JoinCodeService( $crypto ), $this->createStub( ClockInterface::class ),
			$crypto, $this->trial, $locks
		);
	}

	public function test_grant_creates_linked_application_without_email_or_birth_date(): void {
		$this->apps->expects( self::once() )->method( 'create' )->willReturnCallback(
			static function ( ApplicationRecordInputDTO $input ): int {
				self::assertSame( 12, $input->promoGuestId );
				self::assertSame( 12, $input->examParticipantId );
				self::assertNull( $input->studentEmailHash );
				self::assertEqualsWithDelta( time() + 20 * DAY_IN_SECONDS, strtotime( $input->expiresAt . ' UTC' ), 2 );
				$student = json_decode( $input->studentDataEnc, true );
				self::assertSame( '', $student['email'] );
				self::assertSame( '', $student['birth_date'] );
				self::assertSame( 'promo12', $student['username'] );
				self::assertSame( 'Secret!12', $student['login_password'] );
				return 25;
			}
		);
		$result = new TrialAccessResultDTO( 9, 'promo12', 'ПРОМО', '' );
		$this->trial->expects( self::once() )->method( 'grant' )->with( 25, 4 )->willReturn( $result );
		self::assertSame( $result, $this->service->grant( 12, 4, 'promo12', 'Secret!12' ) );
	}

	public function test_cleanup_checks_it_still_owns_application_before_removing_access(): void {
		$app = ApplicationDTO::fromArray( array(
			'id' => 25, 'promo_guest_id' => 12, 'student_person_id' => 42, 'status' => 'ready_for_review',
			'created_at' => '', 'updated_at' => '',
		) );
		$this->apps->method( 'duePromos' )->willReturn( array( 25, 26 ) );
		$this->apps->method( 'find' )->willReturn( $app );
		$this->apps->expects( self::exactly( 2 ) )->method( 'closePromo' )->willReturnMap( array( array( 25, true ), array( 26, false ) ) );
		$this->trial->expects( self::once() )->method( 'revoke' )->with( 25, self::anything() )->willReturn( true );
		$this->apps->expects( self::once() )->method( 'forceDelete' )->with( 25 )->willReturn( true );
		$this->service->cleanup();
	}
}
