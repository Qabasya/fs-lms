<?php
/**
 * Create the public task file index.
 *
 * @package FS_LMS
 */

declare( strict_types=1 );

namespace Inc\Migrations;

// Schema DDL is intentionally executed directly during migration.
// phpcs:disable WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL

use Inc\Contracts\MigrationInterface;
use Inc\Enums\Settings\TableName;

/** Rebuildable local index; never scans uploads during upgrade. */
class Migration_1_0_108 implements MigrationInterface {
	/** Create the rebuildable index without scanning files.
	 *
	 * @throws \RuntimeException If the schema cannot be created.
	 */
	public function up(): void {
		global $wpdb;
		$table     = TableName::TaskFileIndex->prefixed();
		$collation = $wpdb->get_charset_collate();
		$sql       = "CREATE TABLE IF NOT EXISTS %i (
			path_hash char(64) CHARACTER SET ascii NOT NULL,
			relative_path text NOT NULL,
			sha256 char(64) CHARACTER SET ascii NOT NULL,
			file_size bigint unsigned NOT NULL,
			device bigint unsigned NOT NULL,
			inode bigint unsigned NOT NULL,
			mtime bigint NOT NULL,
			ctime bigint NOT NULL,
			PRIMARY KEY (path_hash),
			KEY content_lookup (sha256, file_size, device)
		) ENGINE=InnoDB {$collation}";
		if ( false === $wpdb->query( $wpdb->prepare( $sql, $table ) ) ) {
			throw new \RuntimeException( 'Не удалось создать индекс файлов заданий.' );
		}
	}

	/** Retain the advisory index on rollback. */
	public function down(): void {}

	/** Schema version for the migration runner. */
	public function version(): string {
		return '1.0.108';
	}
}
