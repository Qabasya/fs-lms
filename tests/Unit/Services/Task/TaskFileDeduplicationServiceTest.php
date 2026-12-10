<?php

declare( strict_types=1 );

namespace Unit\Services\Task;

use Inc\Managers\Wp\PostManager;
use Inc\Managers\Wp\MediaManager;
use Inc\Services\Task\TaskFileNormalizationService;
use Inc\Repositories\WPDBRepositories\TaskFileIndexRepository;
use Inc\Services\Task\TaskBulkFileService;
use Inc\Services\Task\TaskFileDeduplicationScan;
use Inc\Services\Task\TaskFileDeduplicationService;
use PHPUnit\Framework\TestCase;

class TaskFileDeduplicationServiceTest extends TestCase {
	private string $root;
	private array $records = array();
	private TaskFileDeduplicationService $service;
	private TaskFileIndexRepository $index;

	protected function setUp(): void {
		$this->root = sys_get_temp_dir() . '/fs-dedup-' . bin2hex( random_bytes( 8 ) );
		mkdir( $this->root . '/fs-lms/task-files/inf/42/v2', 0755, true );
		mkdir( $this->root . '/fs-lms/task-files/inf/43', 0755, true );
		$GLOBALS['_fs_test_upload_dir'] = array( 'basedir' => $this->root, 'baseurl' => 'https://site.example/uploads' );
		$posts = $this->createStub( PostManager::class );
		$posts->method( 'get' )->willReturnCallback( static fn( int $id ): ?\WP_Post => in_array( $id, array( 42, 43 ), true )
			? new \WP_Post( array( 'ID' => $id, 'post_type' => 'inf_tasks', 'post_status' => 'publish' ) ) : null );
		$this->index = $this->createStub( TaskFileIndexRepository::class );
		$this->index->method( 'acquire' )->willReturn( true );
		$this->index->method( 'candidates' )->willReturnCallback( fn( string $hash, int $size, int $device ): array => array_keys( array_filter(
			$this->records, static fn( array $row ): bool => $row['hash'] === $hash && $row['stat']['size'] === $size && $row['stat']['dev'] === $device
		) ) );
		$this->index->method( 'remember' )->willReturnCallback( function ( string $path, string $hash, array $stat ): void {
			$this->records[$path] = array( 'hash' => $hash, 'stat' => $stat );
		} );
		$this->index->method( 'forget' )->willReturnCallback( function ( string $path ): void {
			unset( $this->records[$path] );
		} );
		$this->service = new TaskFileDeduplicationService( $this->index, $posts );
	}

	protected function tearDown(): void {
		unset( $GLOBALS['_fs_test_upload_dir'] );
		$iterator = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $this->root, \FilesystemIterator::SKIP_DOTS ), \RecursiveIteratorIterator::CHILD_FIRST );
		foreach ( $iterator as $entry ) {
			if ( $entry->isDir() && ! $entry->isLink() ) {
				rmdir( $entry->getPathname() );
			} else {
				unlink( $entry->getPathname() );
			}
		}
		rmdir( $this->root );
	}

	private function path( string $suffix ): string {
		return $this->root . '/fs-lms/task-files/inf/' . $suffix;
	}

	public function test_identical_zip_copies_share_inode_but_not_the_media_original(): void {
		if ( ! function_exists( 'posix_geteuid' ) ) {
			self::markTestSkipped( 'POSIX ownership checks unavailable.' );
		}
		$source = $this->root . '/original.zip';
		file_put_contents( $source, 'same bytes' );
		$a = $this->path( '42/1000.zip' );
		$b = $this->path( '43/1001.zip' );
		$bulk = new TaskBulkFileService( $this->service );
		$copy = static fn( string $to ): array => array( 'from' => $source, 'to' => $to, 'mode' => 'copy', 'safe_local' => true, 'attachment_id' => 0 );
		$bulk->execute( array( $copy( $a ), $copy( $b ) ) );
		clearstatcache();
		self::assertSame( fileinode( $a ), fileinode( $b ) );
		self::assertNotSame( fileinode( $source ), fileinode( $a ) );
		self::assertCount( 2, $this->records );
		$bulk->revert( array( $copy( $a ) ) );
		self::assertFileDoesNotExist( $a );
		self::assertSame( 'same bytes', file_get_contents( $b ) );
		self::assertCount( 1, $this->records );
		file_put_contents( $source, 'new bytes!' );
		$version = $this->path( '42/v2/1000.zip' );
		$bulk->execute( array( $copy( $version ) ) );
		self::assertNotSame( fileinode( $b ), fileinode( $version ) );
		self::assertSame( 'same bytes', file_get_contents( $b ) );
		self::assertSame( 'new bytes!', file_get_contents( $version ) );
	}

	public function test_stale_index_is_not_trusted_and_existing_destination_not_overwritten(): void {
		$source = $this->root . '/original.zip';
		file_put_contents( $source, 'same bytes' );
		$a = $this->path( '42/1000.zip' );
		$b = $this->path( '43/1001.zip' );
		self::assertTrue( $this->service->tryCopy( $source, $a ) );
		file_put_contents( $a, 'different!' );
		self::assertTrue( $this->service->tryCopy( $source, $b ) );
		self::assertSame( 'same bytes', file_get_contents( $b ) );
		self::assertNotSame( fileinode( $a ), fileinode( $b ) );
		self::assertFalse( $this->service->tryCopy( $source, $a ) );
		self::assertSame( 'different!', file_get_contents( $a ) );
	}

	public function test_unsupported_and_symlink_paths_are_not_linked(): void {
		$source = $this->root . '/original.zip';
		file_put_contents( $source, 'bytes' );
		self::assertNull( $this->service->tryCopy( $source, $this->path( '42/1000.png' ) ) );
		self::assertNull( $this->service->tryCopy( $source, $this->path( '999/1000.zip' ) ) );
		symlink( $source, $this->path( '42/1000.zip' ) );
		self::assertNull( $this->service->tryCopy( $source, $this->path( '42/1000.zip' ) ) );
	}

	public function test_unknown_external_hard_link_is_never_used_as_canonical(): void {
		$source = $this->root . '/original.zip';
		file_put_contents( $source, 'same bytes' );
		$a = $this->path( '42/1000.zip' );
		$b = $this->path( '43/1001.zip' );
		self::assertTrue( link( $source, $a ) );
		$this->service->remember( $a );
		self::assertTrue( $this->service->tryCopy( $source, $b ) );
		self::assertNotSame( fileinode( $source ), fileinode( $b ) );
		$scan = new TaskFileDeduplicationScan( $this->service );
		$stats = $scan->run( true, null, static function ( string $message ): void {} );
		self::assertSame( 0, $stats['merged'] );
		self::assertNotSame( fileinode( $source ), fileinode( $b ) );
	}

	public function test_unavailable_index_uses_normal_exclusive_copy(): void {
		$source = $this->root . '/original.zip';
		file_put_contents( $source, 'bytes' );
		$target = $this->path( '42/1000.zip' );
		$index = $this->createStub( TaskFileIndexRepository::class );
		$index->method( 'acquire' )->willReturn( false );
		$posts = $this->createStub( PostManager::class );
		$posts->method( 'get' )->willReturn( new \WP_Post( array( 'ID' => 42, 'post_type' => 'inf_tasks', 'post_status' => 'publish' ) ) );
		$bulk = new TaskBulkFileService( new TaskFileDeduplicationService( $index, $posts ) );
		$bulk->execute( array( array( 'from' => $source, 'to' => $target, 'mode' => 'copy', 'safe_local' => true, 'attachment_id' => 0 ) ) );
		self::assertSame( 'bytes', file_get_contents( $target ) );
		self::assertNotSame( fileinode( $source ), fileinode( $target ) );
	}


	public function test_scan_preview_and_idempotent_apply_with_existing_links(): void {
		$a = $this->path( '42/1000.zip' );
		$b = $this->path( '43/1001.zip' );
		$c = $this->path( '42/v2/1000.zip' );
		file_put_contents( $a, str_repeat( 'a', 4096 ) );
		file_put_contents( $b, str_repeat( 'a', 4096 ) );
		self::assertTrue( link( $a, $c ) );
		$scan = new TaskFileDeduplicationScan( $this->service );
		$report = static function ( string $message ): void {};
		$dry = $scan->run( false, null, $report );
		self::assertSame( 3, $dry['checked'] );
		self::assertSame( 1, $dry['unique'] );
		self::assertSame( 2, $dry['inodes'] );
		self::assertSame( 1, $dry['already_linked'] );
		self::assertSame( array(), $this->records );
		self::assertNotSame( fileinode( $a ), fileinode( $b ) );
		$apply = $scan->run( true, null, $report );
		clearstatcache();
		self::assertSame( 0, $apply['errors'] );
		self::assertGreaterThan( 0, $apply['merged'] );
		self::assertSame( fileinode( $a ), fileinode( $b ) );
		self::assertSame( fileinode( $a ), fileinode( $c ) );
		self::assertSame( 0, $scan->run( true, null, $report )['merged'] );
	}
	public function test_link_failure_falls_back_to_distinct_complete_file(): void {
		$posts = $this->createStub( PostManager::class );
		$posts->method( 'get' )->willReturn( new \WP_Post( array( 'post_type' => 'inf_tasks', 'post_status' => 'publish' ) ) );
		$service = new class( $this->index, $posts ) extends TaskFileDeduplicationService {
			protected function hardLink( string $source, string $target ): bool { return false; }
		};
		$source = $this->root . '/source.zip';
		file_put_contents( $source, str_repeat( 'a', 2 * 1024 * 1024 ) );
		$a = $this->path( '42/1000.zip' );
		$b = $this->path( '43/1001.zip' );
		self::assertTrue( $service->tryCopy( $source, $a ) );
		self::assertTrue( $service->tryCopy( $source, $b ) );
		self::assertNotSame( fileinode( $a ), fileinode( $b ) );
		self::assertSame( hash_file( 'sha256', $source ), hash_file( 'sha256', $b ) );
		self::assertSame( array(), glob( dirname( $a ) . '/.fsdedup-*' ) );
		self::assertNull( $service->mergeExisting( $a, $b, hash_file( 'sha256', $source ) ) );
		self::assertSame( hash_file( 'sha256', $source ), hash_file( 'sha256', $b ) );
	}

	public function test_empty_archive_and_missing_canonical_are_safe(): void {
		$source = $this->root . '/source.zip';
		file_put_contents( $source, '' );
		$a = $this->path( '42/1000.zip' );
		$b = $this->path( '43/1001.zip' );
		self::assertTrue( $this->service->tryCopy( $source, $a ) );
		unlink( $a );
		self::assertTrue( $this->service->tryCopy( $source, $b ) );
		self::assertSame( 0, filesize( $b ) );
		self::assertCount( 1, $this->records );
		self::assertNull( $this->service->mergeExisting( $a, $b, hash( 'sha256', '' ) ) );
	}

	public function test_batches_converge_and_read_only_scan_hashes_each_inode_once(): void {
		$a = $this->path( '42/1000.zip' );
		$b = $this->path( '43/1001.zip' );
		$c = $this->path( '42/v2/1000.zip' );
		$d = $this->path( '43/1002.zip' );
		file_put_contents( $a, 'same' );
		file_put_contents( $b, 'same' );
		file_put_contents( $c, 'same' );
		link( $a, $d );
		$posts = $this->createStub( PostManager::class );
		$posts->method( 'get' )->willReturn( new \WP_Post( array( 'post_type' => 'inf_tasks', 'post_status' => 'publish' ) ) );
		$service = new class( $this->index, $posts ) extends TaskFileDeduplicationService {
			public int $hashCalls = 0;
			public function fingerprint( string $path ): ?array {
				++$this->hashCalls;
				return parent::fingerprint( $path );
			}
		};
		$scan = new TaskFileDeduplicationScan( $service );
		$report = static function ( string $message ): void {};
		$dry = $scan->run( false, 'inf', $report );
		self::assertSame( 3, $service->hashCalls );
		self::assertSame( 2, $dry['remaining'] );
		self::assertSame( 16, $dry['logical_bytes'] );
		self::assertSame( 12, $dry['duplicate_bytes'] );
		self::assertSame( 1, $scan->run( true, 'inf', $report, 1 )['merged'] );
		self::assertSame( 1, $scan->run( true, 'inf', $report, 1 )['merged'] );
		self::assertSame( 0, $scan->run( true, 'inf', $report, 1 )['merged'] );
	}

	public function test_apply_cleans_only_abandoned_owned_temporary_names(): void {
		$a = $this->path( '42/1000.zip' );
		file_put_contents( $a, 'same' );
		$hash = hash( 'sha256', 'same' );
		$old = dirname( $a ) . '/.fsdedup-' . $hash . '-' . str_repeat( 'a', 24 );
		$fresh = dirname( $a ) . '/.fsdedup-' . $hash . '-' . str_repeat( 'b', 24 );
		$unrecognized = dirname( $a ) . '/.fsdedup-manual';
		link( $a, $old );
		touch( $a, time() - 7200 );
		file_put_contents( $fresh, 'in progress' );
		file_put_contents( $unrecognized, 'keep' );
		$scan = new TaskFileDeduplicationScan( $this->service );
		$report = static function ( string $message ): void {};
		self::assertSame( 0, $scan->run( false, null, $report )['cleaned_temporary'] );
		self::assertFileExists( $old );
		self::assertSame( 1, $scan->run( true, null, $report )['cleaned_temporary'] );
		self::assertFileDoesNotExist( $old );
		self::assertSame( 'same', file_get_contents( $a ) );
		self::assertFileExists( $fresh );
		self::assertFileExists( $unrecognized );
	}

	public function test_merge_refuses_when_path_locked_by_other_operation(): void {
		$index = $this->createMock( TaskFileIndexRepository::class );
		$index->expects( self::once() )->method( 'acquire' )->with( 'path:fs-lms/task-files/inf/42/1000.zip' )->willReturn( false );
		$index->expects( self::never() )->method( 'release' );
		$posts = $this->createStub( PostManager::class );
		$posts->method( 'get' )->willReturn( new \WP_Post( array( 'post_type' => 'inf_tasks', 'post_status' => 'publish' ) ) );
		$service = new TaskFileDeduplicationService( $index, $posts );
		$a = $this->path( '42/1000.zip' );
		$b = $this->path( '43/1001.zip' );
		file_put_contents( $a, 'same' );
		file_put_contents( $b, 'same' );
		try {
			$service->mergeExisting( $a, $b, hash( 'sha256', 'same' ) );
			self::fail( 'Must not merge locked path' );
		} catch ( \RuntimeException $error ) {
			self::assertStringContainsString( 'занят', $error->getMessage() );
		}
		self::assertNotSame( fileinode( $a ), fileinode( $b ) );
		self::assertSame( 'same', file_get_contents( $b ) );
	}

	public function test_parallel_uploads_share_one_owned_inode(): void {
		if ( ! function_exists( 'pcntl_fork' ) || ! function_exists( 'posix_geteuid' ) ) {
			self::markTestSkipped( 'Requires POSIX and pcntl.' );
		}
		$source = $this->root . '/source.zip';
		file_put_contents( $source, str_repeat( 'concurrency', 32768 ) );
		$a = $this->path( '42/1000.zip' );
		$b = $this->path( '43/1001.zip' );
		$root = $this->root;
		$children = array();
		foreach ( array( $a, $b ) as $target ) {
			$pid = pcntl_fork();
			self::assertNotSame( -1, $pid );
			if ( 0 === $pid ) {
				try {
					// Independent processes, shared durable index and actual OS locks.
					$index = new class( $root ) extends TaskFileIndexRepository {
						private array $locks = array();
						public function __construct( private string $root ) {}
						public function acquire( string $hash ): bool {
							$lock = fopen( $this->root . '/lock-' . hash( 'sha256', $hash ), 'c' );
							if ( ! $lock || ! flock( $lock, LOCK_EX ) ) { return false; }
							$this->locks[$hash] = $lock;
							return true;
						}
						public function release( string $hash ): void {
							flock( $this->locks[$hash], LOCK_UN );
							fclose( $this->locks[$hash] );
							unset( $this->locks[$hash] );
						}
						private function rows(): array {
							$file = $this->root . '/index.json';
							return is_file( $file ) ? json_decode( file_get_contents( $file ), true ) : array();
						}
						public function candidates( string $hash, int $size, int $device ): array {
							return array_keys( array_filter( $this->rows(), static fn( $r ) => $r['hash'] === $hash && $r['stat']['size'] === $size && $r['stat']['dev'] === $device ) );
						}
						public function remember( string $path, string $hash, array $stat ): void {
							$rows = $this->rows();
							$rows[$path] = compact( 'hash', 'stat' );
							file_put_contents( $this->root . '/index.json', json_encode( $rows ) );
						}
						public function forget( string $path ): void {
							$rows = $this->rows();
							unset( $rows[$path] );
							file_put_contents( $this->root . '/index.json', json_encode( $rows ) );
						}
					};
					$posts = $this->createStub( PostManager::class );
					$posts->method( 'get' )->willReturn( new \WP_Post( array( 'post_type' => 'inf_tasks', 'post_status' => 'publish' ) ) );
					$service = new TaskFileDeduplicationService( $index, $posts );
					exit( true === $service->tryCopy( $source, $target ) ? 0 : 1 );
				} catch ( \Throwable $error ) {
					exit( 2 );
				}
			}
			$children[] = $pid;
		}
		foreach ( $children as $pid ) {
			pcntl_waitpid( $pid, $status );
			self::assertTrue( pcntl_wifexited( $status ) );
			self::assertSame( 0, pcntl_wexitstatus( $status ) );
		}
		clearstatcache();
		self::assertSame( fileinode( $a ), fileinode( $b ) );
		self::assertNotSame( fileinode( $a ), fileinode( $source ) );
		self::assertSame( hash_file( 'sha256', $source ), hash_file( 'sha256', $b ) );
	}

	public function test_normalization_keeps_distinct_attachment_ids_and_rolls_back_failed_metadata_update(): void {
		if ( ! function_exists( 'posix_geteuid' ) ) {
			self::markTestSkipped( 'Requires POSIX.' );
		}
		$source = $this->root . '/source.zip';
		file_put_contents( $source, 'shared archive' );
		$url = 'https://site.example/uploads/source.zip';
		$before = array( 'task_materials' => array( 'attachment_ids' => array( 9 ) ) );
		$posts = $this->createMock( PostManager::class );
		$posts->method( 'get' )->willReturnCallback( static fn( int $id ): \WP_Post => new \WP_Post( array(
			'ID' => $id, 'post_type' => 'inf_tasks', 'post_status' => 'publish', 'post_name' => (string) ( 958 + $id ),
		) ) );
		$posts->method( 'getMeta' )->willReturn( $before );
		$posts->expects( self::exactly( 2 ) )->method( 'updateMetaChecked' )->willReturnCallback( function ( int $id, string $key, array $after, array $old ) use ( $before ): bool {
			self::assertSame( $before, $old );
			self::assertSame( array( $id + 100 ), $after['task_materials']['attachment_ids'] );
			return 42 === $id;
		} );
		$media = $this->createMock( MediaManager::class );
		$media->method( 'describe' )->willReturn( array( 'url' => $url, 'name' => 'Archive', 'mime' => 'application/zip' ) );
		$media->expects( self::exactly( 2 ) )->method( 'createAttachmentForFile' )->willReturnCallback( function ( string $path, int $id ): int {
			self::assertFileExists( $path );
			if ( 43 === $id ) {
				self::assertSame( fileinode( $this->path( '42/1000.zip' ) ), fileinode( $path ) );
			}
			return $id + 100;
		} );
		$media->expects( self::once() )->method( 'delete' )->with( 143 );
		$normalizer = new TaskFileNormalizationService( $posts, new TaskBulkFileService( $this->service ), $media );
		self::assertSame( 1, $normalizer->apply( 42 )['updated'] );
		try {
			$normalizer->apply( 43 );
			self::fail( 'Expected CAS failure.' );
		} catch ( \RuntimeException $error ) {
			self::assertStringContainsString( 'изменилось', $error->getMessage() );
		}
		self::assertFileDoesNotExist( $this->path( '43/1001.zip' ) );
		self::assertSame( 'shared archive', file_get_contents( $this->path( '42/1000.zip' ) ) );
		self::assertSame( 'shared archive', file_get_contents( $source ) );
		self::assertCount( 1, $this->records );
	}

	public function test_password_protected_and_draft_tasks_are_not_eligible(): void {
		$posts = $this->createStub( PostManager::class );
		$posts->method( 'get' )->willReturnCallback( static fn( int $id ): \WP_Post => new \WP_Post( array(
			'ID' => $id, 'post_type' => 'inf_tasks', 'post_status' => 42 === $id ? 'draft' : 'publish', 'post_password' => 43 === $id ? 'secret' : '',
		) ) );
		$service = new TaskFileDeduplicationService( $this->index, $posts );
		self::assertNull( $service->relativePath( $this->path( '42/1000.zip' ) ) );
		self::assertNull( $service->relativePath( $this->path( '43/1001.zip' ) ) );
	}

}
