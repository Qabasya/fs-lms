<?php

declare( strict_types=1 );

namespace Inc\Migrations;

use Inc\Contracts\MigrationInterface;
use Inc\Enums\Settings\TableName;

/** Optional contact and outcome of the latest school invitation. */
class Migration_1_0_116 implements MigrationInterface {
	public function up(): void {
		global $wpdb;
		$table = TableName::ExamSources->prefixed();
		foreach ( array( 'teacher_email' => 'varchar(254) DEFAULT NULL', 'invitation_mail' => 'text DEFAULT NULL' ) as $column => $definition ) {
			if ( ! $wpdb->get_var( $wpdb->prepare( 'SHOW COLUMNS FROM %i LIKE %s', $table, $column ) )
				&& false === $wpdb->query( Migration_1_0_94::addColumnSql( $table, $column, $definition ) ) ) {
				throw new \RuntimeException( 'Не удалось добавить данные рассылки приглашений.' );
			}
		}
	}

	public function down(): void {}

	public function version(): string {
		return '1.0.116';
	}
}
