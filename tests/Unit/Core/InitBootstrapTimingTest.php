<?php

declare(strict_types=1);

use Inc\Core\Container;
use Inc\Init;
use PHPUnit\Framework\TestCase;

final class InitBootstrapTimingTest extends TestCase {
	public function testWebAndCronDoNotResolveCliCommandsButWpCliKeepsOriginalOrder(): void {
		$method = new ReflectionMethod(Init::class, 'servicesForContext');
		$all = Init::getServices();
		self::assertSame($all, $method->invoke(null, true));
		$web = $method->invoke(null, false);
		self::assertSame(array_values(array_diff($all, $web)), [
			Inc\Cli\WorkPointsRecalculateCommand::class,
			Inc\Cli\LoginSecurityCommand::class,
			Inc\Cli\LogArchiveCommand::class,
			Inc\Cli\SubjectBundleCommand::class,
			Inc\Cli\AttemptRegradeCommand::class,
			Inc\Cli\TaskFileSchemeCommand::class,
			Inc\Cli\TaskFileDeduplicateCommand::class,
			Inc\Cli\TaskFileRenameCommand::class,
			Inc\Cli\TaskConditionCleanupCommand::class,
			Inc\Cli\ExamCommand::class,
			Inc\Cli\ExamStandCommand::class,
		]);
		self::assertSame($web, array_values(array_filter($all, static fn(string $class): bool => !str_starts_with($class, 'Inc\\Cli\\'))));
	}

	public function testDataMigrationRunsOnceWithAndWithoutTiming(): void {
		$migration = new class() {
			public int $runs = 0;
			public function run(): void { ++$this->runs; }
		};
		$container = new class($migration) extends Container {
			public function __construct(private object $migration) {}
			public function get(string $class): object { return $this->migration; }
		};
		$method = new ReflectionMethod(Init::class, 'runDataMigration');
		$previous = $GLOBALS['_fs_test_actions'] ?? [];
		$GLOBALS['_fs_test_actions'] = [];
		try {
			$method->invoke(null, $container, 'TestMigration', false);
			self::assertSame(1, $migration->runs);
			self::assertSame([], $GLOBALS['_fs_test_actions']);
			$method->invoke(null, $container, 'TestMigration', true);
			self::assertSame(2, $migration->runs);
			self::assertCount(1, $GLOBALS['_fs_test_actions']);
			$event = $GLOBALS['_fs_test_actions'][0];
			self::assertSame('fs_lms_bootstrap_timing', $event['hook']);
			self::assertSame(['migration', 'TestMigration'], array_slice($event['args'], 0, 2));
			self::assertGreaterThanOrEqual(0, $event['args'][2]);
			self::assertGreaterThanOrEqual(0, $event['args'][3]);
		} finally {
			$GLOBALS['_fs_test_actions'] = $previous;
		}
	}
}
