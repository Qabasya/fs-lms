<?php

declare( strict_types=1 );

namespace Inc\Migrations;

use Inc\Contracts\MigrationInterface;
use Inc\Enums\Settings\TableName;

class Migration_1_0_107 implements MigrationInterface {

	public function up(): void {
		global $wpdb;
		$table = TableName::Applications->prefixed();
		if ( ! $wpdb->get_var( $wpdb->prepare( 'SHOW COLUMNS FROM %i LIKE %s', $table, 'promo_guest_id' ) )
			&& false === $wpdb->query( $wpdb->prepare( 'ALTER TABLE %i ADD COLUMN promo_guest_id int unsigned DEFAULT NULL, ADD UNIQUE KEY promo_guest_id (promo_guest_id)', $table ) ) ) {
			throw new \RuntimeException( 'Не удалось добавить промодоступ гостей экзамена.' );
		}
	}

	public function down(): void {}

	public function version(): string {
		return '1.0.107';
	}
}
