<?php

declare( strict_types=1 );

namespace Inc\Migrations;

use Inc\Contracts\MigrationInterface;
use Inc\Enums\Settings\TableName;

class Migration_1_0_114 implements MigrationInterface {
	public function up(): void {
		global $wpdb;
		$table = TableName::AttentionLog->prefixed();
		$collation = $wpdb->get_charset_collate();
		if ( false === $wpdb->query( "CREATE TABLE IF NOT EXISTS `{$table}` (
			id bigint unsigned NOT NULL AUTO_INCREMENT,
			created_at datetime NOT NULL,
			active_key char(64) DEFAULT NULL,
			actor_role varchar(20) NOT NULL,
			actor_id bigint unsigned NOT NULL DEFAULT 0,
			actor_name varchar(255) NOT NULL,
			event_type varchar(40) NOT NULL,
			description text NOT NULL,
			PRIMARY KEY (id), UNIQUE KEY active_key (active_key),
			KEY created_at (created_at), KEY event_type (event_type), KEY actor (actor_role, actor_id)
		) ENGINE=InnoDB {$collation}" ) ) {
			throw new \RuntimeException( 'Не удалось создать журнал внимания.' );
		}
	}

	public function down(): void {}

	public function version(): string {
		return '1.0.114';
	}
}
