<?php

declare( strict_types=1 );

namespace Tests\Unit\Services\Exam;

use Inc\Services\Exam\ExamAccessGuard;
use Inc\Repositories\WPDBRepositories\GroupsRepository;
use Inc\Enums\Access\Capability;
use PHPUnit\Framework\TestCase;
use Tests\Support\ExamFixtures;

class ExamAccessGuardTest extends TestCase {

	use ExamFixtures;

	private GroupsRepository $groups;
	private ExamAccessGuard $guard;

	protected function setUp(): void {
		$this->groups = $this->createMock( GroupsRepository::class );
		$this->guard = $this->makeGuard();
	}

	private function makeGuard( ?\Inc\Managers\Person\UserManager $users = null, ?\Inc\Services\Exam\ExamFormatRegistry $formats = null ): ExamAccessGuard {
		return new ExamAccessGuard(
			$this->groups, $users ?? $this->createStub( \Inc\Managers\Person\UserManager::class ),
			$this->createStub( \Inc\Repositories\WPDBRepositories\ExamSessionRepository::class ),
			$this->createStub( \Inc\Repositories\WPDBRepositories\ExamRegistrationRepository::class ),
			$this->createStub( \Inc\Repositories\WPDBRepositories\AssessmentAttemptRepository::class ),
			$formats ?? new \Inc\Services\Exam\ExamFormatRegistry(),
		);
	}

	private function grantCap( int $userId, string $cap, bool $grant = true ): void {
		if ( ! isset( $GLOBALS['_test_user_can'] ) ) {
			$GLOBALS['_test_user_can'] = array();
		}
		if ( ! isset( $GLOBALS['_test_user_can'][ $userId ] ) ) {
			$GLOBALS['_test_user_can'][ $userId ] = array();
		}
		$GLOBALS['_test_user_can'][ $userId ][ $cap ] = $grant;
	}

	public function test_responsible_picker_includes_only_active_teachers_of_the_subject(): void {
		$teacher = new \WP_User();
		$teacher->roles = array( 'lms_teacher' );
		$teacher->display_name = 'Teacher';
		$methodist = new \WP_User();
		$methodist->roles = array( 'lms_methodist' );
		$methodist->display_name = 'Methodist';
		$users = $this->createStub( \Inc\Managers\Person\UserManager::class );
		$users->method( 'find' )->willReturnMap( array( array( 901, $teacher ), array( 902, $methodist ), array( 903, $teacher ), array( 904, $teacher ) ) );
		$guard = $this->makeGuard( $users );
		$own = (object) array( 'teacher_id' => 901, 'subject_key' => 'inf_ege', 'deleted_at' => null );
		$this->groups->method( 'findBySubjectKey' )->with( 'inf_ege' )->willReturn( array(
			$own, $own, (object) array( 'teacher_id' => 902, 'deleted_at' => null ),
			(object) array( 'teacher_id' => 903, 'deleted_at' => null ),
			(object) array( 'teacher_id' => 904, 'deleted_at' => '2025-01-01' ),
		) );
		$this->groups->method( 'findByTeacherId' )->with( 901 )->willReturn( array( $own ) );
		foreach ( array( 901, 902, 904 ) as $id ) {
			$this->grantCap( $id, Capability::ManageExams->value );
			$this->grantCap( $id, Capability::ManageLmsTeaching->value );
		}
		$this->grantCap( 902, Capability::ManageSubjects->value );
		$this->grantCap( 905, Capability::ManageExams->value );
		$this->grantCap( 905, Capability::ManageLmsPlatform->value );
		try {
			self::assertSame( array( array( 'id' => 901, 'name' => 'Teacher' ) ), $guard->responsibleChoices( 'inf_ege' ) );
			self::assertTrue( $guard->canBeResponsible( 901, 'inf_ege' ) );
			self::assertFalse( $guard->canBeResponsible( 901, 'inf_oge' ) );
			self::assertFalse( $guard->canBeResponsible( 902, 'inf_ege' ) );
			self::assertFalse( $guard->canAssignResponsible( 902 ) );
			self::assertTrue( $guard->canAssignResponsible( 905 ) );
		} finally {
			foreach ( range( 901, 905 ) as $id ) {
				unset( $GLOBALS['_test_user_can'][ $id ] );
			}
		}
	}

	public function test_assigned_session_requires_current_subject_grant(): void {
		$previous = $GLOBALS['_test_options'] ?? array();
		$user = new \WP_User();
		$user->ID = 950;
		$user->roles = array( 'lms_teacher' );
		$GLOBALS['_fs_test_userdata'][950] = $user;
		$this->grantCap( 950, Capability::ManageExams->value );
		$this->grantCap( 950, Capability::ManageLmsTeaching->value );
		$event = $this->examEvent( array( 'status' => 'published' ) );
		$own = $this->examSession( array( 'responsible_user_id' => '950' ) );
		$foreign = $this->examSession( array( 'responsible_user_id' => '951' ) );
		try {
			$GLOBALS['_test_options']['fs_lms_staff_subject_access'] = '1';
			$GLOBALS['_test_options']['fs_lms_subjects_list'] = array( $event->subjectKey => array( 'key' => $event->subjectKey, 'name' => 'Exam' ) );
			self::assertFalse( $this->guard->canConductSession( 950, $own, $event ) );
			update_user_meta( 950, 'fs_lms_staff_subjects', array( $event->subjectKey ) );
			self::assertTrue( $this->guard->canConductSession( 950, $own, $event ) );
			self::assertFalse( $this->guard->canConductSession( 950, $foreign, $event ) );
			update_user_meta( 950, 'fs_lms_staff_subjects', array() );
			self::assertFalse( $this->guard->canConductSession( 950, $own, $event ) );
		} finally {
			$GLOBALS['_test_options'] = $previous;
			unset( $GLOBALS['_fs_test_userdata'][950], $GLOBALS['_test_user_can'][950], $GLOBALS['_test_user_meta'][950] );
		}
	}

	public function test_conduct_scope_follows_responsible_teacher_not_subject_groups(): void {
		$event = $this->examEvent( array( 'status' => 'published' ) );
		$own = $this->examSession( array( 'responsible_user_id' => '911' ) );
		$foreign = $this->examSession( array( 'id' => '8', 'responsible_user_id' => '912' ) );
		foreach ( array( 911, 912, 913 ) as $id ) {
			$this->grantCap( $id, Capability::ManageExams->value );
		}
		$this->grantCap( 911, Capability::ManageLmsTeaching->value );
		$this->grantCap( 912, Capability::ManageSubjects->value );
		$this->grantCap( 913, Capability::ManageLmsPlatform->value );
		try {
			self::assertTrue( $this->guard->canConductSession( 911, $own, $event ) );
			self::assertFalse( $this->guard->canConductSession( 911, $foreign, $event ) );
			self::assertFalse( $this->guard->canConductSession( 912, $foreign, $event ) );
			self::assertTrue( $this->guard->canConductSession( 913, $foreign, $event ) );
			self::assertFalse( $this->guard->canConductSession( 913, $foreign, $this->examEvent( array( 'id' => '4' ) ) ) );
		} finally {
			foreach ( array( 911, 912, 913 ) as $id ) {
				unset( $GLOBALS['_test_user_can'][ $id ] );
			}
		}
	}

	public function test_combined_roles_conduct_only_assigned_sessions_in_teacher_view(): void {
		$userId = 914;
		$this->grantCap( $userId, Capability::ManageExams->value );
		$this->grantCap( $userId, Capability::ManageLmsTeaching->value );
		$this->grantCap( $userId, Capability::ManageLmsPlatform->value );
		$event = $this->examEvent( array( 'status' => 'published' ) );
		$own = $this->examSession( array( 'responsible_user_id' => '914' ) );
		$foreign = $this->examSession( array( 'responsible_user_id' => '915' ) );
		try {
			self::assertTrue( $this->guard->canConductSession( $userId, $foreign, $event ) );
			self::assertTrue( $this->guard->canConductSession( $userId, $own, $event, true ) );
			self::assertFalse( $this->guard->canConductSession( $userId, $foreign, $event, true ) );
			self::assertFalse( $this->guard->canConductSession( $userId, $own, $this->examEvent( array( 'status' => 'draft' ) ), true ) );
		} finally {
			unset( $GLOBALS['_test_user_can'][ $userId ] );
		}
	}

	public function test_teacher_view_checks_actual_registration_and_guest_session(): void {
		$userId = 914;
		foreach ( array( Capability::ManageExams, Capability::ManageLmsTeaching, Capability::ManageLmsPlatform, Capability::ManageExamGuests ) as $cap ) {
			$this->grantCap( $userId, $cap->value );
		}
		$event = $this->examEvent( array( 'status' => 'published' ) );
		$own = $this->examSession( array( 'responsible_user_id' => '914' ) );
		$foreign = $this->examSession( array( 'id' => '8', 'responsible_user_id' => '915' ) );
		$sessions = $this->createMock( \Inc\Repositories\WPDBRepositories\ExamSessionRepository::class );
		$sessions->method( 'find' )->willReturnMap( array( array( 7, $own ), array( 8, $foreign ) ) );
		$sessions->expects( self::once() )->method( 'findForUpdate' )->with( 8 )->willReturn( $foreign );
		$registration = \Inc\DTO\Exam\ExamRegistrationDTO::fromArray( array( 'id' => 6, 'participation_id' => 4, 'session_id' => 8, 'status' => 'confirmed', 'created_at' => '' ) );
		$registrations = $this->createStub( \Inc\Repositories\WPDBRepositories\ExamRegistrationRepository::class );
		$registrations->method( 'find' )->willReturnMap( array( array( 6, $registration ) ) );
		$guard = new ExamAccessGuard( $this->groups, $this->createStub( \Inc\Managers\Person\UserManager::class ), $sessions, $registrations, $this->createStub( \Inc\Repositories\WPDBRepositories\AssessmentAttemptRepository::class ), new \Inc\Services\Exam\ExamFormatRegistry() );
		$guest = \Inc\DTO\Exam\ExamParticipationDTO::fromArray( array( 'id' => 4, 'event_id' => 3, 'participant_id' => 1, 'audience' => 'guest', 'active_registration_id' => 6, 'transfer_allowed' => true, 'version' => 1, 'created_at' => '', 'updated_at' => '' ) );
		try {
			self::assertTrue( $guard->canConductRegistration( $userId, $registration, $event ) );
			self::assertFalse( $guard->canConductRegistration( $userId, $registration, $event, true, true ) );
			self::assertTrue( $guard->canConductGuestSession( $userId, $own, $event, true ) );
			self::assertTrue( $guard->canConductGuestParticipation( $userId, $guest, $event ) );
			self::assertFalse( $guard->canConductGuestParticipation( $userId, $guest, $event, true ) );
			$attempt = \Inc\DTO\Assessment\AttemptDTO::fromArray( array( 'id' => 5, 'assessment_id' => 500, 'attempt_number' => 1, 'started_at' => '', 'deadline_at' => '', 'exam_participation_id' => 4, 'exam_registration_id' => 6 ) );
			self::assertTrue( $guard->canConductAttempt( $userId, $attempt, $guest, $event ) );
			self::assertFalse( $guard->canConductAttempt( $userId, $attempt, $guest, $event, false, true ) );
			$legacy = \Inc\DTO\Assessment\AttemptDTO::fromArray( array( 'id' => 5, 'assessment_id' => 500, 'attempt_number' => 1, 'started_at' => '', 'deadline_at' => '', 'exam_participation_id' => 4 ) );
			self::assertTrue( $guard->canConductAttempt( $userId, $legacy, $guest, $event ) );
			self::assertFalse( $guard->canConductAttempt( $userId, $legacy, $guest, $event, false, true ) );
		} finally {
			unset( $GLOBALS['_test_user_can'][ $userId ] );
		}
	}
	public function test_teacher_cannot_manage_even_own_subjects(): void {
		$userId = 1;
		$this->grantCap( $userId, Capability::ManageExams->value, true );
		$this->grantCap( $userId, Capability::Admin->value, false );
		$this->grantCap( $userId, Capability::ManageSubjects->value, false );

		$group1 = (object) array( 'id' => 1, 'teacher_id' => $userId, 'name' => 'G1', 'subject_key' => 'inf_ege', 'deleted_at' => null );
		$group2 = (object) array( 'id' => 2, 'teacher_id' => $userId, 'name' => 'G2', 'subject_key' => 'inf_oge', 'deleted_at' => null );

		$this->groups->method( 'findByTeacherId' )->with( $userId )->willReturn( array( $group1, $group2 ) );

		$this->assertFalse( $this->guard->canManageSubject( $userId, 'inf_ege' ) );
		$this->assertFalse( $this->guard->canManageSubject( $userId, 'inf_oge' ) );
		$this->assertFalse( $this->guard->canManageSubject( $userId, 'math' ) );
	}

	public function test_teacher_without_groups_manages_nothing(): void {
		$userId = 1;
		$this->grantCap( $userId, Capability::ManageExams->value, true );
		$this->grantCap( $userId, Capability::Admin->value, false );
		$this->grantCap( $userId, Capability::ManageSubjects->value, false );

		$this->groups->method( 'findByTeacherId' )->with( $userId )->willReturn( array() );

		$this->assertFalse( $this->guard->canManageSubject( $userId, 'inf_ege' ) );
		$this->assertFalse( $this->guard->canManageSubject( $userId, 'python' ) );
	}

	public function test_methodist_cannot_manage_events_globally(): void {
		$userId = 2;
		$this->grantCap( $userId, Capability::ManageExams->value, true );
		$this->grantCap( $userId, Capability::ManageSubjects->value, true );
		$this->grantCap( $userId, Capability::Admin->value, false );

		$this->assertFalse( $this->guard->isGlobal( $userId ) );
		$this->assertFalse( $this->guard->canManageSubject( $userId, 'inf_ege' ) );
		$this->assertFalse( $this->guard->canManageSubject( $userId, 'inf_oge' ) );
	}

	public function test_only_exam_subjects_are_manageable_even_for_global_user(): void {
		$userId = 3;
		$this->grantCap( $userId, Capability::ManageExams->value, true );
		$this->grantCap( $userId, Capability::Admin->value, true );

		$this->assertFalse( $this->guard->canManageSubject( $userId, 'python' ) );
		$this->assertSame(
			array( 'inf_ege', 'inf_oge' ),
			$this->guard->manageableSubjectKeys( $userId, array( 'python', 'inf_ege', 'robo', 'inf_oge' ) )
		);
	}

	public function test_configured_subjects_appear_without_a_hardcoded_list(): void {
		$subjects = $this->createStub( \Inc\Repositories\OptionsRepositories\SubjectRepository::class );
		$subjects->method( 'getByKey' )->willReturnMap( array(
			array( 'rus_ege', new \Inc\DTO\Subject\SubjectDTO( 'rus_ege', 'Русский', examProfile: array( 'kind' => 'ege_hybrid' ) ) ),
			array( 'inf_oge', new \Inc\DTO\Subject\SubjectDTO( 'inf_oge', 'Информатика', examProfile: array() ) ),
		) );
		$guard = $this->makeGuard( formats: new \Inc\Services\Exam\ExamFormatRegistry( subjects: $subjects ) );
		$this->grantCap( 3, Capability::ManageExams->value, true );
		$this->grantCap( 3, Capability::Admin->value, true );
		self::assertSame( array( 'inf_ege', 'math_ege', 'rus_ege' ), $guard->manageableSubjectKeys( 3, array( 'inf_ege', 'inf_oge', 'math_ege', 'rus_ege', 'python' ) ) );
		self::assertTrue( $guard->canManageSubject( 3, 'math_ege' ) );
		self::assertTrue( $guard->canManageSubject( 3, 'rus_ege' ) );
		self::assertFalse( $guard->canManageSubject( 3, 'inf_oge' ) );

		$this->teacherOf( 10, 'rus_ege' );
		self::assertFalse( $guard->canManageSubject( 10, 'rus_ege' ) );
		self::assertFalse( $guard->canManageSubject( 10, 'math_ege' ) );
	}

	public function test_admin_is_global(): void {
		$userId = 3;
		$this->grantCap( $userId, Capability::ManageExams->value, true );
		$this->grantCap( $userId, Capability::Admin->value, true );

		$this->assertTrue( $this->guard->isGlobal( $userId ) );
		$this->assertTrue( $this->guard->canManageSubject( $userId, 'inf_ege' ) );
	}

	public function test_office_cannot_manage_any_subject(): void {
		$userId = 4;
		$this->grantCap( $userId, Capability::ManageExams->value, false );
		$this->grantCap( $userId, Capability::ManageSubjects->value, true );

		$this->assertFalse( $this->guard->canManageSubject( $userId, 'inf_ege' ) );
	}

	public function test_user_without_manage_exams_is_denied_even_for_own_group(): void {
		$userId = 1;
		$this->grantCap( $userId, Capability::ManageExams->value, false );

		$group = (object) array( 'id' => 1, 'teacher_id' => $userId, 'name' => 'G1', 'subject_key' => 'inf_ege', 'deleted_at' => null );
		$this->groups->method( 'findByTeacherId' )->with( $userId )->willReturn( array( $group ) );

		$this->assertFalse( $this->guard->canManageSubject( $userId, 'inf_ege' ) );
	}

	private function teacherOf( int $userId, string ...$subjects ): void {
		$this->grantCap( $userId, Capability::ManageExams->value, true );
		$this->grantCap( $userId, Capability::Admin->value, false );
		$this->grantCap( $userId, Capability::ManageSubjects->value, false );

		$groups = array();
		foreach ( $subjects as $i => $subject ) {
			$groups[] = (object) array( 'id' => $i + 1, 'teacher_id' => $userId, 'name' => 'G' . $i, 'subject_key' => $subject, 'deleted_at' => null );
		}
		$this->groups->method( 'findByTeacherId' )->willReturn( $groups );
	}

	public function test_teacher_cannot_manage_own_event_of_own_subject(): void {
		$this->teacherOf( 10, 'inf_ege' );

		$this->assertFalse( $this->guard->canManageEvent( 10, $this->examEvent( array( 'owner_user_id' => '10' ) ) ) );
	}

	public function test_teacher_cannot_manage_foreign_event(): void {
		$this->teacherOf( 11, 'inf_ege' );

		$this->assertFalse( $this->guard->canManageEvent( 11, $this->examEvent( array( 'owner_user_id' => '10' ) ) ), 'Тот же предмет, но проведение чужое.' );
	}

	public function test_teacher_loses_own_event_when_subject_is_no_longer_his(): void {
		$this->teacherOf( 10, 'python' );

		$this->assertFalse( $this->guard->canManageEvent( 10, $this->examEvent( array( 'owner_user_id' => '10', 'subject_key' => 'inf_ege' ) ) ) );
	}

	public function test_admin_manages_any_event(): void {
		$this->grantCap( 3, Capability::ManageExams->value, true );
		$this->grantCap( 3, Capability::Admin->value, true );

		$this->assertTrue( $this->guard->canManageEvent( 3, $this->examEvent( array( 'owner_user_id' => '10' ) ) ) );
	}

	public function test_user_without_manage_exams_cannot_manage_own_event(): void {
		$this->grantCap( 10, Capability::ManageExams->value, false );

		$this->assertFalse( $this->guard->canManageEvent( 10, $this->examEvent( array( 'owner_user_id' => '10' ) ) ) );
	}

	public function test_manageable_subject_keys_empty_without_assigned_sessions(): void {
		$userId = 1;
		$this->grantCap( $userId, Capability::ManageExams->value, true );
		$this->grantCap( $userId, Capability::Admin->value, false );
		$this->grantCap( $userId, Capability::ManageSubjects->value, false );

		$group = (object) array( 'id' => 1, 'teacher_id' => $userId, 'name' => 'G1', 'subject_key' => 'inf_ege', 'deleted_at' => null );
		$this->groups->method( 'findByTeacherId' )->with( $userId )->willReturn( array( $group ) );

		$allSubjects = array( 'inf_ege', 'python', 'math' );
		$result = $this->guard->manageableSubjectKeys( $userId, $allSubjects );

		self::assertSame( array(), $result );
	}
}
