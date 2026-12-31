<?php

declare( strict_types=1 );

namespace Unit\Services\Course;

use Inc\Repositories\WPDBRepositories\GroupsRepository;
use Inc\Repositories\WPDBRepositories\StudentRecordRepository;
use Inc\Repositories\WPDBRepositories\SubstitutionRepository;
use Inc\Services\Course\GroupAccessGuard;
use PHPUnit\Framework\TestCase;

class GroupAccessGuardTest extends TestCase {

	private \Inc\Services\Enrollment\SelfPacedAccessPolicy $selfPacedAccess;

	private GroupsRepository&\PHPUnit\Framework\MockObject\MockObject $groups;
	private StudentRecordRepository&\PHPUnit\Framework\MockObject\MockObject $studentRecords;
	private SubstitutionRepository&\PHPUnit\Framework\MockObject\MockObject $substitutions;
	private GroupAccessGuard $guard;

	protected function setUp(): void {
		parent::setUp();
		$this->selfPacedAccess = $this->createMock( \Inc\Services\Enrollment\SelfPacedAccessPolicy::class );
		$this->selfPacedAccess->method( 'canContinue' )->willReturn( true );
		$this->selfPacedAccess->method( 'canAccessGroup' )->willReturn( true );
		$this->selfPacedAccess->method( 'canParentAccessGroup' )->willReturn( true );
		$this->groups         = $this->createMock( GroupsRepository::class );
		$this->studentRecords = $this->createMock( StudentRecordRepository::class );
		$this->substitutions  = $this->createMock( SubstitutionRepository::class );
		$this->guard          = new GroupAccessGuard( $this->groups, $this->studentRecords, $this->substitutions, $this->selfPacedAccess );
		$GLOBALS['_test_user_can'] = [];
	}

	public function test_subject_grant_does_not_grant_foreign_group_and_revocation_blocks_journal(): void {
		$previous = $GLOBALS['_test_options'] ?? array();
		$user = new \WP_User();
		$user->ID = 940;
		$user->roles = array( 'lms_teacher', 'lms_methodist' );
		$GLOBALS['_fs_test_userdata'][940] = $user;
		$GLOBALS['_test_user_can'][940] = array( 'manage_lms_teaching' => true, 'assign_lms_group_courses' => true );
		$this->groups->method( 'findById' )->willReturnMap( array(
			array( 7, (object) array( 'teacher_id' => 940, 'subject_key' => 'math' ) ),
			array( 8, (object) array( 'teacher_id' => 941, 'subject_key' => 'math' ) ),
			array( 9, (object) array( 'teacher_id' => 940, 'subject_key' => 'inf' ) ),
		) );
		try {
			$GLOBALS['_test_options']['fs_lms_staff_subject_access'] = '1';
			$GLOBALS['_test_options']['fs_lms_subjects_list'] = array( 'math' => array( 'key' => 'math', 'name' => 'Math' ), 'inf' => array( 'key' => 'inf', 'name' => 'Inf' ) );
			update_user_meta( 940, 'fs_lms_staff_subjects', array( 'math' ) );
			self::assertTrue( $this->guard->canTeachGroup( 7, 940, true ) );
			self::assertTrue( $this->guard->canWriteJournal( 7, 940, true ) );
			self::assertTrue( $this->guard->canPlanGroup( 7, 940 ) );
			self::assertFalse( $this->guard->canTeachGroup( 8, 940, true ) );
			self::assertFalse( $this->guard->canTeachGroup( 9, 940, true ) );
			self::assertFalse( $this->guard->canPlanGroup( 9, 940 ) );
			update_user_meta( 940, 'fs_lms_staff_subjects', array() );
			self::assertFalse( $this->guard->canWriteJournal( 7, 940, true ) );
		} finally {
			$GLOBALS['_test_options'] = $previous;
			unset( $GLOBALS['_fs_test_userdata'][940], $GLOBALS['_test_user_can'][940], $GLOBALS['_test_user_meta'][940] );
		}
	}

	public function test_paused_self_paced_membership_cannot_authorize_direct_player_or_ajax(): void {
		$access = $this->createMock( \Inc\Services\Enrollment\SelfPacedAccessPolicy::class );
		$access->method( 'canAccessGroup' )->with( 7, 42 )->willReturn( false );
		$access->method( 'canParentAccessGroup' )->with( 7, 99 )->willReturn( false );
		$this->studentRecords->expects( self::never() )->method( 'countByGroupAndPerson' );
		$this->studentRecords->expects( self::never() )->method( 'countByGroupAndParent' );
		$guard = new GroupAccessGuard( $this->groups, $this->studentRecords, $this->substitutions, $access );
		self::assertFalse( $guard->isMemberEver( 7, 42 ) );
		self::assertFalse( $guard->isParentOf( 7, 99 ) );
	}

	public function test_author_with_teaching_role_only_gets_delivery_details_in_own_groups(): void {
		$GLOBALS['_test_user_can'][42]['manage_lms_teaching'] = true;
		$GLOBALS['_test_user_can'][42]['author_lms_courses'] = true;
		$GLOBALS['_test_user_can'][99]['author_lms_courses'] = true;
		$this->groups->method( 'findById' )->willReturn( (object) array( 'teacher_id' => 42 ) );
		self::assertTrue( $this->guard->canTeachGroup( 7, 42 ) );
		self::assertFalse( $this->guard->canTeachGroup( 7, 99 ) );
		$GLOBALS['_test_user_can'][99]['manage_lms_teaching'] = true;
		self::assertFalse( $this->guard->canTeachGroup( 7, 99 ) );
		self::assertFalse( $this->guard->canManage( 7, 99 ) );
		$GLOBALS['_test_user_can'][99]['assign_lms_group_courses'] = true;
		$GLOBALS['_test_user_can'][42]['assign_lms_group_courses'] = true;
		self::assertFalse( $this->guard->canPlanGroup( 7, 99 ) );
		self::assertTrue( $this->guard->canPlanGroup( 7, 42 ) );
	}

	public function test_combined_roles_stay_in_assigned_groups_in_teacher_view(): void {
		$GLOBALS['_test_user_can'][42]['manage_lms_platform'] = true;
		$GLOBALS['_test_user_can'][42]['manage_lms_teaching'] = true;
		$this->groups->method( 'findById' )->willReturnMap( array(
			array( 7, (object) array( 'teacher_id' => 42 ) ),
			array( 9, (object) array( 'teacher_id' => 99 ) ),
		) );
		self::assertTrue( $this->guard->canManage( 9, 42 ) );
		self::assertTrue( $this->guard->canWriteJournal( 9, 42 ) );
		self::assertFalse( $this->guard->canManage( 9, 42, true ) );
		self::assertFalse( $this->guard->canWriteJournal( 9, 42, true ) );
		self::assertTrue( $this->guard->canManage( 7, 42, true ) );
		self::assertTrue( $this->guard->canWriteJournal( 7, 42, true ) );
	}
	public function test_can_manage_active_substitute_grant(): void {
		$GLOBALS['_test_user_can'][99]['manage_lms_teaching'] = true;
		$group             = new \stdClass();
		$group->teacher_id = 42;
		$this->groups->method( 'findById' )->willReturn( $group );
		$this->substitutions->method( 'hasUpcomingOrActiveGrant' )->with( 99, 7 )->willReturn( true );

		self::assertTrue( $this->guard->canManage( 7, 99 ) );
	}

	public function test_can_manage_upcoming_substitute_grant_before_valid_from(): void {
		$GLOBALS['_test_user_can'][99]['manage_lms_teaching'] = true;
		$group             = new \stdClass();
		$group->teacher_id = 42;
		$this->groups->method( 'findById' )->willReturn( $group );
		// Замена утверждена, но valid_from ещё не наступил — доступ на чтение уже открыт (T1.A).
		$this->substitutions->method( 'hasUpcomingOrActiveGrant' )->with( 99, 7 )->willReturn( true );

		self::assertTrue( $this->guard->canManage( 7, 99 ) );
	}

	public function test_can_manage_admin_bypasses_group_check(): void {
		$GLOBALS['_test_user_can'][1]['manage_options'] = true;
		$this->groups->expects( self::never() )->method( 'findById' );

		self::assertTrue( $this->guard->canManage( 5, 1 ) );
	}

	public function test_can_manage_teacher_of_group(): void {
		$GLOBALS['_test_user_can'][42]['manage_lms_teaching'] = true;
		$group             = new \stdClass();
		$group->teacher_id = 42;
		$this->groups->method( 'findById' )->with( 7 )->willReturn( $group );

		self::assertTrue( $this->guard->canManage( 7, 42 ) );
	}

	public function test_can_manage_returns_false_for_other_user(): void {
		$group             = new \stdClass();
		$group->teacher_id = 42;
		$this->groups->method( 'findById' )->willReturn( $group );

		self::assertFalse( $this->guard->canManage( 7, 99 ) );
	}

	public function test_can_manage_returns_false_when_group_not_found(): void {
		$this->groups->method( 'findById' )->willReturn( null );

		self::assertFalse( $this->guard->canManage( 99, 1 ) );
	}

	public function test_is_member_ever_returns_true_when_record_exists(): void {
		$this->studentRecords->method( 'countByGroupAndPerson' )->with( 5, 3 )->willReturn( 1 );

		self::assertTrue( $this->guard->isMemberEver( 5, 3 ) );
	}

	/* ── canWriteJournal (T5.7: read-only оригинала в период замены) ─────── */

	public function test_service_group_denies_journal_even_for_admin_but_preserves_management(): void {
		$GLOBALS['_test_user_can'][1]['manage_options'] = true;
		$this->groups->method( 'findById' )->willReturn( (object) array( 'self_paced_course_id' => 100 ) );
		self::assertFalse( $this->guard->canWriteJournal( 7, 1 ) );
		self::assertTrue( $this->guard->canManage( 7, 1 ) );
	}

	public function test_can_write_journal_admin_bypasses_group_check(): void {
		$GLOBALS['_test_user_can'][1]['manage_options'] = true;
		$this->groups->expects( self::once() )->method( 'findById' );

		self::assertTrue( $this->guard->canWriteJournal( 5, 1 ) );
	}

	public function test_can_write_journal_substitute_during_grant(): void {
		$this->substitutions->method( 'hasActiveGrant' )->with( 99, 7 )->willReturn( true );
		$this->groups->expects( self::once() )->method( 'findById' );

		self::assertTrue( $this->guard->canWriteJournal( 7, 99 ) );
	}

	public function test_can_write_journal_permanent_teacher_blocked_during_substitution(): void {
		$group             = new \stdClass();
		$group->teacher_id = 42;
		$this->groups->method( 'findById' )->with( 7 )->willReturn( $group );
		$this->substitutions->method( 'hasActiveGrant' )->willReturn( false );
		$this->substitutions->method( 'findActiveForGroup' )->willReturn( $this->makeSubstitution() );

		// В период активной замены постоянный препод не может писать в журнал.
		self::assertFalse( $this->guard->canWriteJournal( 7, 42 ) );
	}

	public function test_can_write_journal_permanent_teacher_allowed_without_substitution(): void {
		$group             = new \stdClass();
		$group->teacher_id = 42;
		$this->groups->method( 'findById' )->with( 7 )->willReturn( $group );
		$this->substitutions->method( 'hasActiveGrant' )->willReturn( false );
		$this->substitutions->method( 'findActiveForGroup' )->willReturn( null );

		self::assertTrue( $this->guard->canWriteJournal( 7, 42 ) );
	}

	public function test_can_write_journal_returns_false_for_stranger(): void {
		$group             = new \stdClass();
		$group->teacher_id = 42;
		$this->groups->method( 'findById' )->willReturn( $group );
		$this->substitutions->method( 'hasActiveGrant' )->willReturn( false );

		self::assertFalse( $this->guard->canWriteJournal( 7, 99 ) );
	}

	private function makeSubstitution(): \Inc\DTO\Course\SubstitutionDTO {
		return new \Inc\DTO\Course\SubstitutionDTO(
			id                  : 1,
			groupId             : 7,
			originalTeacherId   : 42,
			substituteTeacherId : 99,
			validFrom           : '2026-01-01',
			validTo             : '2030-12-31',
			reason              : null,
			approvedBy          : null,
			createdAt           : '2026-01-01 00:00:00',
		);
	}

	public function test_is_member_ever_returns_false_when_no_record(): void {
		$this->studentRecords->method( 'countByGroupAndPerson' )->willReturn( 0 );

		self::assertFalse( $this->guard->isMemberEver( 5, 3 ) );
	}

	public function test_is_parent_of_returns_true_when_record_exists(): void {
		$this->studentRecords->method( 'countByGroupAndParent' )->with( 5, 7 )->willReturn( 2 );

		self::assertTrue( $this->guard->isParentOf( 5, 7 ) );
	}

	public function test_is_parent_of_returns_false_when_no_record(): void {
		$this->studentRecords->method( 'countByGroupAndParent' )->willReturn( 0 );

		self::assertFalse( $this->guard->isParentOf( 5, 7 ) );
	}
}
