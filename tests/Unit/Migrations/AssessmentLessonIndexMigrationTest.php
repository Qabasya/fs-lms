<?php

declare( strict_types=1 );

namespace Tests\Unit\Migrations;

use Inc\Migrations\Migration_1_0_117;
use PHPUnit\Framework\TestCase;

class AssessmentLessonIndexMigrationTest extends TestCase {
	private \wpdb $original;

	protected function setUp(): void {
		parent::setUp();
		$this->original = $GLOBALS['wpdb'];
	}

	protected function tearDown(): void {
		$GLOBALS['wpdb'] = $this->original;
		parent::tearDown();
	}

	public function test_index_is_added_once_and_retained_on_rollback(): void {
		$db = $this->createMock( \wpdb::class );
		$GLOBALS['wpdb'] = $db;
		$db->method( 'prepare' )->willReturnArgument( 0 );
		$db->method( 'get_var' )->willReturn( null, 'existing' );
		$db->expects( self::once() )->method( 'query' )
			->with( 'ALTER TABLE %i ADD KEY group_lesson_attempt (group_lesson_id, exam_participation_id)' )->willReturn( 0 );
		$migration = new Migration_1_0_117();
		self::assertSame( '1.0.117', $migration->version() );
		$migration->up();
		$migration->up();
		$migration->down();
	}

	public function test_failed_index_creation_is_not_marked_successful(): void {
		$db = $this->createMock( \wpdb::class );
		$GLOBALS['wpdb'] = $db;
		$db->method( 'prepare' )->willReturnArgument( 0 );
		$db->method( 'get_var' )->willReturn( null );
		$db->method( 'query' )->willReturn( false );
		$this->expectException( \RuntimeException::class );
		( new Migration_1_0_117() )->up();
	}
}
