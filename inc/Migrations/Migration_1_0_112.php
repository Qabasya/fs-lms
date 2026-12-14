<?php

declare( strict_types=1 );

namespace Inc\Migrations;

use Inc\Contracts\MigrationInterface;
use Inc\Enums\Settings\TableName;

class Migration_1_0_112 implements MigrationInterface {
	public function up(): void {
		global $wpdb;
		$table = TableName::AssessmentAnswers->prefixed();
		if ( ! $wpdb->get_var( $wpdb->prepare( 'SHOW COLUMNS FROM %i LIKE %s', $table, 'not_started' ) )
			&& false === $wpdb->query( $wpdb->prepare( 'ALTER TABLE %i ADD COLUMN not_started tinyint(1) NOT NULL DEFAULT 0', $table ) ) ) {
			throw new \RuntimeException( 'Не удалось добавить признак пропуска задания.' );
		}
	}
	public function down(): void {}
	public function version(): string {
		return '1.0.112';
	}
}
