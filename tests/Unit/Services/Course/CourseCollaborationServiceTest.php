<?php

declare( strict_types=1 );

namespace Unit\Services\Course;

use Inc\Enums\Access\Capability;
use Inc\Enums\Access\UserRole;
use Inc\Enums\Course\CourseAuthorAccess;
use Inc\Enums\Profile\NotificationType;
use Inc\Managers\Course\CourseManager;
use Inc\Managers\Person\UserManager;
use Inc\Managers\Wp\PostManager;
use Inc\Repositories\OptionsRepositories\UserRepository;
use Inc\Repositories\WPDBRepositories\GroupsRepository;
use Inc\Services\Course\CourseAuthorAccessService;
use Inc\Services\Course\CourseCollaborationService;
use Inc\Services\Profile\NotificationService;
use Inc\Services\Security\LoginBlockService;
use PHPUnit\Framework\TestCase;

class CourseCollaborationServiceTest extends TestCase {
	private CourseManager $courses;
	private CourseCollaborationService $service;
	private UserRepository $directory;
	private LoginBlockService $blocks;
	private NotificationService $notifications;

	protected function setUp(): void {
		parent::setUp();
		fs_test_reset_posts();
		foreach ( array( 11, 12, 13, 14 ) as $id ) {
			$user = new \WP_User();
			$user->ID = $id;
			$user->display_name = 'Сотрудник ' . $id;
			$user->roles = array( UserRole::FSMethodist->value );
			$GLOBALS['_fs_test_userdata'][ $id ] = $user;
			$GLOBALS['_test_user_can'][ $id ][ Capability::AuthorLmsCourses->value ] = true;
		}
		fs_test_seed_post( array( 'ID' => 80, 'post_type' => 'inf_courses', 'post_author' => 11, 'post_status' => 'draft', 'post_title' => 'Эталон' ) );
		$this->courses = new CourseManager( new PostManager() );
		$groups = $this->createStub( GroupsRepository::class );
		$groups->method( 'withCourseTransaction' )->willReturnCallback( static fn( int $id, callable $fn ) => $fn() );
		$users = new UserManager();
		$access = new CourseAuthorAccessService( $this->courses, $users, $groups );
		$this->directory = $this->createMock( UserRepository::class );
		$this->blocks = $this->createMock( LoginBlockService::class );
		$this->notifications = $this->createMock( NotificationService::class );
		$this->service = new CourseCollaborationService( $this->courses, $access, $users, $this->directory, $this->blocks, $this->notifications );
	}

	protected function tearDown(): void {
		foreach ( array( 11, 12, 13, 14 ) as $id ) {
			unset( $GLOBALS['_fs_test_userdata'][ $id ], $GLOBALS['_test_user_can'][ $id ] );
		}
		parent::tearDown();
	}

	public function test_grant_and_retry_emit_one_notice_and_revocation_retracts_it(): void {
		$this->notifications->expects( self::once() )->method( 'pushFresh' )->with(
			array( 12 ), NotificationType::CourseAccessGranted, 'course-access:80',
			array( 'topic' => 'Эталон', 'access' => 'Только чтение' ), self::stringContains( 'course=80' ), null, 'course', 80
		);
		$this->notifications->expects( self::once() )->method( 'retract' )->with( array( 12 ), 'course-access:80' );
		$settings = $this->service->change( 80, 11, 12, CourseAuthorAccess::View );
		self::assertSame( 11, $settings['owner']['id'] );
		self::assertSame( 'view', $settings['collaborators'][0]['mode'] );
		$this->service->change( 80, 11, 12, CourseAuthorAccess::View );
		self::assertSame( array(), $this->service->change( 80, 11, 12, null )['collaborators'] );
	}

	public function test_search_excludes_owner_existing_and_blocked_users(): void {
		$this->courses->saveCollaborators( 80, array( 12 => 'view' ) );
		$this->directory->expects( self::once() )->method( 'searchCourseAuthors' )->with( '', array( 11, 12 ), 0, 50 )->willReturn( array_values( $GLOBALS['_fs_test_userdata'] ) );
		$this->blocks->method( 'userBlocked' )->willReturnCallback( static fn( int $id ): bool => 13 === $id );
		self::assertSame( array( 14 ), array_column( $this->service->search( 80, 11, '' ), 'id' ) );
	}

	public function test_reader_cannot_open_collaborator_settings_or_search(): void {
		$this->courses->saveCollaborators( 80, array( 12 => 'view' ) );
		$this->directory->expects( self::never() )->method( 'searchCourseAuthors' );
		foreach ( array( fn() => $this->service->settings( 80, 12 ), fn() => $this->service->search( 80, 12, '' ) ) as $operation ) {
			try {
				$operation();
				self::fail( 'Reader cannot manage grants.' );
			} catch ( \InvalidArgumentException $expected ) {
				self::assertStringContainsString( 'нет права', mb_strtolower( $expected->getMessage() ) );
			}
		}
	}
}
