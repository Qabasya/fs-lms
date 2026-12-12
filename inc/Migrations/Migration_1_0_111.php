<?php

declare( strict_types=1 );

namespace Inc\Migrations;

use Inc\Contracts\MigrationInterface;
use Inc\Enums\Settings\TableName;

class Migration_1_0_111 implements MigrationInterface {
	public function up(): void {
		global $wpdb;
		$table = TableName::Applications->prefixed();
		if ( ! $wpdb->get_var( $wpdb->prepare( 'SHOW COLUMNS FROM %i LIKE %s', $table, 'join_issued' ) )
			&& false === $wpdb->query( $wpdb->prepare( 'ALTER TABLE %i ADD COLUMN join_issued tinyint(1) NOT NULL DEFAULT 0', $table ) ) ) {
			throw new \RuntimeException( 'Не удалось добавить признак выдачи JOIN-ссылки.' );
		}
		// Старые ссылки: оферта выбиралась явно, а выдача договора обычно сокращала срок ссылки.
		if ( false === $wpdb->query( $wpdb->prepare( "UPDATE %i SET join_issued = 1 WHERE join_form_type = 'offer' OR join_code_expires_at < expires_at", $table ) ) ) {
			throw new \RuntimeException( 'Не удалось перенести признаки выдачи JOIN-ссылок.' );
		}
	}

	public function down(): void {}

	public function version(): string {
		return '1.0.111';
	}
}
