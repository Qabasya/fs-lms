<?php

declare( strict_types=1 );

namespace Tests\Unit\Migrations;

use Inc\Migrations\Migration_1_0_115;
use PHPUnit\Framework\TestCase;

class PracticeAttemptNumberMigrationTest extends TestCase {

	private \wpdb $original;

	protected function setUp(): void {
		parent::setUp();
		$this->original = $GLOBALS['wpdb'];
	}

	protected function tearDown(): void {
		$GLOBALS['wpdb'] = $this->original;
		parent::tearDown();
	}

	public function test_widens_existing_attempt_number_without_rewriting_rows(): void {
		$db = $this->createMock( \wpdb::class );
		$GLOBALS['wpdb'] = $db;
		$db->method( 'prepare' )->willReturnArgument( 0 );
		$db->method( 'get_row' )->willReturn( array( 'Type' => 'tinyint(3) unsigned' ) );
		$db->expects( self::once() )->method( 'query' )
			->with( 'ALTER TABLE %i MODIFY COLUMN attempt_number int unsigned NOT NULL DEFAULT 1' )
			->willReturn( 0 );
		( new Migration_1_0_115() )->up();
	}

	public function test_does_not_repeat_schema_change_or_narrow_on_rollback(): void {
		$db = $this->createMock( \wpdb::class );
		$GLOBALS['wpdb'] = $db;
		$db->method( 'prepare' )->willReturnArgument( 0 );
		$db->method( 'get_row' )->willReturn( array( 'Type' => 'int(10) unsigned' ) );
		$db->expects( self::never() )->method( 'query' );
		$migration = new Migration_1_0_115();
		$migration->up();
		$migration->down();
	}

	public function test_schema_error_is_not_silently_ignored(): void {
		$db = $this->createMock( \wpdb::class );
		$GLOBALS['wpdb'] = $db;
		$db->method( 'prepare' )->willReturnArgument( 0 );
		$db->method( 'get_row' )->willReturn( array( 'Type' => 'tinyint unsigned' ) );
		$db->method( 'query' )->willReturn( false );
		$this->expectException( \RuntimeException::class );
		( new Migration_1_0_115() )->up();
	}
}
