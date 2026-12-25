<?php

declare(strict_types=1);

use Inc\Migrations\SchemaMigrationCatalog;
use Inc\Enums\Settings\OptionName;
use PHPUnit\Framework\TestCase;

final class SchemaMigrationCatalogTest extends TestCase {
	public function testCatalogContainsEverySchemaMigrationAndMatchesVersion(): void {
		$all = SchemaMigrationCatalog::pending('0.0.0');
		$files = glob(__DIR__ . '/../../../inc/Migrations/Migration_1_0_*.php');
		$expected = array_map(static fn($file) => 'Inc\\Migrations\\' . basename($file, '.php'), $files);
		self::assertEqualsCanonicalizing($expected, array_values($all));
		foreach ($all as $version => $class) {
			self::assertSame($version, (new $class())->version());
		}
	}

	public function testOnlyPendingVersionsAreSelected(): void {
		self::assertSame([], SchemaMigrationCatalog::pending('1.0.114'));
		self::assertSame([], SchemaMigrationCatalog::pending('1.0.115'));
		self::assertSame(['1.0.113', '1.0.114'], array_keys(SchemaMigrationCatalog::pending('1.0.112')));
	}

	public function testPreviousVersionAppliesOnceAndCurrentVersionDoesNoDdl(): void {
		$originalOptions = $GLOBALS['_test_options'] ?? [];
		$originalDb = $GLOBALS['wpdb'] ?? null;
		$fake = new class extends wpdb {
			public array $ddl = [];
			public function query(string $sql): bool|int { $this->ddl[] = $sql; return 1; }
		};
		try {
			$GLOBALS['wpdb'] = $fake;
			$GLOBALS['_test_options'][OptionName::SchemaVersion->value] = '1.0.113';
			SchemaMigrationCatalog::run();
			self::assertSame('1.0.114', get_option(OptionName::SchemaVersion->value));
			self::assertCount(1, $fake->ddl);
			self::assertStringContainsString('CREATE TABLE IF NOT EXISTS', $fake->ddl[0]);
			SchemaMigrationCatalog::run();
			self::assertCount(1, $fake->ddl);
		} finally {
			$GLOBALS['_test_options'] = $originalOptions;
			$GLOBALS['wpdb'] = $originalDb;
		}
	}

}
