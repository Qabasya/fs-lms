<?php

declare( strict_types=1 );

namespace Inc\Controllers\Person {
	function status_header( int $status ): void { $GLOBALS['_test_export_status'] = $status; }
	function nocache_headers(): void {}
	function get_404_template(): string { return '404.php'; }
}

namespace Unit\Controllers\Person {
	use Inc\Callbacks\Person\PersonUpdateCallbacks;
	use Inc\Callbacks\Person\PersonViewCallbacks;
	use Inc\Callbacks\Person\PiiRevealCallbacks;
	use Inc\Controllers\Person\PiiController;
	use Inc\Enums\Wp\TransientKey;
	use Inc\Managers\Wp\TransientManager;
	use PHPUnit\Framework\TestCase;

	class PiiControllerTest extends TestCase {

		private const string TOKEN = 'aB3CdEfGhIjKlMnOpQrStUvWxYz01234';

		protected function setUp(): void {
			parent::setUp();
			set_query_var( 'fs_lms_page', 'lms_export' );
			$GLOBALS['wp_query'] = new class {
				public function set_404(): void {}
			};
		}

		protected function tearDown(): void {
			unset( $GLOBALS['_fs_test_query_vars']['fs_lms_page'], $GLOBALS['_fs_test_query_vars']['fs_lms_token'], $GLOBALS['wp_query'], $GLOBALS['_test_export_status'] );
			parent::tearDown();
		}

		private function controller( TransientManager $transients ): PiiController {
			return new PiiController(
				$this->createStub( PiiRevealCallbacks::class ),
				$this->createStub( PersonViewCallbacks::class ),
				$this->createStub( PersonUpdateCallbacks::class ),
				$transients,
			);
		}

		public function test_mixed_case_export_token_reaches_download_with_case_sensitive_cache(): void {
			$file = tempnam( sys_get_temp_dir(), 'fs-export-test-' );
			try {
				// The bootstrap transient store is case-sensitive, like Redis.
				$transients = $this->createPartialMock( TransientManager::class, array( 'delete' ) );
				$transients->set( TransientKey::Export, self::TOKEN, array( 'file' => $file ), HOUR_IN_SECONDS );
				set_query_var( 'fs_lms_token', self::TOKEN );

				// Stop just before streaming/exit, which must only be reachable after the correct lookup.
				$transients->expects( self::once() )->method( 'delete' )
					->with( TransientKey::Export, self::TOKEN )
					->willThrowException( new \RuntimeException( 'Download reached' ) );

				$this->expectExceptionMessage( 'Download reached' );
				$this->controller( $transients )->handleExportDownload( 'page.php' );
			} finally {
				delete_transient( TransientKey::Export->for( self::TOKEN ) );
				unlink( $file );
			}
		}

		public function test_unknown_valid_token_returns_404(): void {
			set_query_var( 'fs_lms_token', self::TOKEN );
			$transients = $this->createMock( TransientManager::class );
			$transients->expects( self::once() )->method( 'get' )->with( TransientKey::Export, self::TOKEN )->willReturn( false );
			$transients->expects( self::never() )->method( 'delete' );

			self::assertSame( '404.php', $this->controller( $transients )->handleExportDownload( 'page.php' ) );
			self::assertSame( 404, $GLOBALS['_test_export_status'] );
		}

		public function test_malformed_token_is_rejected_without_cache_lookup(): void {
			$transients = $this->createMock( TransientManager::class );
			$transients->expects( self::never() )->method( 'get' );
			$transients->expects( self::never() )->method( 'delete' );

			foreach ( array( '', '../' . self::TOKEN, self::TOKEN . "\n", array( self::TOKEN ), 'short' ) as $token ) {
				set_query_var( 'fs_lms_token', $token );
				self::assertSame( '404.php', $this->controller( $transients )->handleExportDownload( 'page.php' ) );
				self::assertSame( 404, $GLOBALS['_test_export_status'] );
			}
		}

		public function test_other_pages_are_not_intercepted(): void {
			set_query_var( 'fs_lms_page', 'join' );
			$transients = $this->createMock( TransientManager::class );
			$transients->expects( self::never() )->method( 'get' );

			self::assertSame( 'page.php', $this->controller( $transients )->handleExportDownload( 'page.php' ) );
		}
	}
}
