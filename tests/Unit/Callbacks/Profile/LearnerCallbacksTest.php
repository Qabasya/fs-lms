<?php

declare( strict_types=1 );

namespace Unit\Callbacks\Profile;

use Inc\Callbacks\Profile\LearnerCallbacks;
use Inc\DTO\Profile\ProfileContext;
use Inc\Enums\Access\UserRole;
use Inc\DTO\Profile\LearnerDashboardDTO;
use Inc\Services\Profile\HomeLayoutService;
use Inc\Services\Log\StudentActivityLogger;
use Inc\Enums\Log\TrackedPage;
use Inc\Services\Profile\LearnerService;
use Inc\Services\Profile\ProfileViewResolver;
use PHPUnit\Framework\TestCase;

class LearnerCallbacksTest extends TestCase {

	private LearnerService&\PHPUnit\Framework\MockObject\MockObject $service;
	private ProfileViewResolver&\PHPUnit\Framework\MockObject\MockObject $resolver;
	private HomeLayoutService&\PHPUnit\Framework\MockObject\MockObject $layouts;
	private StudentActivityLogger&\PHPUnit\Framework\MockObject\MockObject $activity;
	private LearnerCallbacks $cb;

	protected function setUp(): void {
		parent::setUp();
		fs_test_reset_ajax();
		$GLOBALS['_test_logged_in'] = true;
		$this->service  = $this->createMock( LearnerService::class );
		$this->resolver = $this->createMock( ProfileViewResolver::class );
		$this->layouts  = $this->createMock( HomeLayoutService::class );
		$this->layouts->method( 'get' )->willReturn( array( 'sections' => array( 'tiles', 'schedule', 'deadlines' ), 'tiles' => null ) );
		$this->activity = $this->createMock( StudentActivityLogger::class );
		$this->cb       = new LearnerCallbacks( $this->service, $this->resolver, $this->layouts, $this->activity );
	}

	public function test_student_sees_only_self_ignoring_param(): void {
		$this->resolver->method( 'context' )->willReturn(
			new ProfileContext( 1, 5, UserRole::FSStudent, 5, false, array() )
		);
		$this->service->expects( $this->once() )->method( 'build' )->with( 5 )->willReturn( new LearnerDashboardDTO( null, array(), array(), array(), array(), array(), array(), array(), array() ) );
		$_POST = array( 'student_person_id' => '777' ); // попытка подмены игнорируется

		self::assertTrue( fs_test_capture_json( fn() => $this->cb->ajaxGetLearnerProfile() )->success );
	}

	public function test_parent_can_view_own_child(): void {
		$this->resolver->method( 'context' )->willReturn(
			new ProfileContext( 1, 3, UserRole::FSParent, 7, true, array( array( 'personId' => 7, 'name' => 'A' ), array( 'personId' => 8, 'name' => 'B' ) ) )
		);
		$this->service->expects( $this->once() )->method( 'build' )->with( 8 )->willReturn( new LearnerDashboardDTO( null, array(), array(), array(), array(), array(), array(), array(), array() ) );
		$_POST = array( 'student_person_id' => '8' );

		self::assertTrue( fs_test_capture_json( fn() => $this->cb->ajaxGetLearnerProfile() )->success );
	}

	public function test_parent_foreign_child_falls_back_to_default(): void {
		$this->resolver->method( 'context' )->willReturn(
			new ProfileContext( 1, 3, UserRole::FSParent, 7, true, array( array( 'personId' => 7, 'name' => 'A' ) ) )
		);
		$this->service->expects( $this->once() )->method( 'build' )->with( 7 )->willReturn( new LearnerDashboardDTO( null, array(), array(), array(), array(), array(), array(), array(), array() ) );
		$_POST = array( 'student_person_id' => '999' ); // не свой ребёнок → дефолт

		self::assertTrue( fs_test_capture_json( fn() => $this->cb->ajaxGetLearnerProfile() )->success );
	}

	/** Раскладка главной — настройка смотрящего (родитель настраивает свою главную, а не ребёнка): уходит в ответ профиля. */
	public function test_profile_response_carries_the_viewers_home_layout(): void {
		$this->resolver->method( 'context' )->willReturn( new ProfileContext( 1, 5, UserRole::FSStudent, 5, false, array() ) );
		$this->service->method( 'build' )->willReturn( new LearnerDashboardDTO( null, array(), array(), array(), array(), array(), array(), array(), array() ) );
		$_POST = array();

		$r = fs_test_capture_json( fn() => $this->cb->ajaxGetLearnerProfile() );

		self::assertSame( array( 'tiles', 'schedule', 'deadlines' ), $r->payload['home_layout']['sections'] );
		self::assertArrayNotHasKey( 'activity_recorded', $r->payload );
	}

	public function test_save_home_layout_stores_normalized_layout_for_current_user(): void {
		$GLOBALS['_fs_test_user_id'] = 12;
		$this->resolver->method( 'context' )->willReturn( new ProfileContext( 12, 5, UserRole::FSStudent, 5, false, array() ) );
		$layout = array( 'sections' => array( 'deadlines', 'tiles', 'schedule' ), 'tiles' => array( 'streak' ) );
		$this->layouts->expects( $this->once() )->method( 'save' )->with( 12, $layout, UserRole::FSStudent )->willReturn( $layout );
		$_POST = array( 'layout' => wp_json_encode( $layout ) );

		try {
			$r = fs_test_capture_json( fn() => $this->cb->ajaxSaveHomeLayout() );
		} finally {
			unset( $GLOBALS['_fs_test_user_id'] );
		}

		self::assertTrue( $r->success );
		self::assertSame( $layout, $r->payload['layout'] );
	}

	public function test_save_home_layout_requires_login_and_valid_json(): void {
		$this->layouts->expects( $this->never() )->method( 'save' );

		$GLOBALS['_test_logged_in'] = false;
		$_POST = array( 'layout' => '{}' );
		self::assertFalse( fs_test_capture_json( fn() => $this->cb->ajaxSaveHomeLayout() )->success );

		$GLOBALS['_test_logged_in'] = true;
		$_POST = array( 'layout' => 'не json' );
		self::assertFalse( fs_test_capture_json( fn() => $this->cb->ajaxSaveHomeLayout() )->success );
	}

	public function test_staff_save_uses_current_viewer_role_and_never_requested_user(): void {
		$this->resolver->method( 'context' )->willReturn( new ProfileContext( 1, 5, UserRole::FSTeacher, 5, false ) );
		$layout = array( 'tiles' => array( 'to_review' ) );
		$this->layouts->expects( self::once() )->method( 'save' )->with( get_current_user_id(), $layout, UserRole::FSTeacher )->willReturn( $layout );
		$_POST = array( 'layout' => wp_json_encode( $layout ), 'user_id' => 999, 'role' => UserRole::FSOffice->value );
		self::assertTrue( fs_test_capture_json( fn() => $this->cb->ajaxSaveHomeLayout() )->success );
	}

	public function test_role_without_frontend_cabinet_cannot_save(): void {
		$this->resolver->method( 'context' )->willReturn( new ProfileContext( 1, 5, UserRole::FSMethodist, 5, false ) );
		$this->layouts->expects( self::never() )->method( 'save' );
		$_POST = array( 'layout' => '{}' );
		self::assertFalse( fs_test_capture_json( fn() => $this->cb->ajaxSaveHomeLayout() )->success );
	}


	public function test_profile_records_activity_for_actual_child_and_actor(): void {
		$userId = get_current_user_id();
		$this->resolver->method( 'context' )->willReturn( new ProfileContext( $userId, 3, UserRole::FSParent, 7, true, array( array( 'personId' => 7 ), array( 'personId' => 8 ) ) ) );
		$this->service->expects( self::once() )->method( 'build' )->with( 8, false )->willReturn( new LearnerDashboardDTO( null, array(), array(), array(), array(), array(), array(), array(), array() ) );
		$this->activity->expects( self::once() )->method( 'pageViewed' )->with( $userId, 8, TrackedPage::Home );
		$_POST = array( 'student_person_id' => '8', 'activity_page' => 'home', 'activity_security' => 'n', 'user_id' => '999' );
		$r = fs_test_capture_json( fn() => $this->cb->ajaxVisitLearnerProfile() );
		self::assertTrue( $r->success );
		self::assertTrue( $r->payload['activity_recorded'] );
	}

	public function test_no_activity_on_background_read_or_missing_nonce_or_invalid_page(): void {
		$this->resolver->method( 'context' )->willReturn( new ProfileContext( 1, 5, UserRole::FSStudent, 5, false ) );
		$this->service->method( 'build' )->willReturn( new LearnerDashboardDTO( null, array(), array(), array(), array(), array(), array(), array(), array() ) );
		$this->activity->expects( self::never() )->method( 'pageViewed' );
		$_POST = array( 'activity_page' => 'home', 'activity_security' => 'n' );
		$read = fs_test_capture_json( fn() => $this->cb->ajaxGetLearnerProfile() );
		self::assertTrue( $read->success );
		self::assertArrayNotHasKey( 'activity_recorded', $read->payload );
		foreach ( array( array(), array( 'activity_page' => 'home' ), array( 'activity_page' => 'invalid', 'activity_security' => 'n' ) ) as $params ) {
			$_POST = $params;
			$r = fs_test_capture_json( fn() => $this->cb->ajaxVisitLearnerProfile() );
			self::assertTrue( $r->success );
			self::assertFalse( $r->payload['activity_recorded'] ?? false );
		}
	}

	public function test_failed_activity_does_not_break_profile(): void {
		$this->resolver->method( 'context' )->willReturn( new ProfileContext( 1, 5, UserRole::FSStudent, 5, false ) );
		$this->service->method( 'build' )->willReturn( new LearnerDashboardDTO( null, array(), array(), array(), array(), array(), array(), array(), array() ) );
		$this->activity->expects( self::once() )->method( 'pageViewed' )->with( get_current_user_id(), 5, TrackedPage::Grades )->willThrowException( new \RuntimeException( 'test' ) );
		$_POST = array( 'student_person_id' => '999', 'activity_page' => 'grades', 'activity_security' => 'n' );
		$r = fs_test_capture_json( fn() => $this->cb->ajaxVisitLearnerProfile() );
		self::assertTrue( $r->success );
		self::assertFalse( $r->payload['activity_recorded'] );
	}

	public function test_profile_visit_requires_login_and_registered_authenticated_action(): void {
		$GLOBALS['_fs_test_hook_registrations'] = array();
		try {
			$container = new class($this->cb) extends \Inc\Core\Container {
				public array $requested = array();
				public function __construct(private LearnerCallbacks $callback) {}
				public function get(string $class): object {
					$this->requested[] = $class;
					return $this->callback;
				}
			};
			$controller = new \Inc\Controllers\Profile\LearnerProfileController(
				new \Inc\Core\DeferredCallbacks( $container ),
			);
			$controller->register();
			$hooks = array_column( $GLOBALS['_fs_test_hook_registrations'], 'hook' );
			$visitHook = \Inc\Enums\Wp\AjaxHook::VisitLearnerProfile;
			self::assertContains( $visitHook->action(), $hooks );
			self::assertNotContains( $visitHook->noPrivAction(), $hooks );
			self::assertSame( array(), $container->requested );
			$handler = $GLOBALS['_fs_test_hook_registrations'][array_search( $visitHook->action(), $hooks, true )]['callback'];
		} finally {
			unset( $GLOBALS['_fs_test_hook_registrations'] );
		}
		$GLOBALS['_test_logged_in'] = false;
		$this->activity->expects( self::never() )->method( 'pageViewed' );
		$this->service->expects( self::never() )->method( 'build' );
		$_POST = array( 'activity_page' => 'home', 'activity_security' => 'n' );
		self::assertFalse( fs_test_capture_json( $handler )->success );
		self::assertSame( array( LearnerCallbacks::class ), $container->requested );
	}

}
