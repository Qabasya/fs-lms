<?php

declare( strict_types=1 );

namespace Unit\Services\Log;

use Inc\DTO\Log\DataChangeLogDTO;
use Inc\DTO\Log\EmailLogDTO;
use Inc\DTO\Log\LogPageQueryDTO;
use Inc\Enums\Log\LogChannel;
use Inc\Repositories\WPDBRepositories\Log\DataChangeLogRepository;
use Inc\Repositories\WPDBRepositories\Log\EmailLogRepository;
use Inc\Services\Log\Pages\ConsentChangeLogPageProvider;
use Inc\Services\Log\Pages\DataChangeLogPageProvider;
use Inc\Services\Log\Pages\EmailLogPageProvider;
use Inc\Services\Log\Pages\ExportLogPageProvider;
use Inc\Services\Log\Pages\LogOptionsResolver;
use Inc\Services\Log\Pages\ManageLogView;
use Inc\Services\Log\Pages\PiiAccessLogPageProvider;
use PHPUnit\Framework\TestCase;

final class ManageLogViewTest extends TestCase {

	public function test_auth_page_resolves_all_logins_once_and_skips_filter_dictionary_when_requested(): void {
		$repo = $this->createMock( \Inc\Repositories\WPDBRepositories\Log\AuthLogRepository::class );
		$repo->expects( self::never() )->method( 'distinctActions' );
		$repo->expects( self::once() )->method( 'countFiltered' )->willReturn( 100 );
		$ids = array_map( static fn( int $i ) => 'login' . $i, range( 1, 50 ) );
		$rows = array_map( static fn( int $i ) => new \Inc\DTO\Log\AuthLogDTO( $i, 'login' . $i, 'login', 'failure', '192.0.2.1', '', '2026-12-22 12:00:00', 'test', array() ), range( 1, 50 ) );
		$repo->expects( self::once() )->method( 'list' )->willReturn( $rows );
		$names = $this->createMock( \Inc\Repositories\WPDBRepositories\Log\LogNameRepository::class );
		$names->expects( self::once() )->method( 'identifiers' )->with( $ids, true )->willReturn( array( 'login1' => 'WP display' ) );
		$view = new ManageLogView(
			$this->createStub( PiiAccessLogPageProvider::class ),
			$this->createStub( ExportLogPageProvider::class ),
			$this->createStub( DataChangeLogPageProvider::class ),
			$this->createStub( ConsentChangeLogPageProvider::class ),
			$this->createStub( EmailLogPageProvider::class ),
			$this->createStub( \Inc\Services\Log\Pages\EntityAuditLogPageProvider::class ),
			$this->createStub( \Inc\Services\Log\Pages\EnrollmentAuditLogPageProvider::class ),
			new \Inc\Services\Log\Pages\AuthLogPageProvider( $repo ),
			$this->createStub( \Inc\Services\Log\Pages\ContentReportLogPageProvider::class ),
			$this->createStub( \Inc\Services\Log\Pages\ExamLogPageProvider::class ),
			$this->createStub( \Inc\Services\Log\Pages\AttentionLogPageProvider::class ),
			$names,
			$this->createStub( \Inc\Managers\Wp\PostManager::class ),
		);
		$result = $view->data( LogChannel::Auth, new LogPageQueryDTO( 2, 50, 'id', 'DESC', '', '', includeOptions: false ) );
		self::assertCount( 50, $result['rows'] );
		self::assertSame( 'WP display', $result['rows'][0]['login'] );
		self::assertSame( 'login50', $result['rows'][49]['login'] );
		self::assertSame( 100, $result['total'] );
	}

	public function test_data_changes_do_not_serialize_encrypted_values_and_email_reads_post_filters(): void {
		$options = $this->createStub( LogOptionsResolver::class );
		$options->method( 'persons' )->willReturn( array( 42 => 'Person' ) );
		$changes = $this->createMock( DataChangeLogRepository::class );
		$changes->expects( self::once() )->method( 'list' )->with( array( 'target_person_id' => 42 ), 1, 50, 'id', 'DESC' )->willReturn( array(
			new DataChangeLogDTO( 1, 0, null, 0, 'test', 'secret-ciphertext-old', 'secret-ciphertext-new', '2026-12-22 12:00:00' ),
		) );
		$email = $this->createMock( EmailLogRepository::class );
		$email->expects( self::once() )->method( 'list' )->with( array( 'email_type' => 'test', 'status' => 'failed', 'target_person_id' => 42 ), 1, 50, 'id', 'DESC' )->willReturn( array(
			new EmailLogDTO( 2, null, null, 'test', null, null, 'failed', 'private-error', '2026-12-22 12:00:00' ),
		) );
		$view = new ManageLogView(
			$this->createStub( PiiAccessLogPageProvider::class ),
			$this->createStub( ExportLogPageProvider::class ),
			new DataChangeLogPageProvider( $changes, $options ),
			$this->createStub( ConsentChangeLogPageProvider::class ),
			new EmailLogPageProvider( $email, $options ),
			$this->createStub( \Inc\Services\Log\Pages\EntityAuditLogPageProvider::class ),
			$this->createStub( \Inc\Services\Log\Pages\EnrollmentAuditLogPageProvider::class ),
			$this->createStub( \Inc\Services\Log\Pages\AuthLogPageProvider::class ),
			$this->createStub( \Inc\Services\Log\Pages\ContentReportLogPageProvider::class ),
			$this->createStub( \Inc\Services\Log\Pages\ExamLogPageProvider::class ),
			$this->createStub( \Inc\Services\Log\Pages\AttentionLogPageProvider::class ),
			$this->createStub( \Inc\Repositories\WPDBRepositories\Log\LogNameRepository::class ),
			$this->createStub( \Inc\Managers\Wp\PostManager::class ),
		);
		$query = new LogPageQueryDTO( 1, 50, 'id', 'DESC', '', '', personId: 42 );
		$oldPost = $_POST;
		$oldGet = $_GET;
		try {
			$_POST = array( 'email_type' => 'test', 'status' => 'failed' );
			$_GET = array( 'email_type' => 'wrong', 'status' => 'success' );
			$data = $view->data( LogChannel::DataChange, $query );
			self::assertSame( '••••••', $data['rows'][0]['old'] );
			self::assertSame( '••••••', $data['rows'][0]['new'] );
			self::assertStringNotContainsString( 'secret-ciphertext', json_encode( $data ) );
			self::assertSame( 42, $data['filters']->person_id );
			self::assertSame( array( array( 'value' => '42', 'label' => 'Person' ) ), $data['options']->person_id );
			$data = $view->data( LogChannel::Email, $query );
			self::assertSame( 'failed', $data['rows'][0]['status'] );
			self::assertStringNotContainsString( 'private-error', json_encode( $data ) );
		} finally {
			$_POST = $oldPost;
			$_GET = $oldGet;
		}
	}
	public function test_other_channels_project_only_visible_values_and_keep_actor_filter(): void {
		$options = $this->createStub( LogOptionsResolver::class );
		$pii = $this->createMock( \Inc\Repositories\WPDBRepositories\Log\PiiAccessLogRepository::class );
		$pii->expects( self::once() )->method( 'list' )->with( array( 'actor_user_id' => 7 ), 1, 50, 'id', 'DESC' )->willReturn( array(
			new \Inc\DTO\Person\PiiAccessLogDTO( 1, 0, null, 0, 'test', 'test', '192.0.2.1', 'hidden-ua', '2026-12-22 12:00:00' ),
		) );
		$export = $this->createMock( \Inc\Repositories\WPDBRepositories\Log\ExportLogRepository::class );
		$export->expects( self::once() )->method( 'list' )->with( array( 'actor_user_id' => 7, 'data_type' => 'test' ), 1, 50, 'id', 'DESC' )->willReturn( array(
			new \Inc\DTO\Log\ExportLogDTO( 2, 0, null, 'test', 'test', 'test', null, '192.0.2.1', 'hidden-ua', '2026-12-22 12:00:00' ),
			new \Inc\DTO\Log\ExportLogDTO( 4, 0, null, 'test', 'groups', 'test', json_encode( range( 1, 100 ) ), '192.0.2.1', null, '2026-12-22 12:00:00' ),
		) );
		$consents = $this->createMock( \Inc\Repositories\WPDBRepositories\Log\ConsentChangeLogRepository::class );
		$consents->expects( self::once() )->method( 'list' )->with( array( 'consent_type' => 'test' ), 1, 50, 'id', 'DESC' )->willReturn( array(
			new \Inc\DTO\Log\ConsentChangeLogDTO( 3, null, null, null, 'test', 'hidden-old-hash', str_repeat( 'a', 32 ) . 'hidden-tail', null, 'agent', '2026-12-22 12:00:00' ),
		) );
		$names = $this->createMock( \Inc\Repositories\WPDBRepositories\Log\LogNameRepository::class );
		$names->expects( self::once() )->method( 'exportTargets' )->with( 'groups', array( 1, 2, 3 ) )->willReturn( array( 1 => 'A', 3 => 'C' ) );
		$view = new ManageLogView(
			new PiiAccessLogPageProvider( $pii ),
			new ExportLogPageProvider( $export, $options ),
			$this->createStub( DataChangeLogPageProvider::class ),
			new ConsentChangeLogPageProvider( $consents ),
			$this->createStub( EmailLogPageProvider::class ),
			$this->createStub( \Inc\Services\Log\Pages\EntityAuditLogPageProvider::class ),
			$this->createStub( \Inc\Services\Log\Pages\EnrollmentAuditLogPageProvider::class ),
			$this->createStub( \Inc\Services\Log\Pages\AuthLogPageProvider::class ),
			$this->createStub( \Inc\Services\Log\Pages\ContentReportLogPageProvider::class ),
			$this->createStub( \Inc\Services\Log\Pages\ExamLogPageProvider::class ),
			$this->createStub( \Inc\Services\Log\Pages\AttentionLogPageProvider::class ),
			$names,
			$this->createStub( \Inc\Managers\Wp\PostManager::class ),
		);
		$query = new LogPageQueryDTO( 1, 50, 'id', 'DESC', '', '', actorId: 7 );
		$oldPost = $_POST;
		try {
			$_POST = array( 'data_type' => 'test', 'consent_type' => 'test' );
			$data = $view->data( LogChannel::PiiAccess, $query );
			self::assertSame( 7, $data['filters']->actor_id );
			self::assertSame( 'test', $data['rows'][0]['fields'] );
			self::assertStringNotContainsString( 'hidden-ua', json_encode( $data ) );
			$data = $view->data( LogChannel::Export, $query );
			self::assertSame( 7, $data['filters']->actor_id );
			self::assertSame( '—', $data['rows'][0]['targets'] );
			self::assertSame( 'A, #2, C …', $data['rows'][1]['targets'] );
			self::assertStringNotContainsString( 'hidden-ua', json_encode( $data ) );
			$data = $view->data( LogChannel::ConsentChange, $query );
			self::assertSame( str_repeat( 'a', 32 ) . '…', $data['rows'][0]['hash'] );
			self::assertStringNotContainsString( 'hidden-', json_encode( $data ) );
		} finally {
			$_POST = $oldPost;
		}
	}

	public function test_audit_and_auth_post_filters_do_not_use_ajax_action_and_project_safe_details(): void {
		$options = $this->createStub( LogOptionsResolver::class );
		$entities = $this->createMock( \Inc\Repositories\WPDBRepositories\Log\EntityAuditLogRepository::class );
		$entities->expects( self::once() )->method( 'list' )->with( array( 'operation' => 'update', 'entity_type' => 'custom' ), 1, 50, 'id', 'DESC' )->willReturn( array(
			new \Inc\DTO\Log\EntityAuditLogDTO( 1, null, null, \Inc\Enums\Log\OperationType::Update, null, null, '<old>', '192.0.2.1', '2026-12-22 12:00:00', 'custom' ),
		) );
		$enrollment = $this->createMock( \Inc\Repositories\WPDBRepositories\Log\AuditLogRepository::class );
		$enrollment->expects( self::once() )->method( 'list' )->with( array( 'action' => 'test' ), 1, 50, 'id', 'DESC' )->willReturn( array(
			new \Inc\DTO\Log\AuditLogDTO( 2, null, null, 'test', 'application', 42, '{"note":"<note>","private":"hidden"}', '192.0.2.1', null, '2026-12-22 12:00:00' ),
		) );
		$auth = $this->createMock( \Inc\Repositories\WPDBRepositories\Log\AuthLogRepository::class );
		$auth->expects( self::once() )->method( 'list' )->with( array( 'action' => 'test', 'result' => 'failure', 'reason' => 'test', 'login' => 'example' ), 1, 50, 'id', 'DESC' )->willReturn( array(
			new \Inc\DTO\Log\AuthLogDTO( 3, null, 'test', 'failure', '192.0.2.1', 'agent', '2026-12-22 12:00:00', 'test', array( 'note' => '<note>', 'password' => 'hidden' ) ),
		) );
		$view = new ManageLogView(
			$this->createStub( PiiAccessLogPageProvider::class ),
			$this->createStub( ExportLogPageProvider::class ),
			$this->createStub( DataChangeLogPageProvider::class ),
			$this->createStub( ConsentChangeLogPageProvider::class ),
			$this->createStub( EmailLogPageProvider::class ),
			new \Inc\Services\Log\Pages\EntityAuditLogPageProvider( $entities, $options ),
			new \Inc\Services\Log\Pages\EnrollmentAuditLogPageProvider( $enrollment, $options ),
			new \Inc\Services\Log\Pages\AuthLogPageProvider( $auth ),
			$this->createStub( \Inc\Services\Log\Pages\ContentReportLogPageProvider::class ),
			$this->createStub( \Inc\Services\Log\Pages\ExamLogPageProvider::class ),
			$this->createStub( \Inc\Services\Log\Pages\AttentionLogPageProvider::class ),
			$this->createStub( \Inc\Repositories\WPDBRepositories\Log\LogNameRepository::class ),
			$this->createStub( \Inc\Managers\Wp\PostManager::class ),
		);
		$query = new LogPageQueryDTO( 1, 50, 'id', 'DESC', '', '' );
		$oldPost = $_POST;
		$oldGet = $_GET;
		try {
			$_POST = array( 'action' => 'get_manage_log', 'action_filter' => 'test', 'operation' => 'update', 'entity_type' => 'custom', 'result' => 'failure', 'reason' => 'test', 'login' => 'example' );
			$_GET = array( 'action' => 'wrong' );
			$data = $view->data( LogChannel::EntityAudit, $query );
			self::assertSame( 'custom', $data['rows'][0]['type'] );
			self::assertSame( '<old>', $data['rows'][0]['old'] );
			$data = $view->data( LogChannel::EnrollmentAudit, $query );
			self::assertSame( 'Заявка №42', $data['rows'][0]['person'] );
			self::assertSame( '<note>', $data['rows'][0]['note'] );
			self::assertSame( 'test', $data['filters']->action_filter );
			self::assertStringNotContainsString( 'hidden', json_encode( $data ) );
			$data = $view->data( LogChannel::Auth, $query );
			self::assertSame( 'test', $data['filters']->action_filter );
			self::assertSame( array( '<note>' ), $data['rows'][0]['details'] );
			self::assertStringNotContainsString( 'hidden', json_encode( $data ) );
			self::assertNotEmpty( $data['options']->reason );
		} finally {
			$_POST = $oldPost;
			$_GET = $oldGet;
		}
	}

	public function test_report_and_exam_projections_preserve_filters_and_safe_links(): void {
		$reports = $this->createMock( \Inc\Repositories\WPDBRepositories\Log\ContentReportLogRepository::class );
		$reports->expects( self::once() )->method( 'list' )->with( array( 'date_from' => '2026-12-22' ), 1, 50, 'id', 'DESC' )->willReturn( array(
			new \Inc\DTO\Log\ContentReportLogDTO( 1, 0, null, '<text>', 'https://example.test/task', null, 'hidden-ip', '2026-12-22 12:00:00' ),
			new \Inc\DTO\Log\ContentReportLogDTO( 2, 0, null, 'text', 'javascript:alert(1)', null, 'hidden-ip', '2026-12-22 12:00:00' ),
		) );
		$exams = $this->createMock( \Inc\Repositories\WPDBRepositories\Log\ExamLogRepository::class );
		$exams->expects( self::once() )->method( 'list' )->with( array( 'action' => 'event_updated', 'result' => 'failure', 'event_id' => 42, 'person' => 'Test', 'date_from' => '2026-12-22' ), 1, 50, 'id', 'DESC' )->willReturn( array(
			new \Inc\DTO\Log\ExamLogDTO( 3, 'event_updated', 'failure', 'guest', null, null, null, null, null, null, 'Person', '192.0.2.1', array( 'changes' => array( 'grade' => array( 10, 11 ) ), 'reason' => '<text>' ), '2026-12-22 12:00:00' ),
		) );
		$view = new ManageLogView(
			$this->createStub( PiiAccessLogPageProvider::class ),
			$this->createStub( ExportLogPageProvider::class ),
			$this->createStub( DataChangeLogPageProvider::class ),
			$this->createStub( ConsentChangeLogPageProvider::class ),
			$this->createStub( EmailLogPageProvider::class ),
			$this->createStub( \Inc\Services\Log\Pages\EntityAuditLogPageProvider::class ),
			$this->createStub( \Inc\Services\Log\Pages\EnrollmentAuditLogPageProvider::class ),
			$this->createStub( \Inc\Services\Log\Pages\AuthLogPageProvider::class ),
			new \Inc\Services\Log\Pages\ContentReportLogPageProvider( $reports ),
			new \Inc\Services\Log\Pages\ExamLogPageProvider(
				$exams,
				$this->createStub( \Inc\Repositories\WPDBRepositories\ExamEventRepository::class ),
				$this->createStub( \Inc\Repositories\WPDBRepositories\ExamSessionRepository::class ),
				$this->createStub( \Inc\Managers\Person\UserManager::class ),
				$this->createStub( \Inc\Services\Exam\ExamTime::class ),
			),
			$this->createStub( \Inc\Services\Log\Pages\AttentionLogPageProvider::class ),
			$this->createStub( \Inc\Repositories\WPDBRepositories\Log\LogNameRepository::class ),
			$this->createStub( \Inc\Managers\Wp\PostManager::class ),
		);
		$query = new LogPageQueryDTO( 1, 50, 'id', 'DESC', '2026-12-22', '' );
		$oldPost = $_POST;
		try {
			$_POST = array( 'action' => 'get_manage_log', 'action_filter' => 'event_updated', 'result' => 'failure', 'event_id' => '42', 'person' => 'Test' );
			$data = $view->data( LogChannel::ContentReports, $query );
			self::assertSame( 'https://example.test/task', $data['rows'][0]['url'] );
			self::assertSame( '', $data['rows'][1]['url'] );
			self::assertSame( '<text>', $data['rows'][0]['message'] );
			self::assertStringNotContainsString( 'hidden-ip', json_encode( $data ) );
			$data = $view->data( LogChannel::Exams, $query );
			self::assertSame( 'event_updated', $data['filters']->action_filter );
			self::assertSame( 'Гость', $data['rows'][0]['actor'] );
			self::assertSame( array( 'Класс: «10» → «11»', 'reason: <text>' ), $data['rows'][0]['details'] );
		} finally {
			$_POST = $oldPost;
		}
	}

}
