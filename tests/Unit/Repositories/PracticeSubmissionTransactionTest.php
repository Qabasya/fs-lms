<?php

declare( strict_types=1 );

namespace Tests\Unit\Repositories;

use Inc\Repositories\WPDBRepositories\SubmissionRepository;
use PHPUnit\Framework\TestCase;

class PracticeSubmissionTransactionTest extends TestCase {
	public function test_commits_successful_write(): void {
		$db = $this->createMock( \wpdb::class );
		$db->method( 'get_var' )->with( 'SELECT @@in_transaction' )->willReturn( '0' );
		$queries = array();
		$db->expects( self::exactly( 2 ) )->method( 'query' )->willReturnCallback( static function ( $sql ) use ( &$queries ) {
			$queries[] = $sql;
			return 0;
		} );
		self::assertSame( 42, ( new SubmissionRepository( $db ) )->withPracticeTransaction( static fn() => 42 ) );
		self::assertSame( array( 'START TRANSACTION', 'COMMIT' ), $queries );
	}

	public function test_rolls_back_if_writing_later_record_fails(): void {
		$db = $this->createMock( \wpdb::class );
		$db->method( 'get_var' )->willReturn( '0' );
		$queries = array();
		$db->expects( self::exactly( 2 ) )->method( 'query' )->willReturnCallback( static function ( $sql ) use ( &$queries ) {
			$queries[] = $sql;
			return 0;
		} );
		try {
			( new SubmissionRepository( $db ) )->withPracticeTransaction( static fn() => throw new \RuntimeException( 'write failed' ) );
			self::fail( 'Expected exception' );
		} catch ( \RuntimeException $error ) {
			self::assertSame( 'write failed', $error->getMessage() );
		}
		self::assertSame( array( 'START TRANSACTION', 'ROLLBACK' ), $queries );
	}

	public function test_does_not_commit_outer_transaction(): void {
		$db = $this->createMock( \wpdb::class );
		$db->method( 'get_var' )->willReturn( '1' );
		$db->expects( self::never() )->method( 'query' );
		$this->expectException( \RuntimeException::class );
		( new SubmissionRepository( $db ) )->withPracticeTransaction( static fn() => 42 );
	}
}
