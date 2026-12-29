<?php

declare( strict_types=1 );

namespace Inc\Migrations;

use Inc\Contracts\MigrationInterface;
use Inc\Enums\Settings\TableName;

/** Index the per-lesson existence query used by program reconciliation and deletion guards. */
class Migration_1_0_117 implements MigrationInterface {
	public function up(): void {
		global $wpdb;
		$table = TableName::AssessmentAttempts->prefixed();
		if ( ! $wpdb->get_var( $wpdb->prepare( 'SHOW INDEX FROM %i WHERE Key_name = %s', $table, 'group_lesson_attempt' ) )
			&& false === $wpdb->query( $wpdb->prepare( 'ALTER TABLE %i ADD KEY group_lesson_attempt (group_lesson_id, exam_participation_id)', $table ) ) ) {
			throw new \RuntimeException( 'Не удалось создать индекс попыток контрольной по занятию.' );
		}
	}

	/** The non-unique read index is safe to retain on rollback. */
	public function down(): void {}

	public function version(): string {
		return '1.0.117';
	}
}
