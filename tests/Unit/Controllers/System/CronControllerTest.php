<?php

declare( strict_types=1 );

namespace Tests\Unit\Controllers\System;

use Inc\Controllers\System\CronController;
use Inc\Core\Container;
use Inc\Contracts\ClockInterface;
use Inc\Services\Course\AttendanceService;
use Inc\Services\Profile\RankingSnapshotService;
use Inc\Enums\Wp\CronHook;
use Inc\Managers\Wp\CronManager;
use Inc\Repositories\WPDBRepositories\AssessmentAttemptRepository;
use Inc\Services\Exam\ExamTickLock;
use Inc\Services\Exam\ExamTickService;
use Inc\Services\Profile\AdminAlertCronService;
use Inc\Services\Profile\NotificationCronService;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class CronControllerTest extends TestCase {

	private CronManager $cronManager;
	private ExamTickLock&MockObject $tickLock;
	private ExamTickService&MockObject $ticks;
	private CronController $controller;
	private Container $container;
	private array $services;

	protected function setUp(): void {
		parent::setUp();
		$GLOBALS['_fs_test_scheduled'] = array();

		$this->cronManager = new CronManager();
		$this->tickLock    = $this->createMock( ExamTickLock::class );
		$this->ticks       = $this->createMock( ExamTickService::class );

		$this->services = array(
			AssessmentAttemptRepository::class => $this->createMock( AssessmentAttemptRepository::class ),
			NotificationCronService::class => $this->createMock( NotificationCronService::class ),
			AdminAlertCronService::class => $this->createMock( AdminAlertCronService::class ),
			ExamTickLock::class => $this->tickLock,
			ExamTickService::class => $this->ticks,
			AttendanceService::class => $this->createMock( AttendanceService::class ),
			ClockInterface::class => $this->createMock( ClockInterface::class ),
			RankingSnapshotService::class => $this->createMock( RankingSnapshotService::class ),
		);
		$this->container = new class( $this->services ) extends Container {
			public array $requested = array();
			public function __construct( private array $services ) {}
			public function get( string $class ): object {
				$this->requested[] = $class;
				return $this->services[ $class ];
			}
		};
		$this->controller = new CronController( $this->cronManager, $this->container );
	}

	public function test_register_adds_every_minute_interval_and_exam_hooks(): void {
		$this->controller->register();

		$schedules = $this->cronManager->filterCronSchedules( array() );

		self::assertSame( 60, $schedules['every_minute']['interval'] );
		self::assertSame( 'every_minute', $GLOBALS['_fs_test_scheduled'][ CronHook::ExamAutoExpireTick->value ]['recurrence'] );
		self::assertSame( 'every_minute', $GLOBALS['_fs_test_scheduled'][ CronHook::ExamHoldReleaseTick->value ]['recurrence'] );
	}

	public function test_hold_release_tick_runs_under_its_own_lock_and_delegates(): void {
		$this->tickLock->expects( self::once() )->method( 'run' )->willReturnCallback(
			function ( string $name, callable $fn ): bool {
				self::assertSame( CronController::EXAM_HOLD_RELEASE_LOCK, $name );
				$fn();
				return true;
			}
		);
		$this->ticks->expects( self::once() )->method( 'releaseHolds' )->willReturn( 0 );

		$this->controller->handleExamHoldReleaseTick();
	}

	public function test_register_keeps_notifications_tick_on_fifteen_minutes(): void {
		$this->controller->register();

		self::assertSame( 'every_15_minutes', $GLOBALS['_fs_test_scheduled'][ CronHook::NotificationsTick->value ]['recurrence'] );
	}

	public function test_exam_tick_runs_under_named_lock_and_delegates_to_service(): void {
		$this->tickLock->expects( self::once() )->method( 'run' )->willReturnCallback(
			function ( string $name, callable $fn ): bool {
				self::assertSame( CronController::EXAM_AUTO_EXPIRE_LOCK, $name );
				$fn();
				return true;
			}
		);
		$this->ticks->expects( self::once() )->method( 'autoExpireTick' )->willReturn( array( 'expired' => 0, 'missed' => 0 ) );

		$this->controller->handleExamAutoExpireTick();
	}
	public function test_registration_preserves_all_hooks_and_does_not_resolve_any_job(): void {
		$GLOBALS['_fs_test_hook_registrations'] = array();
		try {
			$this->controller->register();
			$hooks = $GLOBALS['_fs_test_hook_registrations'];
			self::assertSame( array(
				'cron_schedules', CronHook::ExpireAttempts->value, CronHook::MissingTopicTick->value,
				CronHook::NotificationsTick->value, CronHook::RankingSnapshotTick->value,
				CronHook::ExamAutoExpireTick->value, CronHook::ExamHoldReleaseTick->value, CronHook::ExamOutboxTick->value,
			), array_column( $hooks, 'hook' ) );
			self::assertSame( array_fill( 0, 8, 10 ), array_column( $hooks, 'priority' ) );
			self::assertSame( array(), $this->container->requested );
			self::assertSame( array(
				CronHook::ExpireAttempts->value => 'hourly',
				CronHook::MissingTopicTick->value => 'every_minute',
				CronHook::NotificationsTick->value => 'every_15_minutes',
				CronHook::RankingSnapshotTick->value => 'every_15_minutes',
				CronHook::ExamAutoExpireTick->value => 'every_minute',
				CronHook::ExamHoldReleaseTick->value => 'every_minute',
				CronHook::ExamOutboxTick->value => 'every_minute',
			), array_map( static fn( array $event ): string => $event['recurrence'], $GLOBALS['_fs_test_scheduled'] ) );
			$schedule = $GLOBALS['_fs_test_scheduled'];
			$this->controller->register();
			self::assertSame( $schedule, $GLOBALS['_fs_test_scheduled'] );
			$this->services[ AdminAlertCronService::class ]->expects( self::once() )->method( 'missingTopicTick' );
			$hooks[2]['callback']();
			self::assertSame( array( AdminAlertCronService::class ), $this->container->requested );
		} finally {
			unset( $GLOBALS['_fs_test_hook_registrations'] );
		}
	}

	public function test_busy_lock_does_not_even_resolve_exam_worker(): void {
		$this->tickLock->expects( self::once() )->method( 'run' )->with( CronController::EXAM_OUTBOX_LOCK, self::isCallable() )->willReturn( false );
		$this->ticks->expects( self::never() )->method( 'deliverEvents' );
		$this->controller->handleExamOutboxTick();
		self::assertSame( array( ExamTickLock::class ), $this->container->requested );
	}

	public function test_notifications_keep_order_and_only_resolve_required_work(): void {
		$sequence = array();
		$this->services[ ClockInterface::class ]->method( 'now' )->willReturn( '2026-12-24 12:00:00' );
		$this->services[ AttendanceService::class ]->expects( self::once() )->method( 'autoMarkIndividualGroups' )->with( '2026-12-24 12:00:00' )->willReturnCallback( static function () use ( &$sequence ): int {
			$sequence[] = 'attendance';
			return 0;
		} );
		$this->services[ NotificationCronService::class ]->expects( self::once() )->method( 'tick' )->willReturnCallback( static function () use ( &$sequence ): void { $sequence[] = 'notifications'; } );
		$this->services[ AdminAlertCronService::class ]->expects( self::once() )->method( 'tick' )->willReturnCallback( static function () use ( &$sequence ): void { $sequence[] = 'alerts'; } );
		$this->controller->handleNotificationsTick();
		self::assertSame( array( 'attendance', 'notifications', 'alerts' ), $sequence );
		self::assertSame( array( AttendanceService::class, ClockInterface::class, NotificationCronService::class, AdminAlertCronService::class ), $this->container->requested );
	}

	public function test_expiration_and_ranking_resolve_their_own_services(): void {
		$this->services[ AssessmentAttemptRepository::class ]->expects( self::once() )->method( 'expireOverdue' )->willReturn( 0 );
		$this->controller->handleExpireAttempts();
		self::assertSame( array( AssessmentAttemptRepository::class ), $this->container->requested );
		$this->tickLock->expects( self::once() )->method( 'run' )->willReturnCallback( static function ( string $name, callable $fn ): bool {
			self::assertSame( 'ranking_snapshot', $name );
			$fn();
			return true;
		} );
		$this->services[ RankingSnapshotService::class ]->expects( self::once() )->method( 'capture' );
		$this->controller->handleRankingSnapshotTick();
		self::assertSame( array( AssessmentAttemptRepository::class, ExamTickLock::class, RankingSnapshotService::class ), $this->container->requested );
	}

}
