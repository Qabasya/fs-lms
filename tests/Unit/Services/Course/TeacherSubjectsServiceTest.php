<?php

declare( strict_types=1 );

namespace Unit\Services\Course;

use Inc\Callbacks\Settings\RolesSettingsCallbacks;
use Inc\Callbacks\Subject\SubjectPageCallbacks;
use Inc\Callbacks\System\AdminCallbacks;
use Inc\Controllers\Builders\SubjectsMenuBuilder;
use Inc\Controllers\System\AdminController;
use Inc\DTO\Subject\SubjectDTO;
use Inc\Enums\Access\Capability;
use Inc\Enums\Settings\OptionName;
use Inc\Enums\Wp\PostMetaName;
use Inc\Managers\Person\UserManager;
use Inc\Managers\Wp\MenuManager;
use Inc\Registrars\MenuRegistrar;
use Inc\Repositories\OptionsRepositories\SubjectRepository;
use Inc\Repositories\WPDBRepositories\GroupsRepository;
use Inc\Services\Course\TeacherSubjectsService;
use PHPUnit\Framework\TestCase;

final class TeacherSubjectsServiceTest extends TestCase {
	private TeacherSubjectsService $service;

	protected function setUp(): void {
		parent::setUp();
		fs_test_reset_ajax();
		$subjects = $this->createStub( SubjectRepository::class );
		$subjects->method( 'readActive' )->willReturn( array( 'math' => new SubjectDTO( 'math', 'Математика' ), 'inf' => new SubjectDTO( 'inf', 'Информатика' ) ) );
		$this->service = new TeacherSubjectsService( $this->createStub( GroupsRepository::class ), $subjects );
		foreach ( array( 901 => array( 'lms_teacher', 'lms_methodist' ), 902 => array( 'lms_teacher', 'lms_office' ), 903 => array( 'administrator' ), 904 => array( 'lms_student' ) ) as $id => $roles ) {
			$user = new \WP_User();
			$user->ID = $id;
			$user->roles = $roles;
			$GLOBALS['_fs_test_userdata'][ $id ] = $user;
		}
		unset( $GLOBALS['_test_user_meta'][901] );
	}

	protected function tearDown(): void {
		foreach ( array( 901, 902, 903, 904 ) as $id ) {
			unset( $GLOBALS['_fs_test_userdata'][ $id ], $GLOBALS['_test_user_meta'][ $id ] );
		}
		unset( $GLOBALS['_test_user_meta_fail'], $GLOBALS['_fs_test_can_callback'] );
		fs_test_reset_ajax();
		parent::tearDown();
	}

	public function test_explicit_empty_is_not_unconfigured_and_two_roles_share_one_list(): void {
		self::assertNull( $this->service->assignedSubjectKeys( 901 ) );
		self::assertFalse( $this->service->permitsAssignedSubject( 901, 'math' ) );
		self::assertSame( array( 'math', 'inf' ), $this->service->saveAssignedSubjects( 901, array( 'inf', 'math', 'inf' ) ) );
		self::assertSame( array( 'math', 'inf' ), $this->service->assignedSubjectKeys( 901 ) );
		self::assertTrue( $this->service->permitsAssignedSubject( 901, 'math' ) );
		self::assertTrue( $this->service->permitsAssignedSubject( 901, 'inf' ) );
		self::assertFalse( $this->service->permitsAssignedSubject( 901, 'physics' ) );
		self::assertSame( array(), $this->service->saveAssignedSubjects( 901, array() ) );
		self::assertSame( array(), $this->service->assignedSubjectKeys( 901 ) );
		self::assertFalse( $this->service->permitsAssignedSubject( 901, 'math' ) );
		self::assertTrue( $this->service->permitsAssignedSubject( 902, 'math' ) );
		self::assertTrue( $this->service->permitsAssignedSubject( 903, 'inf' ) );
		self::assertFalse( $this->service->permitsAssignedSubject( 904, 'math' ) );
	}

	public function test_failed_update_does_not_report_success(): void {
		$this->service->saveAssignedSubjects( 901, array( 'math' ) );
		$GLOBALS['_test_user_meta_fail'] = true;
		$this->expectException( \RuntimeException::class );
		$this->service->saveAssignedSubjects( 901, array( 'inf' ) );
	}

	public function test_rollout_checks_private_subjects_and_revoke_without_switching_existing_database(): void {
		$previous = $GLOBALS['_test_options'] ?? array();
		try {
			$GLOBALS['_test_options'][ OptionName::Subjects->value ] = array(
				'math' => array( 'key' => 'math', 'name' => 'Математика' ),
				'inf' => array( 'key' => 'inf', 'name' => 'Информатика' ),
				'archived' => array( 'key' => 'archived', 'name' => 'Архив', 'archived' => true ),
			);
			unset( $GLOBALS['_test_options'][ OptionName::StaffSubjectAccess->value ] );
			self::assertTrue( TeacherSubjectsService::allowsSubject( 901, 'math' ) );
			$GLOBALS['_test_options'][ OptionName::StaffSubjectAccess->value ] = '1';
			self::assertFalse( TeacherSubjectsService::allowsSubject( 901, 'math' ) );
			$this->service->saveAssignedSubjects( 901, array( 'math' ) );
			self::assertSame( array( 'math' ), TeacherSubjectsService::filterKeys( 901, array( 'math', 'inf', 'archived' ) ) );
			$foreign = new \WP_Post( array( 'ID' => 93001, 'post_type' => 'inf_tasks', 'post_status' => 'publish' ) );
			$problem = new \WP_Post( array( 'ID' => 93002, 'post_type' => 'fs_lms_problems', 'post_status' => 'private' ) );
			self::assertFalse( TeacherSubjectsService::allowsPost( 901, $foreign ) );
			self::assertFalse( TeacherSubjectsService::allowsPost( 901, $problem ) );
			update_post_meta( 93002, PostMetaName::BankTaskSubject->value, 'math' );
			self::assertTrue( TeacherSubjectsService::allowsPost( 901, $problem ) );
			$this->service->saveAssignedSubjects( 901, array() );
			self::assertFalse( TeacherSubjectsService::allowsPost( 901, $problem ) );
			self::assertTrue( TeacherSubjectsService::allowsPost( 902, $foreign ) );
		} finally {
			$GLOBALS['_test_options'] = $previous;
			unset( $GLOBALS['_fs_test_meta'][93002] );
		}
	}

	public function test_invalid_mixed_list_does_not_replace_existing_value(): void {
		$this->service->saveAssignedSubjects( 901, array( 'math' ) );
		foreach ( array( array( 'math', 'archived' ), array( 'math', 5 ), (object) array( '0' => 'inf' ), null ) as $invalid ) {
			try {
				$this->service->saveAssignedSubjects( 901, $invalid );
				self::fail( 'Invalid input accepted' );
			} catch ( \InvalidArgumentException ) {
				self::assertSame( array( 'math' ), $this->service->assignedSubjectKeys( 901 ) );
			}
		}
	}

	public function test_subject_menu_uses_authenticated_actor_only_after_admin_menu_hook(): void {
		$previous = $GLOBALS['_test_options'] ?? array();
		try {
			$GLOBALS['_test_options'][ OptionName::StaffSubjectAccess->value ] = '1';
			$GLOBALS['_test_options'][ OptionName::Subjects->value ] = array(
				'math' => array( 'key' => 'math', 'name' => 'Math' ),
				'inf' => array( 'key' => 'inf', 'name' => 'Informatics' ),
			);
			$this->service->saveAssignedSubjects( 901, array( 'math' ) );
			self::assertFalse( TeacherSubjectsService::allowsSubject( 0, 'math' ) );
			$hooks = array();
			$GLOBALS['_fs_test_action_collector'] = static function ( string $hook, callable $callback, int $priority ) use ( &$hooks ): void {
				$hooks[ $hook ][ $priority ][] = $callback;
			};
			$registered = array();
			$manager = $this->createMock( MenuManager::class );
			$manager->expects( self::exactly( 3 ) )->method( 'register' )->willReturnCallback( static function ( array $pages, array $subpages ) use ( &$registered ): void {
				$registered[] = array( array_column( $pages, 'menu_slug' ), array_values( array_filter( array_column( $subpages, 'menu_slug' ), static fn( string $slug ): bool => str_starts_with( $slug, 'fs_subject_' ) ) ) );
			} );
			$builder = new SubjectsMenuBuilder( new SubjectRepository(), $this->createStub( SubjectPageCallbacks::class ) );
			$controller = new AdminController( new MenuRegistrar( $manager ), $this->createStub( AdminCallbacks::class ), $builder );
			$controller->register();
			self::assertSame( array(), $registered );
			self::assertCount( 1, $hooks['admin_menu'][10] );
			$build = $hooks['admin_menu'][10][0];
			$GLOBALS['_fs_test_user_id'] = 901;
			$build();
			$GLOBALS['_fs_test_user_id'] = 903;
			$build();
			$GLOBALS['_fs_test_user_id'] = 0;
			$build();
			self::assertSame( array( 'fs_subject_math' ), $registered[0][1] );
			self::assertSame( array( 'fs_subject_math', 'fs_subject_inf' ), $registered[1][1] );
			self::assertSame( array(), $registered[2][1] );
			self::assertContains( \Inc\Enums\Wp\Menu::Subjects->value, $registered[0][0] );
			self::assertNotContains( \Inc\Enums\Wp\Menu::Subjects->value, $registered[2][0] );
		} finally {
			$GLOBALS['_test_options'] = $previous;
			unset( $GLOBALS['_fs_test_action_collector'] );
		}
	}

	public function test_admin_non_staff_and_unknown_user_cannot_have_limits_assigned(): void {
		foreach ( array( 902, 903, 904, 99999 ) as $id ) {
			try {
				$this->service->saveAssignedSubjects( $id, array( 'math' ) );
				self::fail( 'Invalid target accepted' );
			} catch ( \InvalidArgumentException ) {
				self::assertNull( $this->service->assignedSubjectKeys( $id ) );
			}
		}
	}

	public function test_callback_requires_nonce_and_both_existing_administrative_capabilities(): void {
		$callback = new RolesSettingsCallbacks( $this->createStub( UserManager::class ), $this->service );
		$_POST = array( 'user_id' => '901', 'subjects' => '["math"]' );
		foreach ( array( Capability::ManageLmsPlatform, Capability::ManageLmsRoles ) as $missing ) {
			$GLOBALS['_fs_test_can_callback'] = static fn( string $cap ): bool => $cap !== $missing->value;
			self::assertFalse( fs_test_capture_json( $callback->ajaxSaveStaffSubjects( ... ) )->success );
		}
		unset( $GLOBALS['_fs_test_can_callback'] );
		$GLOBALS['_fs_test_nonce_ok'] = false;
		self::assertFalse( fs_test_capture_json( $callback->ajaxSaveStaffSubjects( ... ) )->success );
		self::assertNull( $this->service->assignedSubjectKeys( 901 ) );
		$GLOBALS['_fs_test_nonce_ok'] = true;
		$GLOBALS['_fs_test_user_id'] = 901;
		self::assertFalse( fs_test_capture_json( $callback->ajaxSaveStaffSubjects( ... ) )->success );
		$GLOBALS['_fs_test_user_id'] = 0;
		self::assertTrue( fs_test_capture_json( $callback->ajaxSaveStaffSubjects( ... ) )->success );
		self::assertSame( array( 'math' ), $this->service->assignedSubjectKeys( 901 ) );
		$_POST['subjects'] = '{}';
		self::assertFalse( fs_test_capture_json( $callback->ajaxSaveStaffSubjects( ... ) )->success );
		$_POST['subjects'] = '[]';
		self::assertTrue( fs_test_capture_json( $callback->ajaxSaveStaffSubjects( ... ) )->success );
		self::assertSame( array(), $this->service->assignedSubjectKeys( 901 ) );
	}
}
