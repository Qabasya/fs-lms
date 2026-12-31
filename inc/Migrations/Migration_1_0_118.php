<?php

declare( strict_types=1 );

namespace Inc\Migrations;

use Inc\Contracts\MigrationInterface;
use Inc\Enums\Settings\TableName;

/** A lesson can opt out of the group broadcast without losing its URL. */
class Migration_1_0_118 implements MigrationInterface {
	public function up(): void {
		global $wpdb;
		$table = TableName::GroupLessons->prefixed();
		if ( ! $wpdb->get_var( $wpdb->prepare( 'SHOW COLUMNS FROM %i LIKE %s', $table, 'broadcast_disabled' ) )
			&& false === $wpdb->query( Migration_1_0_94::addColumnSql( $table, 'broadcast_disabled', 'tinyint(1) NOT NULL DEFAULT 0' ) ) ) {
			throw new \RuntimeException( 'Не удалось добавить режим занятия без трансляции.' );
		}
	}

	public function down(): void {}

	public function version(): string {
		return '1.0.118';
	}
}
