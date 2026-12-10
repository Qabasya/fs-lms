<?php
/**
 * Real WP/MariaDB smoke test. Uses only a random temporary DB table and
 * temporary local files; never changes existing posts or managed uploads.
 *
 * Local Docker:
 * docker compose run --rm -e FS_LMS_DEDUP_STAND=1 wpcli wp --skip-plugins --skip-themes eval 'require WP_PLUGIN_DIR . "/fs-lms/tests/stand/task-file-dedup-smoke.php";'
 */

declare( strict_types=1 );

use Inc\Enums\Settings\TableName;
use Inc\Managers\Wp\PostManager;
use Inc\Migrations\Migration_1_0_108;
use Inc\Repositories\WPDBRepositories\TaskFileIndexRepository;
use Inc\Services\Task\TaskBulkFileService;
use Inc\Services\Task\TaskFileDeduplicationScan;
use Inc\Services\Task\TaskFileDeduplicationService;

if ( '1' !== getenv( 'FS_LMS_DEDUP_STAND' ) ) {
	WP_CLI::error( 'Run the isolated smoke test only on the local stand.' );
}

// Load only FS LMS classes, not plugin bootstrap, WooCommerce or the theme.
require_once WP_PLUGIN_DIR . '/fs-lms/vendor/autoload.php';

global $wpdb;
$originalPrefix = $wpdb->prefix;
$prefix = 'fsdedup_test_' . bin2hex( random_bytes( 6 ) ) . '_';
$root = sys_get_temp_dir() . '/' . $prefix;
$redirectUploads = static function ( array $uploads ) use ( $root ): array {
	$uploads['basedir'] = $root;
	$uploads['path'] = $root;
	return $uploads;
};
$check = static function ( bool $condition, string $message ): void {
	if ( ! $condition ) {
		throw new RuntimeException( $message );
	}
	WP_CLI::line( 'OK: ' . $message );
};
$failure = null;
try {
	mkdir( $root . '/fs-lms/task-files/stand/42/v2', 0755, true );
	mkdir( $root . '/fs-lms/task-files/stand/43', 0755, true );
	add_filter( 'upload_dir', $redirectUploads );
	$wpdb->prefix = $prefix;
	$migration = new Migration_1_0_108();
	$migration->up();
	$migration->up();
	$index = new TaskFileIndexRepository( $wpdb );
	$posts = new class extends PostManager {
		public function get( int $post_id ): ?WP_Post {
			if ( ! in_array( $post_id, array( 42, 43 ), true ) ) {
				return null;
			}
			return new WP_Post( (object) array( 'ID' => $post_id, 'post_status' => 'publish', 'post_type' => 'stand_tasks', 'post_password' => '' ) );
		}
	};
	$service = new TaskFileDeduplicationService( $index, $posts );
	$bulk = new TaskBulkFileService( $service );
	$scan = new TaskFileDeduplicationScan( $service );
	$source = $root . '/original.zip';
	file_put_contents( $source, str_repeat( 'stand-file', 4096 ) );
	$a = $root . '/fs-lms/task-files/stand/42/1000.zip';
	$b = $root . '/fs-lms/task-files/stand/43/1001.zip';
	$c = $root . '/fs-lms/task-files/stand/42/v2/1000.zip';
	$op = static fn( string $target ): array => array( 'from' => $source, 'to' => $target, 'mode' => 'copy', 'safe_local' => true, 'attachment_id' => 0 );
	$bulk->execute( array( $op( $a ), $op( $b ) ) );
	clearstatcache();
	$check( fileinode( $a ) === fileinode( $b ) && fileinode( $a ) !== fileinode( $source ), 'new copies share only managed inode' );
	$check( 2 === count( $index->candidates( hash_file( 'sha256', $source ), filesize( $source ), stat( $a )['dev'] ) ), 'actual MariaDB index finds both paths' );
	copy( $source, $c );
	$report = static function ( string $line ): void { WP_CLI::line( $line ); };
	$check( 1 === $scan->run( false, 'stand', $report )['remaining'], 'dry-run finds one physical copy' );
	$check( 1 === $scan->run( true, 'stand', $report )['merged'], 'apply merges exactly one copy' );
	$check( 0 === $scan->run( true, 'stand', $report )['merged'], 'apply is repeatable' );
	$bulk->revert( array( $op( $a ) ) );
	$check( ! file_exists( $a ) && hash_file( 'sha256', $source ) === hash_file( 'sha256', $b ), 'deletion preserves other aliases' );
	$check( $index->acquire( 'smoke' ), 'MariaDB advisory lock acquired' );
	$index->release( 'smoke' );
	$check( $index->acquire( 'smoke' ), 'MariaDB advisory lock released' );
	$index->release( 'smoke' );
} catch ( Throwable $error ) {
	$failure = $error->getMessage();
} finally {
	// The random prefix isolates this table from all installed plugin tables.
	$wpdb->prefix = $prefix;
	$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', TableName::TaskFileIndex->prefixed() ) );
	$wpdb->prefix = $originalPrefix;
	remove_filter( 'upload_dir', $redirectUploads );
	if ( is_dir( $root ) ) {
		$iterator = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $root, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::CHILD_FIRST );
		foreach ( $iterator as $entry ) {
			$entry->isDir() && ! $entry->isLink() ? rmdir( $entry->getPathname() ) : unlink( $entry->getPathname() );
		}
		rmdir( $root );
	}
}
if ( null !== $failure ) {
	WP_CLI::error( $failure );
}
WP_CLI::success( 'Deduplication smoke test passed.' );
