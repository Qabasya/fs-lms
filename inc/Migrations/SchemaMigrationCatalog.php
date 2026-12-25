<?php

declare(strict_types=1);

namespace Inc\Migrations;

use Inc\Contracts\MigrationInterface;
use Inc\Enums\Settings\OptionName;

/** Single versioned schema registry shared by activation and ordinary upgrade requests. */
final class SchemaMigrationCatalog {
	/** @var array<string, class-string<MigrationInterface>> */
	private const MIGRATIONS = array(
		'1.0.0' => Migration_1_0_0::class,
		'1.0.8' => Migration_1_0_8::class,
		'1.0.32' => Migration_1_0_32::class,
		'1.0.33' => Migration_1_0_33::class,
		'1.0.37' => Migration_1_0_37::class,
		'1.0.54' => Migration_1_0_54::class,
		'1.0.62' => Migration_1_0_62::class,
		'1.0.70' => Migration_1_0_70::class,
		'1.0.81' => Migration_1_0_81::class,
		'1.0.82' => Migration_1_0_82::class,
		'1.0.83' => Migration_1_0_83::class,
		'1.0.84' => Migration_1_0_84::class,
		'1.0.85' => Migration_1_0_85::class,
		'1.0.86' => Migration_1_0_86::class,
		'1.0.87' => Migration_1_0_87::class,
		'1.0.88' => Migration_1_0_88::class,
		'1.0.89' => Migration_1_0_89::class,
		'1.0.90' => Migration_1_0_90::class,
		'1.0.91' => Migration_1_0_91::class,
		'1.0.92' => Migration_1_0_92::class,
		'1.0.93' => Migration_1_0_93::class,
		'1.0.94' => Migration_1_0_94::class,
		'1.0.95' => Migration_1_0_95::class,
		'1.0.96' => Migration_1_0_96::class,
		'1.0.97' => Migration_1_0_97::class,
		'1.0.98' => Migration_1_0_98::class,
		'1.0.99' => Migration_1_0_99::class,
		'1.0.100' => Migration_1_0_100::class,
		'1.0.101' => Migration_1_0_101::class,
		'1.0.102' => Migration_1_0_102::class,
		'1.0.103' => Migration_1_0_103::class,
		'1.0.104' => Migration_1_0_104::class,
		'1.0.105' => Migration_1_0_105::class,
		'1.0.106' => Migration_1_0_106::class,
		'1.0.107' => Migration_1_0_107::class,
		'1.0.108' => Migration_1_0_108::class,
		'1.0.109' => Migration_1_0_109::class,
		'1.0.110' => Migration_1_0_110::class,
		'1.0.111' => Migration_1_0_111::class,
		'1.0.112' => Migration_1_0_112::class,
		'1.0.113' => Migration_1_0_113::class,
		'1.0.114' => Migration_1_0_114::class,
	);

	/** @return array<string, class-string<MigrationInterface>> */
	public static function pending( string $currentVersion ): array {
		return array_filter( self::MIGRATIONS, static fn( string $version ): bool => version_compare( $version, $currentVersion, '>' ), ARRAY_FILTER_USE_KEY );
	}

	public static function run(): void {
		$pending = self::pending( get_option( OptionName::SchemaVersion->value, '0.0.0' ) );
		if ( array() === $pending ) {
			return;
		}

		$runner = new MigrationRunner();
		foreach ( $pending as $version => $class ) {
			$migration = new $class();
			if ( $version !== $migration->version() ) {
				throw new \LogicException( 'Schema migration catalog version mismatch.' );
			}
			$runner->register( $migration );
		}
		// Preserve MigrationRunner's version checks, ordering and version update semantics.
		$runner->run();
	}
}
