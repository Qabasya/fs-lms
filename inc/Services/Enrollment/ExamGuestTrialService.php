<?php

declare( strict_types=1 );

namespace Inc\Services\Enrollment;

use Inc\Contracts\ClockInterface;
use Inc\DTO\Application\ApplicationRecordInputDTO;
use Inc\DTO\Enrollment\StudentDataDTO;
use Inc\DTO\Enrollment\TrialAccessResultDTO;
use Inc\Enums\Enrollment\ApplicationStatus;
use Inc\Repositories\WPDBRepositories\ApplicationRepository;
use Inc\Repositories\WPDBRepositories\ExamLockRepository;
use Inc\Services\Application\JoinCodeService;
use Inc\Services\Application\LoginAvailabilityService;
use Inc\Services\Exam\ApplyPrefillLinkService;
use Inc\Services\Security\CredentialsPolicy;
use Inc\Services\Security\PiiCryptoService;
use Inc\Shared\PluginLogger;

readonly class ExamGuestTrialService {

	public function __construct(
		private ApplicationRepository $applications,
		private ApplyPrefillLinkService $guests,
		private LoginAvailabilityService $logins,
		private CredentialsPolicy $credentials,
		private JoinCodeService $joinCodes,
		private ClockInterface $clock,
		private PiiCryptoService $crypto,
		private TrialAccessService $trial,
		private ExamLockRepository $locks,
	) {}

	public function grant( int $guestId, int $groupId, string $login, string $password ): TrialAccessResultDTO {
		$key = $this->lockGuest( $guestId );
		try {
			return $this->createTrial( $guestId, $groupId, $login, $password );
		} finally {
			$this->locks->release( $key );
		}
	}

	private function createTrial( int $guestId, int $groupId, string $login, string $password ): TrialAccessResultDTO {
		$fields = $this->guests->guestFields( $guestId );
		if ( ! $fields || '' === $fields['last_name'] || '' === $fields['first_name'] ) {
			throw new \DomainException( 'Данные гостя недоступны.' );
		}
		$this->credentials->assertLogin( $login );
		$this->credentials->assertPassword( $password );
		if ( $this->logins->isTaken( $login ) ) {
			throw new \DomainException( 'Этот логин уже занят.' );
		}

		$student = StudentDataDTO::fromArray( $fields + array( 'username' => $login, 'login_password' => $password ) );
		$code    = $this->joinCodes->generate();
		$until   = $this->joinCodes->applicationExpiresAt();
		$now     = $this->clock->now( 'mysql', true );
		$id      = $this->applications->create( new ApplicationRecordInputDTO(
			status: ApplicationStatus::PendingParent->value,
			joinCodeHash: $this->joinCodes->hash( $code ),
			joinCodeEnc: $this->crypto->encrypt( $code ),
			joinCodeExpiresAt: $until,
			studentDataEnc: $this->crypto->encrypt( (string) wp_json_encode( $student->toArray() ) ),
			createdAt: $now,
			updatedAt: $now,
			subjectKey: $fields['subject_key'],
			usernameHash: $this->logins->hash( $login ),
			expiresAt: $until,
			examParticipantId: $guestId,
			promoGuestId: $guestId,
		) );
		if ( $id <= 0 ) {
			throw new \RuntimeException( 'Не удалось создать заявку. Проверьте, не выдан ли гостю промодоступ.' );
		}
		try {
			return $this->trial->grant( $id, $groupId );
		} catch ( \Throwable $e ) {
			$this->removeApplication( $id );
			throw $e;
		}
	}

	public function remove( int $id ): bool {
		$guestId = $this->applications->find( $id )?->promoGuestId;
		if ( null === $guestId ) {
			return false;
		}
		$key = $this->lockGuest( $guestId );
		try {
			return $this->removeApplication( $id );
		} finally {
			$this->locks->release( $key );
		}
	}

	private function lockGuest( int $guestId ): string {
		$key = 'exam_promo_' . $guestId;
		if ( ! $this->locks->acquire( $key, 5 ) ) {
			throw new \RuntimeException( 'Промодоступ этого гостя уже изменяется. Повторите позже.' );
		}
		return $key;
	}

	private function removeApplication( int $id ): bool {
		if ( ! $this->applications->closePromo( $id ) ) {
			return false;
		}
		$personId = $this->applications->find( $id )?->studentPersonId;
		$this->trial->revoke( $id, get_current_user_id() );
		if ( ! $this->applications->forceDelete( $id ) ) {
			throw new \RuntimeException( 'Не удалось удалить промозаявку.' );
		}
		do_action( 'fs_lms_application_permanently_deleted', $id, $personId );
		return true;
	}

	public function cleanup(): void {
		foreach ( $this->applications->duePromos() as $id ) {
			try {
				$this->remove( (int) $id );
			} catch ( \Throwable $e ) {
				PluginLogger::exception( 'PromoCleanup', $e, array( 'application_id' => $id ), true );
			}
		}
	}

	public function filterLogin( mixed $user ): mixed {
		if ( $user instanceof \WP_User && $this->applications->promoBlocksUser( $user->ID ) ) {
			return new \WP_Error( 'promo_expired', 'Срок промодоступа закончился.' );
		}
		return $user;
	}

	/** Истёкший промоаккаунт теряет доступ и при задержке WP-Cron. */
	public function filterCurrentUser( mixed $userId ): mixed {
		return $userId && $this->applications->promoBlocksUser( (int) $userId ) ? 0 : $userId;
	}
}
