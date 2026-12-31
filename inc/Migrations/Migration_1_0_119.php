<?php

declare( strict_types=1 );

namespace Inc\Migrations;

use Inc\Contracts\MigrationInterface;
use Inc\Enums\Settings\TableName;

/** Existing individual groups keep their floating schedule. */
class Migration_1_0_119 implements MigrationInterface {
	public function up(): void {
		global $wpdb;
		$table = TableName::Groups->prefixed();
		if ( ! $wpdb->get_var( $wpdb->prepare( 'SHOW COLUMNS FROM %i LIKE %s', $table, 'individual_schedule_fixed' ) )
			&& false === $wpdb->query( Migration_1_0_94::addColumnSql( $table, 'individual_schedule_fixed', 'tinyint(1) NOT NULL DEFAULT 0' ) ) ) {
			throw new \RuntimeException( 'Не удалось добавить график индивидуальной группы.' );
		}
	}

	public function down(): void {}

	public function version(): string {
		return '1.0.119';
	}
}
