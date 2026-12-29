<?php

declare( strict_types=1 );

namespace Unit\Services\Course;

use Inc\Managers\Course\WorkManager;
use Inc\Managers\Wp\PostManager;
use PHPUnit\Framework\TestCase;

class WorkRenameTest extends TestCase {
	public function test_update_title_preserves_work_metadata(): void {
		$posts = $this->createMock( PostManager::class );
		$posts->method( 'get' )->willReturn( new \WP_Post( array( 'ID' => 5, 'post_type' => 'inf_works', 'post_title' => 'Old', 'post_status' => 'draft' ) ) );
		$posts->method( 'getMeta' )->willReturn( array( 'item_ids' => array( 9 ), 'task_points' => array( 9 => 4 ), 'max_attempts' => 3 ) );
		$posts->expects( self::once() )->method( 'update' )->with( 5, array( 'post_title' => 'New' ) )->willReturn( true );
		$posts->expects( self::never() )->method( 'updateMeta' );
		self::assertTrue( ( new WorkManager( $posts ) )->rename( 5, 'New', 'Old' ) );
	}

	public function test_stale_title_cannot_overwrite_another_author(): void {
		$posts = $this->createMock( PostManager::class );
		$posts->method( 'get' )->willReturn( new \WP_Post( array( 'ID' => 5, 'post_type' => 'inf_works', 'post_title' => 'Changed', 'post_status' => 'draft' ) ) );
		$posts->method( 'getMeta' )->willReturn( array() );
		$posts->expects( self::never() )->method( 'update' );
		$this->expectException( \InvalidArgumentException::class );
		( new WorkManager( $posts ) )->rename( 5, 'New', 'Old' );
	}
}
