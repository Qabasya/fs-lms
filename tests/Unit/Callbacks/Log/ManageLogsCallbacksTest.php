<?php

declare( strict_types=1 );

namespace Unit\Callbacks\Log;

use Inc\Callbacks\Log\ManageLogsCallbacks;
use Inc\Callbacks\Log\LogsCallbacks;
use Inc\Callbacks\Log\LogArchiveCallbacks;
use Inc\Services\Export\ExportService;
use Inc\DTO\Log\ErrorLogDTO;
use Inc\Enums\Access\Capability;
use Inc\Enums\Log\LogChannel;
use Inc\Services\Log\LogArchiveService;
use Inc\Repositories\WPDBRepositories\Log\ErrorLogRepository;
use Inc\Services\Log\Pages\ErrorLogPageProvider;
use Inc\Services\Log\Pages\ManageLogView;
use Inc\Services\Profile\ProfileNavigation;
use PHPUnit\Framework\TestCase;

final class ManageLogsCallbacksTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		fs_test_reset_ajax();
	}

	protected function tearDown(): void {
		unset( $GLOBALS['_fs_test_can_callback'], $GLOBALS['_test_user_can'][21], $GLOBALS['_fs_test_filter_returns']['fs_lms_log_tabs'] );
		fs_test_reset_ajax();
		parent::tearDown();
	}

	public function test_read_checks_both_permissions_and_nonce_before_accessing_repository(): void {
		$repo = $this->createMock( ErrorLogRepository::class );
		$repo->expects( self::never() )->method( 'countFiltered' );
		$callback = new ManageLogsCallbacks( new ErrorLogPageProvider( $repo ), $this->createStub( ManageLogView::class ), $this->createStub( \Inc\Repositories\WPDBRepositories\Log\LogNameRepository::class ) );
		foreach ( array( Capability::ManageLmsPlatform, Capability::Admin ) as $only ) {
			$GLOBALS['_fs_test_can_callback'] = static fn( string $cap ): bool => $cap === $only->value;
			self::assertFalse( fs_test_capture_json( $callback->ajaxGetManageErrorLog( ... ) )->success );
			self::assertFalse( fs_test_capture_json( $callback->ajaxGetManageLog( ... ) )->success );
		}
		$GLOBALS['_fs_test_can_callback'] = static fn(): bool => true;
		$GLOBALS['_fs_test_nonce_ok'] = false;
		self::assertFalse( fs_test_capture_json( $callback->ajaxGetManageErrorLog( ... ) )->success );
	}

	public function test_error_export_requires_explicit_pii_permission(): void {
		$exporter = $this->createMock( ExportService::class );
		$exporter->expects( self::never() )->method( 'run' );
		$callback = new LogsCallbacks( $exporter );
		$GLOBALS['_fs_test_can_callback'] = static fn( string $cap ): bool => $cap === Capability::ManageLmsPlatform->value;
		self::assertFalse( fs_test_capture_json( $callback->ajaxExportErrorLog( ... ) )->success );
	}

	public function test_filters_and_rows_use_existing_repository_and_hide_url_query(): void {
		$GLOBALS['_fs_test_can_callback'] = static fn(): bool => true;
		$_POST = array( 'ref' => '#abc', 'source' => 'client', 'paged' => '2', 'order' => 'asc', 'orderby' => 'created_at' );
		$_GET = array( 'ref' => 'wrong' );
		$filters = array( 'ref' => 'ABC', 'source' => 'client' );
		$repo = $this->createMock( ErrorLogRepository::class );
		$repo->expects( self::once() )->method( 'countFiltered' )->with( $filters )->willReturn( 51 );
		$repo->expects( self::once() )->method( 'list' )->with( $filters, 2, 50, 'created_at', 'ASC' )->willReturn( array(
			new ErrorLogDTO( 1, 'ABC', 'TEST', '<message>', 'client', null, 'action', 'https://example.test/profile/?token=secret', array( 'a' => array( 1 ) ), '192.0.2.1', 'agent', '2026-12-22 12:00:00' ),
		) );
		$repo->method( 'distinctCodes' )->willReturn( array( 'TEST' ) );
		$callback = new ManageLogsCallbacks( new ErrorLogPageProvider( $repo ), $this->createStub( ManageLogView::class ), $this->createStub( \Inc\Repositories\WPDBRepositories\Log\LogNameRepository::class ) );
		$response = fs_test_capture_json( $callback->ajaxGetManageErrorLog( ... ) );
		self::assertTrue( $response->success );
		$data = $response->payload;
		self::assertSame( 51, $data['total'] );
		self::assertSame( '/profile/', $data['rows'][0]['path'] );
		self::assertSame( '<message>', $data['rows'][0]['message'] );
		self::assertSame( array( array( 'key' => 'a', 'value' => '[1]' ), array( 'key' => 'user_agent', 'value' => 'agent' ) ), $data['rows'][0]['details'] );
		self::assertContains( 'attention', array_column( $data['tabs'], 'id' ) );
	}

	public function test_paging_can_skip_dictionary_without_skipping_count_or_rows(): void {
		$GLOBALS['_fs_test_can_callback'] = static fn(): bool => true;
		$_POST = array( 'paged' => '2', 'skip_options' => '1' );
		$repo = $this->createMock( ErrorLogRepository::class );
		$repo->expects( self::never() )->method( 'distinctCodes' );
		$repo->expects( self::once() )->method( 'countFiltered' )->willReturn( 51 );
		$repo->expects( self::once() )->method( 'list' )->with( array(), 2, 50, 'id', 'DESC' )->willReturn( array() );
		$callback = new ManageLogsCallbacks( new ErrorLogPageProvider( $repo ), $this->createStub( ManageLogView::class ), $this->createStub( \Inc\Repositories\WPDBRepositories\Log\LogNameRepository::class ) );
		$response = fs_test_capture_json( $callback->ajaxGetManageErrorLog( ... ) );
		self::assertTrue( $response->success );
		self::assertNull( $response->payload['codes'] );
		self::assertSame( 51, $response->payload['total'] );
	}

	public function test_generic_endpoint_checks_channel_and_passes_query(): void {
		$GLOBALS['_fs_test_can_callback'] = static fn(): bool => true;
		$repo = $this->createMock( ErrorLogRepository::class );
		$repo->expects( self::never() )->method( 'countFiltered' );
		$view = $this->createMock( ManageLogView::class );
		$view->expects( self::once() )->method( 'data' )->with(
			\Inc\Enums\Log\LogChannel::Email,
			self::callback( static fn( $query ) => 42 === $query->personId && 2 === $query->page && 'created_at' === $query->orderby ),
		)->willReturn( array( 'total' => 1, 'rows' => array(), 'filters' => (object) array() ) );
		$callback = new ManageLogsCallbacks( new ErrorLogPageProvider( $repo ), $view, $this->createStub( \Inc\Repositories\WPDBRepositories\Log\LogNameRepository::class ) );
		$_POST = array( 'tab' => 'unknown-extension' );
		self::assertFalse( fs_test_capture_json( $callback->ajaxGetManageLog( ... ) )->success );
		$_POST = array( 'tab' => 'tab-6', 'person_id' => '42', 'paged' => '2', 'orderby' => 'created_at' );
		$response = fs_test_capture_json( $callback->ajaxGetManageLog( ... ) );
		self::assertTrue( $response->success );
		self::assertSame( 'tab-6', $response->payload['tab'] );
		self::assertCount( 12, array_filter( $response->payload['tabs'], static fn( $tab ) => $tab['native'] ) );
	}

	public function test_new_exports_require_pii_and_use_form_filter_names(): void {
		$exporter = $this->createMock( ExportService::class );
		$exporter->expects( self::exactly( 2 ) )->method( 'run' )->willReturnCallback( static function ( $target, $context ) {
			self::assertContains( $target, array( \Inc\Enums\Export\ExportTarget::LogDataChange, \Inc\Enums\Export\ExportTarget::LogEmail ) );
			self::assertSame( 42, $context['target_person_id'] );
			self::assertArrayNotHasKey( 'person_id', $context );
			return 'https://example.test/download';
		} );
		$callback = new LogsCallbacks( $exporter );
		$GLOBALS['_fs_test_can_callback'] = static fn( string $cap ): bool => $cap === Capability::ManageLmsPlatform->value;
		foreach ( array( 'ajaxExportPiiLog', 'ajaxExportExportLog', 'ajaxExportDataChangeLog', 'ajaxExportConsentChangeLog', 'ajaxExportEmailLog', 'ajaxExportEntityAuditLog', 'ajaxExportEnrollmentLog', 'ajaxExportAuthLog' ) as $method ) {
			self::assertFalse( fs_test_capture_json( $callback->$method( ... ) )->success );
		}
		$GLOBALS['_fs_test_can_callback'] = static fn(): bool => true;
		$_POST = array( 'person_id' => '42' );
		self::assertTrue( fs_test_capture_json( $callback->ajaxExportDataChangeLog( ... ) )->success );
		self::assertTrue( fs_test_capture_json( $callback->ajaxExportEmailLog( ... ) )->success );
	}

	public function test_auth_and_enrollment_export_pass_repository_action_and_reason_filters(): void {
		$exporter = $this->createMock( ExportService::class );
		$exporter->expects( self::exactly( 2 ) )->method( 'run' )->willReturnCallback( static function ( $target, $context ) {
			self::assertSame( 'login_failed', $context['action'] );
			self::assertArrayNotHasKey( 'action_filter', $context );
			if ( \Inc\Enums\Export\ExportTarget::LogAuth === $target ) {
				self::assertSame( 'test', $context['reason'] );
				self::assertSame( 'failure', $context['result'] );
			}
			return 'https://example.test/download';
		} );
		$callback = new LogsCallbacks( $exporter );
		$GLOBALS['_fs_test_can_callback'] = static fn(): bool => true;
		$_POST = array( 'action' => 'export_auth_log', 'action_filter' => 'login_failed', 'reason' => 'test', 'result' => 'failure' );
		self::assertTrue( fs_test_capture_json( $callback->ajaxExportAuthLog( ... ) )->success );
		self::assertTrue( fs_test_capture_json( $callback->ajaxExportEnrollmentLog( ... ) )->success );
	}

	public function test_attention_is_native_and_uses_separate_history_projection(): void {
		$GLOBALS['_fs_test_can_callback'] = static fn(): bool => true;
		$repo = $this->createMock( ErrorLogRepository::class );
		$repo->expects( self::never() )->method( 'countFiltered' );
		$view = $this->createMock( ManageLogView::class );
		$view->expects( self::never() )->method( 'data' );
		$view->expects( self::once() )->method( 'attention' )->with( self::callback( static fn( $query ) => 2 === $query->page && '2026-12-22' === $query->dateFrom ) )->willReturn( array( 'total' => 51, 'rows' => array(), 'filters' => (object) array() ) );
		$callback = new ManageLogsCallbacks( new ErrorLogPageProvider( $repo ), $view, $this->createStub( \Inc\Repositories\WPDBRepositories\Log\LogNameRepository::class ) );
		$_POST = array( 'tab' => 'attention', 'paged' => '2', 'date_from' => '2026-12-22' );
		$response = fs_test_capture_json( $callback->ajaxGetManageLog( ... ) );
		self::assertTrue( $response->success );
		self::assertSame( 'attention', $response->payload['tab'] );
		self::assertSame( 2, $response->payload['page'] );
	}

	public function test_navigation_keeps_legacy_route_without_admin_permission(): void {
		$navigation = new ProfileNavigation();
		$GLOBALS['_test_user_can'][21] = array( Capability::ManageLmsPlatform->value => true );
		$manage = $navigation->zones( 21, array(), array() )['manage'];
		self::assertNotContains( 'manage-logs', $manage['screens'] );
		self::assertTrue( array_column( $manage['nav'], null, 'key' )['manage-logs']['external'] );
		$GLOBALS['_test_user_can'][21][ Capability::Admin->value ] = true;
		$manage = $navigation->zones( 21, array(), array() )['manage'];
		self::assertContains( 'manage-logs', $manage['screens'] );
		self::assertFalse( array_column( $manage['nav'], null, 'key' )['manage-logs']['external'] );
		self::assertSame( 'get_manage_error_log', $manage['logs']['actions']['getErrors'] );
		self::assertArrayNotHasKey( 'export', $manage['logs'] );
		self::assertArrayNotHasKey( 'archive', $manage['logs'] );
		self::assertSame( 'unlock_login_ip', $manage['logs']['security']['actions']['unlockIp'] );
		$GLOBALS['_test_user_can'][21][ Capability::ExportPII->value ] = true;
		$logs = $navigation->zones( 21, array(), array() )['manage']['logs'];
		self::assertArrayHasKey( 'export', $logs );
		self::assertSame( array( 'getStatus' => 'get_log_archive_status', 'exportArchive' => 'export_log_archive', 'purgeArchive' => 'purge_log_archive' ), $logs['archive']['actions'] );
	}

	public function test_archive_checks_both_permissions_and_nonce_on_all_actions(): void {
		$archive = $this->createMock( LogArchiveService::class );
		foreach ( array( 'status', 'export', 'purge' ) as $method ) {
			$archive->expects( self::never() )->method( $method );
		}
		$callback = new LogArchiveCallbacks( $archive );
		foreach ( array( 'ajaxGetLogArchiveStatus', 'ajaxExportLogArchive', 'ajaxPurgeLogArchive' ) as $method ) {
			foreach ( array( Capability::ManageLmsPlatform, Capability::ExportPII ) as $only ) {
				$GLOBALS['_fs_test_nonce_ok'] = true;
				$GLOBALS['_fs_test_can_callback'] = static fn( string $cap ): bool => $cap === $only->value;
				self::assertFalse( fs_test_capture_json( $callback->$method( ... ) )->success );
			}
			$GLOBALS['_fs_test_can_callback'] = static fn(): bool => true;
			$GLOBALS['_fs_test_nonce_ok'] = false;
			self::assertFalse( fs_test_capture_json( $callback->$method( ... ) )->success );
		}
	}

	public function test_extension_tabs_keep_wp_links_without_invoking_extension_loader(): void {
		$GLOBALS['_fs_test_can_callback'] = static fn(): bool => true;
		$tabs = LogChannel::adminTabs();
		$loader = static function (): never { throw new \LogicException( 'Extension loader ran in SPA' ); };
		$tabs['extension-log'] = array( 'label' => 'External log', 'path' => '/extension/log.php', 'load' => $loader );
		$tabs['tab-6']['load'] = $loader;
		$GLOBALS['_fs_test_filter_returns']['fs_lms_log_tabs'] = $tabs;
		$repo = $this->createStub( ErrorLogRepository::class );
		$view = $this->createMock( ManageLogView::class );
		$view->expects( self::never() )->method( 'data' );
		$callback = new ManageLogsCallbacks( new ErrorLogPageProvider( $repo ), $view, $this->createStub( \Inc\Repositories\WPDBRepositories\Log\LogNameRepository::class ) );
		$response = fs_test_capture_json( $callback->ajaxGetManageErrorLog( ... ) );
		self::assertTrue( $response->success );
		$links = array_column( $response->payload['tabs'], null, 'id' );
		foreach ( array( 'extension-log', 'tab-6' ) as $id ) {
			self::assertFalse( $links[$id]['native'] );
			self::assertStringContainsString( 'tab=' . $id, $links[$id]['href'] );
			$_POST = array( 'tab' => $id );
			self::assertFalse( fs_test_capture_json( $callback->ajaxGetManageLog( ... ) )->success );
		}
	}

}
