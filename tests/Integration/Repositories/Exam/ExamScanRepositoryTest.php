<?php

declare( strict_types=1 );

namespace Integration\Repositories\Exam;

use FakeWpdb;
use Inc\DTO\Exam\ExamScanDTO;
use Inc\Repositories\WPDBRepositories\ExamScanRepository;
use Inc\Services\Security\PiiCryptoService;
use PHPUnit\Framework\TestCase;

class ExamScanRepositoryTest extends TestCase {

	private FakeWpdb $wpdb;
	private PiiCryptoService $crypto;
	private ExamScanRepository $repo;

	protected function setUp(): void {
		parent::setUp();
		$this->wpdb = new class extends FakeWpdb {
			public bool $silent = false;
			public function suppress_errors( bool $new = true ): bool {
				$old = $this->silent;
				$this->silent = $new;
				return $old;
			}
		};
		$this->crypto = new PiiCryptoService();
		$this->repo = new ExamScanRepository( $this->crypto, $this->wpdb );
	}

	private function row( string $id = '11111111111111111111111111111111' ): array {
		return array( 'attempt_id' => 12, 'file_id' => $id, 'name_enc' => $this->crypto->encrypt( 'Работа.pdf' ), 'size_bytes' => 9, 'content' => $this->crypto->encrypt( 'PDF bytes' ) );
	}

	public function test_reads_only_metadata_and_decrypts_name(): void {
		$row = $this->row();
		$this->wpdb->queueRow( $row );
		$meta = $this->repo->metadata( 12 );
		self::assertSame( 'Работа.pdf', $meta->name );
		self::assertSame( 9, $meta->size );
		self::assertStringNotContainsString( 'content', $this->wpdb->lastQuery() );
	}

	public function test_write_encrypts_content_and_name_and_updates_only_attempt(): void {
		$this->wpdb->queueRow( $this->row() );
		$meta = new ExamScanDTO( 12, str_repeat( 'b', 32 ), 'Работа.pdf', 9 );
		self::assertTrue( $this->repo->replace( $meta, 'PDF bytes' ) );
		$query = $this->wpdb->lastQuery();
		self::assertStringContainsString( 'UPDATE', $query );
		self::assertStringContainsString( 'WHERE attempt_id = 12', $query );
		self::assertStringNotContainsString( 'Работа.pdf', $query );
		self::assertStringNotContainsString( 'PDF bytes', $query );
		preg_match_all( "/FROM_BASE64\('([^']+)'\)/", $query, $matches );
		self::assertCount( 2, $matches[1] );
		self::assertSame( 'Работа.pdf', $this->crypto->decrypt( base64_decode( $matches[1][0], true ) ) );
		self::assertSame( 'PDF bytes', $this->crypto->decrypt( base64_decode( $matches[1][1], true ) ) );
		self::assertFalse( $this->wpdb->silent );
	}

	public function test_new_file_creates_one_attempt_row(): void {
		$this->wpdb->queueRow( null );
		self::assertTrue( $this->repo->replace( new ExamScanDTO( 12, str_repeat( 'c', 32 ), 'scan.pdf', 9 ), 'PDF bytes' ) );
		self::assertStringContainsString( 'INSERT INTO', $this->wpdb->lastQuery() );
		self::assertStringNotContainsString( 'ON DUPLICATE', $this->wpdb->lastQuery() );
	}

	public function test_read_binds_attempt_and_current_file_id(): void {
		$id = str_repeat( '1', 32 );
		$this->wpdb->queueRow( $this->row() );
		self::assertSame( 'PDF bytes', $this->repo->read( 12, $id )['content'] );
		self::assertStringContainsString( "WHERE attempt_id = 12 AND file_id = '{$id}'", $this->wpdb->lastQuery() );
		$this->wpdb->queueRow( null );
		self::assertNull( $this->repo->read( 12, str_repeat( 'f', 32 ) ) );
	}

	public function test_truncated_ciphertext_is_not_served(): void {
		$row = $this->row();
		$row['content'] = substr( $row['content'], 0, -1 );
		$this->wpdb->queueRow( $row );
		self::assertNull( $this->repo->read( 12, $row['file_id'] ) );
	}

	public function test_delete_only_scans_of_attempt(): void {
		self::assertTrue( $this->repo->deleteByAttempt( 12 ) );
		self::assertStringContainsString( 'WHERE attempt_id = 12', $this->wpdb->lastQuery() );
	}
}
