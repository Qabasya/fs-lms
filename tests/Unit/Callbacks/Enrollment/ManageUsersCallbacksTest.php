<?php

declare( strict_types=1 );

namespace Unit\Callbacks\Enrollment;

use Inc\Callbacks\Enrollment\ManageUsersCallbacks;
use Inc\Enums\Access\Capability;
use Inc\Services\Enrollment\Pages\ManageUsersView;
use Inc\Services\Enrollment\Pages\UserDirectoryPanel;
use Inc\Enums\Enrollment\UserDirectoryTab;
use Inc\Services\Profile\ProfileNavigation;
use PHPUnit\Framework\TestCase;

final class ManageUsersCallbacksTest extends TestCase {
	protected function setUp(): void {
		parent::setUp();
		fs_test_reset_ajax();
	}

	protected function tearDown(): void {
		unset( $GLOBALS['_fs_test_can_callback'], $GLOBALS['_test_user_can'][21] );
		fs_test_reset_ajax();
		parent::tearDown();
	}

	public function test_denied_or_unknown_tabs_do_not_access_any_data(): void {
		$view = $this->createMock( ManageUsersView::class );
		$view->expects( self::never() )->method( 'leads' );
		$view->expects( self::never() )->method( 'teachers' );
		$panels = $this->createMock( UserDirectoryPanel::class );
		$panels->expects( self::never() )->method( 'render' );
		$callback = new ManageUsersCallbacks( $view, $panels );
		foreach ( array( Capability::ManageLmsPlatform, Capability::ManageApplications, Capability::ManageExamGuests ) as $only ) {
			$GLOBALS['_fs_test_can_callback'] = static fn( string $cap ): bool => $cap === $only->value;
			foreach ( array( 'tab-1', 'tab-2', 'tab-3', 'tab-4', 'tab-5', 'tab-6' ) as $tab ) {
				$_POST = array( 'tab' => $tab );
				self::assertFalse( fs_test_capture_json( $callback->ajaxGetManageUsers( ... ) )->success );
			}
		}
		$GLOBALS['_fs_test_can_callback'] = static fn(): bool => true;
		foreach ( array( 'unknown' ) as $tab ) {
			$_POST = array( 'tab' => $tab );
			self::assertFalse( fs_test_capture_json( $callback->ajaxGetManageUsers( ... ) )->success );
		}
		$_POST = array( 'tab' => 'tab-6' );
		$GLOBALS['_fs_test_nonce_ok'] = false;
		self::assertFalse( fs_test_capture_json( $callback->ajaxGetManageUsers( ... ) )->success );
	}

	public function test_reads_only_requested_native_tab_and_filters(): void {
		$GLOBALS['_fs_test_can_callback'] = static fn(): bool => true;
		$view = $this->createMock( ManageUsersView::class );
		$view->expects( self::once() )->method( 'leads' )->with( 2, array( 'lead_verdict' => 'rejected', 'lead_reason' => '', 'subnet' => '192.0.2.0/24' ) )->willReturn( array( 'total' => 42 ) );
		$view->expects( self::once() )->method( 'teachers' )->with( 1 )->willReturn( array( 'total' => 2 ) );
		$panels = $this->createMock( UserDirectoryPanel::class );
		$panels->expects( self::never() )->method( 'render' );
		$callback = new ManageUsersCallbacks( $view, $panels );
		$_POST = array( 'tab' => 'tab-6', 'paged' => '2', 'lead_verdict' => 'rejected', 'subnet' => '192.0.2.0/24' );
		self::assertSame( 42, fs_test_capture_json( $callback->ajaxGetManageUsers( ... ) )->payload['total'] );
		$_POST = array( 'tab' => 'tab-4' );
		self::assertSame( 2, fs_test_capture_json( $callback->ajaxGetManageUsers( ... ) )->payload['total'] );
	}

	public function test_navigation_only_exposes_permitted_tabs_and_correct_action_nonces(): void {
		$nav = new ProfileNavigation();
		$GLOBALS['_test_user_can'][21] = array( Capability::ManageLmsPlatform->value => true, Capability::ManageExamGuests->value => true );
		$guest = $nav->zones( 21, array(), array() )['manage'];
		self::assertContains( 'manage-users', $guest['screens'] );
		self::assertSame( array( 'tab-7' ), array_column( $guest['users']['tabs'], 'id' ) );
		self::assertArrayNotHasKey( 'security', $guest['users'] );
		$GLOBALS['_test_user_can'][21][Capability::ManageApplications->value] = true;
		unset( $GLOBALS['_test_user_can'][21][Capability::ManageExamGuests->value] );
		$manage = $nav->zones( 21, array(), array() )['manage'];
		self::assertContains( 'manage-users', $manage['screens'] );
		self::assertSame( array( 'tab-1', 'tab-2', 'tab-3', 'tab-4', 'tab-5', 'tab-6' ), array_values( array_column( array_filter( $manage['users']['tabs'], static fn( $tab ) => $tab['native'] ), 'id' ) ) );
		self::assertNotContains( 'tab-7', array_column( $manage['users']['tabs'], 'id' ) );
		self::assertSame( 'delete_leads', $manage['users']['leads']['actions']['deleteSelected'] );
		self::assertSame( 'unlock_user_login', $manage['users']['security']['actions']['unlockUser'] );
		$GLOBALS['_test_user_can'][21][Capability::ManageExamGuests->value] = true;
		self::assertContains( 'tab-7', array_column( $nav->zones( 21, array(), array() )['manage']['users']['tabs'], 'id' ) );
	}

	public function test_five_shared_panels_use_only_permitted_filters_and_rights(): void {
		$view = $this->createMock( ManageUsersView::class );
		$view->expects( self::never() )->method( 'teachers' );
		$view->expects( self::never() )->method( 'leads' );
		$panels = $this->createMock( UserDirectoryPanel::class );
		$panels->expects( self::exactly( 5 ) )->method( 'render' )->willReturnCallback( static function ( UserDirectoryTab $tab, array $filters ): array {
			self::assertSame( $tab->filterKeys(), array_keys( $filters ) );
			self::assertArrayNotHasKey( 'secret', $filters );
			return array( 'html' => $tab->value );
		} );
		$callback = new ManageUsersCallbacks( $view, $panels );
		$GLOBALS['_fs_test_can_callback'] = static fn( string $cap ): bool => in_array( $cap, array( Capability::ManageLmsPlatform->value, Capability::ManageApplications->value ), true );
		$_POST = array( 'tab' => 'tab-7' );
		self::assertFalse( fs_test_capture_json( $callback->ajaxGetManageUsers( ... ) )->success );
		foreach ( array( 'tab-1', 'tab-2', 'tab-3', 'tab-5' ) as $tab ) {
			$_POST = array( 'tab' => $tab, 'secret' => 'hidden', 'paged' => '2' );
			self::assertSame( $tab, fs_test_capture_json( $callback->ajaxGetManageUsers( ... ) )->payload['html'] );
		}
		$GLOBALS['_fs_test_can_callback'] = static fn( string $cap ): bool => in_array( $cap, array( Capability::ManageLmsPlatform->value, Capability::ManageExamGuests->value ), true );
		$_POST = array( 'tab' => 'tab-7' );
		self::assertSame( 'tab-7', fs_test_capture_json( $callback->ajaxGetManageUsers( ... ) )->payload['html'] );
	}

}
