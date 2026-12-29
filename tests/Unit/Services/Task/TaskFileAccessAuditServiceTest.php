<?php

declare( strict_types=1 );

namespace Unit\Services\Task;

use Inc\Managers\Wp\MediaManager;
use Inc\Managers\Wp\PostManager;
use Inc\Repositories\OptionsRepositories\SubjectRepository;
use Inc\Services\Task\TaskBulkFileService;
use Inc\Services\Task\TaskFileAccessAuditService;
use Inc\Services\Course\ContentUsageService;
use PHPUnit\Framework\TestCase;

class TaskFileAccessAuditServiceTest extends TestCase {
	public function test_inventory_reports_mixed_paths_private_attachments_and_missing_files_without_writing(): void {
		$root = sys_get_temp_dir() . '/fs-lms-access-' . uniqid();
		mkdir( $root );
		file_put_contents( $root . '/shared.txt', 'shared' );
		file_put_contents( $root . '/private.txt', 'private' );
		$GLOBALS['_fs_test_upload_dir'] = array( 'basedir' => $root, 'baseurl' => 'https://site.example/uploads' );
		try {
			$posts = $this->createMock( PostManager::class );
			$posts->method( 'query' )->willReturnCallback( static function ( string $type ): array {
				$rows = match ( $type ) {
					'fs_lms_problems' => array( new \WP_Post( array( 'ID' => 2, 'post_type' => $type, 'post_status' => 'publish' ) ) ),
					'inf_tasks' => array(
						new \WP_Post( array( 'ID' => 1, 'post_type' => $type, 'post_status' => 'publish' ) ),
						new \WP_Post( array( 'ID' => 3, 'post_type' => $type, 'post_status' => 'draft' ) ),
					),
					default => array(),
				};
				return array( 'posts' => $rows, 'total' => count( $rows ) );
			} );
			$posts->method( 'taskMeta' )->willReturnMap( array(
				array( 1, array( 'file' => 'https://site.example/uploads/shared.txt' ) ),
				array( 2, array( 'file' => 'http://site.example/uploads/shared.txt', 'file_secondary' => 'https://elsewhere.test/secret?token=hidden', 'task_materials' => array( 'attachment_ids' => array( 5, 6 ) ) ) ),
				array( 3, array( 'file' => 'https://site.example/uploads/missing.txt' ) ),
			) );
			$posts->expects( self::never() )->method( 'updateMeta' );
			$subjects = $this->createStub( SubjectRepository::class );
			$subjects->method( 'readAll' )->willReturn( array( (object) array( 'key' => 'inf' ) ) );
			$media = $this->createStub( MediaManager::class );
			$media->method( 'url' )->willReturnMap( array( array( 5, 'https://site.example/uploads/private.txt' ), array( 6, '' ) ) );
			$usage = $this->createStub( ContentUsageService::class );
			$usage->method( 'directMaterialParents' )->willReturn( array( array( 'id' => 88, 'type' => 'inf_works' ) ) );
			$result = ( new TaskFileAccessAuditService( $posts, $subjects, $media, new TaskBulkFileService(), $usage ) )->audit();
			self::assertSame( 3, $result['tasks_scanned'] );
			self::assertSame( 1, $result['public_refs'] );
			self::assertSame( 4, $result['restricted_refs'] );
			$files = array_column( $result['restricted_files'], null, 'path' );
			self::assertTrue( $files['shared.txt']['shared_with_public_trainer'] );
			self::assertFalse( $files['private.txt']['shared_with_public_trainer'] );
			self::assertSame( 'attachment:5', $files['private.txt']['references'][0]['field'] );
			self::assertSame( array( array( 'id' => 88, 'type' => 'inf_works' ) ), $files['private.txt']['direct_consumers_by_task'][2] );
			self::assertSame( array( 'external_or_unsupported', 'missing_attachment', 'missing_or_unsafe' ), array_column( $result['unresolved_refs'], 'reason' ) );
			self::assertStringNotContainsString( 'token=hidden', json_encode( $result ) );
			self::assertSame( 'shared', file_get_contents( $root . '/shared.txt' ) );
			self::assertSame( 'private', file_get_contents( $root . '/private.txt' ) );
		} finally {
			unset( $GLOBALS['_fs_test_upload_dir'] );
			unlink( $root . '/shared.txt' );
			unlink( $root . '/private.txt' );
			rmdir( $root );
		}
	}
}
