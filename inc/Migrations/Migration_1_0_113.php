<?php

declare( strict_types=1 );

namespace Inc\Migrations;

use Inc\Contracts\MigrationInterface;
use Inc\Enums\Settings\TableName;

class Migration_1_0_113 implements MigrationInterface {

	public function up(): void {
		global $wpdb;
		$table = TableName::ExamScans->prefixed();
		$attempts = TableName::AssessmentAttempts->prefixed();
		$collation = $wpdb->get_charset_collate();

		// Бинарные данные не имеют публичного HTTP-адреса. Удаление попытки каскадно удаляет скан.
		if ( false === $wpdb->query( "CREATE TABLE IF NOT EXISTS `{$table}` (
			attempt_id int unsigned NOT NULL,
			file_id char(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
			name_enc varbinary(1024) NOT NULL,
			size_bytes int unsigned NOT NULL,
			content MEDIUMBLOB NOT NULL,
			PRIMARY KEY (attempt_id),
			UNIQUE KEY file_id (file_id),
			FOREIGN KEY (attempt_id) REFERENCES `{$attempts}` (id) ON DELETE CASCADE
		) ENGINE=InnoDB {$collation}" ) ) {
			throw new \RuntimeException( 'Не удалось создать закрытое хранилище сканов экзаменов.' );
		}
	}

	public function down(): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', TableName::ExamScans->prefixed() ) );
	}

	public function version(): string {
		return '1.0.113';
	}
}
