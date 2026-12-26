<?php
/**
 * Расширение номера попытки практики.
 *
 * @package Inc\Migrations
 */

declare( strict_types=1 );

namespace Inc\Migrations;

use Inc\Contracts\MigrationInterface;
use Inc\Enums\Settings\TableName;

/** Практика не ограничивает число проверок; исходный tinyint переполняется после 255 попыток. */
class Migration_1_0_115 implements MigrationInterface {

	/**
	 * Расширить колонку один раз, не изменяя существующие номера.
	 *
	 * @throws \RuntimeException Если схема недоступна или её изменение не удалось.
	 */
	public function up(): void {
		global $wpdb;
		$table = TableName::TaskAttempts->prefixed();
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange
		$column = $wpdb->get_row( $wpdb->prepare( 'SHOW COLUMNS FROM %i LIKE %s', $table, 'attempt_number' ), ARRAY_A );
		if ( ! is_array( $column ) ) {
			throw new \RuntimeException( 'Не удалось прочитать схему номера попытки.' );
		}
		if ( preg_match( '/^(?:bigint|int)(?:\(\d+\))? unsigned$/i', (string) $column['Type'] ) ) {
			return;
		}
		if ( false === $wpdb->query( $wpdb->prepare( 'ALTER TABLE %i MODIFY COLUMN attempt_number int unsigned NOT NULL DEFAULT 1', $table ) ) ) {
			throw new \RuntimeException( 'Не удалось расширить номер попытки.' );
		}
		// phpcs:enable
	}

	/** Сужение схемы недопустимо из-за риска потери истории. */
	public function down(): void {
		// Не сужать колонку: в ней уже могут быть номера больше 255.
	}

	/** Версия миграции. */
	public function version(): string {
		return '1.0.115';
	}
}
