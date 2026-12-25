<?php

declare( strict_types=1 );

namespace Unit\Controllers\System;

use Inc\Controllers\System\PageCacheController;
use Inc\Init;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

// Constants cannot be reset. Each scenario must emulate a separate request.
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState( false )]
final class PageCacheControllerTest extends TestCase {
	public function testRegisteredBeforePageRendering(): void {
		$controller = new PageCacheController();
		$GLOBALS['_fs_test_hook_registrations'] = array();
		$controller->register();
		self::assertContains( PageCacheController::class, Init::getServices() );
		self::assertSame(
			array(
				array( 'type' => 'action', 'hook' => 'init', 'callback' => array( $controller, 'excludeLoggedIn' ), 'priority' => 0, 'args' => 1 ),
				array( 'type' => 'action', 'hook' => 'template_redirect', 'callback' => array( $controller, 'excludePrivateRoutes' ), 'priority' => 0, 'args' => 1 ),
			),
			$GLOBALS['_fs_test_hook_registrations']
		);
	}

	#[DataProvider( 'requests' )]
	public function testExclusion( bool $loggedIn, string $page, bool $early, bool $expected ): void {
		$GLOBALS['_test_logged_in'] = $loggedIn;
		$GLOBALS['_fs_test_page_slug'] = $page;
		$controller = new PageCacheController();
		$controller->excludeLoggedIn();
		self::assertSame( $early, defined( 'DONOTCACHEPAGE' ) );
		$controller->excludePrivateRoutes();
		self::assertSame( $expected, defined( 'DONOTCACHEPAGE' ) );
		if ( $expected ) {
			self::assertTrue( DONOTCACHEPAGE );
		}
	}

	public static function requests(): array {
		return array(
			'logged-in public page' => array( true, 'public', true, true ),
			'logged-in profile' => array( true, 'profile', true, true ),
			'logged-in AJAX (no page)' => array( true, '', true, true ),
			'guest profile redirect' => array( false, 'profile', false, true ),
			'guest sign-in' => array( false, 'sign-in', false, true ),
			'guest public page' => array( false, 'public', false, false ),
			'guest similarly named public page' => array( false, 'profile-help', false, false ),
		);
	}

	public function testExistingExclusionIsNotRedefined(): void {
		define( 'DONOTCACHEPAGE', true );
		$GLOBALS['_test_logged_in'] = true;
		$GLOBALS['_fs_test_page_slug'] = 'profile';
		$controller = new PageCacheController();
		$controller->excludeLoggedIn();
		$controller->excludePrivateRoutes();
		self::assertTrue( DONOTCACHEPAGE );
	}
}
