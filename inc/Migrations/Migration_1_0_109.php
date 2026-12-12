<?php

declare( strict_types=1 );

namespace Inc\Migrations;

use Inc\Contracts\MigrationInterface;
use Inc\Enums\Settings\TableName;

/** Existing sessions retain their single variant; NULL on a registration means the main variant. */
class Migration_1_0_109 implements MigrationInterface {
	public function up(): void {
		global $wpdb;
		$sessions = TableName::ExamSessions->prefixed();
		$registrations = TableName::ExamRegistrations->prefixed();
		if ( ! $wpdb->get_var( $wpdb->prepare( 'SHOW COLUMNS FROM %i LIKE %s', $sessions, 'additional_assessment_ids' ) )
			&& false === $wpdb->query( $wpdb->prepare( 'ALTER TABLE %i ADD COLUMN additional_assessment_ids longtext DEFAULT NULL', $sessions ) ) ) {
			throw new \RuntimeException( 'Не удалось добавить список вариантов сеанса.' );
		}
		if ( ! $wpdb->get_var( $wpdb->prepare( 'SHOW COLUMNS FROM %i LIKE %s', $registrations, 'assigned_assessment_id' ) )
			&& false === $wpdb->query( $wpdb->prepare( 'ALTER TABLE %i ADD COLUMN assigned_assessment_id bigint unsigned DEFAULT NULL', $registrations ) ) ) {
			throw new \RuntimeException( 'Не удалось добавить индивидуальный вариант участника.' );
		}
	}

	public function down(): void {}

	public function version(): string {
		return '1.0.109';
	}
}
