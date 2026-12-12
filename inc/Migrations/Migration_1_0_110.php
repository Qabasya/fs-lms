<?php

declare( strict_types=1 );

namespace Inc\Migrations;

use Inc\Enums\Person\ConsentType;
use Inc\Contracts\MigrationInterface;
use Inc\Enums\Settings\TableName;
use Inc\Repositories\OptionsRepositories\ConsentDefinitionsRepository;

class Migration_1_0_110 implements MigrationInterface {
	public function up(): void {
		global $wpdb;
		$table = TableName::Applications->prefixed();
		if ( ! $wpdb->get_var( $wpdb->prepare( 'SHOW COLUMNS FROM %i LIKE %s', $table, 'join_form_type' ) )
			&& false === $wpdb->query( $wpdb->prepare( "ALTER TABLE %i ADD COLUMN join_form_type varchar(16) NOT NULL DEFAULT 'contract'", $table ) ) ) {
			throw new \RuntimeException( 'Не удалось добавить тип JOIN-формы.' );
		}

		$definitions = new ConsentDefinitionsRepository();
		$page = get_page_by_path( 'public-offer' );
		if ( null === $definitions->findByKey( ConsentType::PublicOffer->value ) && $page instanceof \WP_Post ) {
			$definitions->save( ConsentType::PublicOffer->value, 'Публичная оферта', $page->ID );
		}
	}

	public function down(): void {}

	public function version(): string {
		return '1.0.110';
	}
}
