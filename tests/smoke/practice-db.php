<?php

declare( strict_types=1 );

/**
 * Real MariaDB/MySQL practice storage smoke check. Only connection-local temporary
 * tables, no student data or persistent schema changes.
 * Run: docker exec -i wp_app php < tests/smoke/practice-db.php
 */
require $argv[1] ?? '/var/www/html/wp-load.php';

use Inc\DTO\Course\SubmissionInputDTO;
use Inc\Enums\Course\AttemptSource;
use Inc\Enums\Settings\TableName;
use Inc\Migrations\Migration_1_0_115;
use Inc\Repositories\WPDBRepositories\StudentProgressLock;
use Inc\Repositories\WPDBRepositories\SubmissionRepository;
use Inc\Repositories\WPDBRepositories\TaskAttemptRepository;
use Inc\Repositories\WPDBRepositories\WorkTaskCheckRepository;
use Inc\Repositories\WPDBRepositories\TransferProgressRepository;

global $wpdb;

$originalPrefix = $wpdb->prefix;
$probePrefix = 'practice_probe_' . bin2hex( random_bytes( 4 ) ) . '_';
$tables = array( TableName::TaskAttempts, TableName::Submissions, TableName::WorkTaskChecks );
$created = array();

function practiceProbeExpect( bool $condition, string $label ): void {
	if ( ! $condition ) {
		throw new RuntimeException( 'FAIL: ' . $label );
	}
	echo 'PASS: ' . $label . PHP_EOL;
}

try {
	foreach ( $tables as $table ) {
		$source = $table->prefixed();
		$target = $probePrefix . $table->value;
		if ( false === $wpdb->query( $wpdb->prepare( 'CREATE TEMPORARY TABLE %i LIKE %i', $target, $source ) ) ) {
			throw new RuntimeException( 'Temporary schema unavailable: ' . $wpdb->last_error );
		}
		$created[] = $target;
		// Explicitly check the engine on the real table; transaction rollback relies on it.
		$engine = $wpdb->get_var( $wpdb->prepare( 'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s', $source ) );
		practiceProbeExpect( 'InnoDB' === $engine, $table->value . ' uses InnoDB' );
	}
	$wpdb->prefix = $probePrefix;
	$attemptTable = TableName::TaskAttempts->prefixed();
	// Simulate the old schema even when the real plugin database has already migrated.
	practiceProbeExpect( false !== $wpdb->query( $wpdb->prepare( 'ALTER TABLE %i MODIFY COLUMN attempt_number tinyint unsigned NOT NULL DEFAULT 1', $attemptTable ) ), 'old schema simulated on temporary table' );
	$migration = new Migration_1_0_115();
	$migration->up();
	$migration->up();
	$migration->down();

	$submissions = new SubmissionRepository( $wpdb );
	$attempts = new TaskAttemptRepository( $wpdb );
	$checks = new WorkTaskCheckRepository( $wpdb );
	$step = AttemptSource::workStepKey( 3 );

	$historyId = $attempts->create( 1, 5, $step, 9, 256, 'old correct', true, 2.0, 2.0, array( 'legacy_check_id' => 17 ), answeredAt: '2026-12-01 12:00:00', createdAt: '2026-12-01 10:00:00' );
	practiceProbeExpect( $historyId > 0 && 256 === $attempts->maxAttemptNumberByStep( 1, 5, $step ), 'attempt number exceeds 255 after migration and down()' );
	$history = $attempts->listByStepTaskPage( 1, 5, $step, 9, 20, 0 );
	practiceProbeExpect( 1 === count( $history ) && '2026-12-01 10:00:00' === $history[0]->createdAt && '2026-12-01 12:00:00' === $history[0]->answeredAt, 'imported UTC and local timestamps preserved' );

	$summaryId = $submissions->withPracticeTransaction( function () use ( $submissions, $attempts, $step ): int {
		$attemptId = $attempts->create( 1, 5, $step, 10, 257, 'manual answer', null, null, 3.0, array() );
		$taskId = $submissions->create( new SubmissionInputDTO( 1, 5, 3, 'practice', 10, 'manual answer', status: 'pending_review', score: 0.0, maxScore: 3.0 ) );
		$summaryId = $submissions->create( new SubmissionInputDTO( 1, 5, 3, 'practice', answerText: wp_json_encode( array( 9 => array( 'verdict' => 'correct', 'accepted' => false ), 10 => array( 'verdict' => 'pending', 'accepted' => false ) ) ), status: 'pending_review', score: 2.0, maxScore: 5.0 ) );
		practiceProbeExpect( min( $attemptId, $taskId, $summaryId ) > 0, 'attempt, task and aggregate inserted' );
		return $summaryId;
	} );
	$manual = $attempts->listByStepTaskPage( 1, 5, $step, 10, 20, 0 )[0];
	practiceProbeExpect( null === $manual->isCorrect && null === $manual->score, 'manual attempt remains unevaluated' );
	practiceProbeExpect( null !== $submissions->find( $summaryId )?->taskwisePracticeVerdicts(), 'committed taskwise snapshot readable' );

	try {
		$submissions->withPracticeTransaction( function () use ( $submissions, $attempts, $step, $summaryId ): void {
			practiceProbeExpect( $attempts->create( 1, 5, $step, 9, 258, 'rollback', true, 2.0, 2.0, array() ) > 0, 'insert before rollback' );
			practiceProbeExpect( $submissions->update( $summaryId, array( 'score' => 5.0 ) ), 'update before rollback' );
			throw new DomainException( 'intentional rollback' );
		} );
		throw new RuntimeException( 'Expected rollback' );
	} catch ( DomainException $e ) {
		practiceProbeExpect( 'intentional rollback' === $e->getMessage(), 'rollback propagated original error' );
	}
	practiceProbeExpect( 257 === $attempts->maxAttemptNumberByStep( 1, 5, $step ) && 2.0 === $submissions->find( $summaryId )?->score, 'attempt and aggregate update rolled back' );

	$other = new wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
	$lockKey = 'fs_student_' . substr( hash( 'sha256', "$probePrefix:1" ), 0, 40 );
	( new StudentProgressLock() )->run( 1, function () use ( $other, $lockKey ): void {
		$got = $other->get_var( $other->prepare( 'SELECT GET_LOCK(%s, 0)', $lockKey ) );
		if ( 1 === (int) $got ) {
			$other->get_var( $other->prepare( 'SELECT RELEASE_LOCK(%s)', $lockKey ) );
		}
		practiceProbeExpect( '0' === (string) $got, 'second connection cannot acquire student lock during a write' );
	} );
	practiceProbeExpect( '1' === (string) $other->get_var( $other->prepare( 'SELECT GET_LOCK(%s, 0)', $lockKey ) ), 'student lock released after write' );
	$other->get_var( $other->prepare( 'SELECT RELEASE_LOCK(%s)', $lockKey ) );

	practiceProbeExpect( $checks->create( 1, 5, 3, 9, 1, 'old correct', true ) > 0, 'old check fixture inserted' );
	// One migrated check, one wrong-only check in a continuation, and unrelated checks.
	$copied = $checks->create( 1, 5, 3, 9, 1, 'copied check', true );
	$attempts->create( 1, 5, $step, 9, 258, 'copied check', true, 2.0, 2.0, array( 'legacy_check_id' => $copied ) );
	$wrong = $checks->create( 1, 6, 3, 9, 2, 'wrong-only', false );
	$checks->create( 2, 6, 3, 9, 2, 'other student', false );
	$checks->create( 1, 6, 4, 9, 2, 'other work', false );
	$checks->create( 1, 6, 3, 11, 2, 'other task', false );
	practiceProbeExpect( 4 === $attempts->countPracticeHistory( 1, array( 5, 6 ), 3, 9 ), 'combined history includes only matching checks without migrated duplicate' );
	$history = $attempts->listPracticeHistoryPage( 1, array( 5, 6 ), 3, 9, 20, 0 );
	$preliminary = array_values( array_filter( $history, static fn( $attempt ) => $attempt->itemFeedback['legacy_precheck'] ?? false ) );
	practiceProbeExpect( 2 === count( $preliminary ) && in_array( $wrong, array_column( $preliminary, 'id' ), true ) && null === $preliminary[0]->score, 'preliminary checks retain verdict and no grade' );
	practiceProbeExpect( 1 === count( $attempts->listPracticeHistoryPage( 1, array( 5, 6 ), 3, 9, 3, 3 ) ), 'combined history uses SQL pagination' );

	$transfer = new TransferProgressRepository( $wpdb );
	$submissions->withPracticeTransaction( function () use ( $transfer ): void {
		$transfer->moveWork( 1, 3, 5, 15 );
		$transfer->moveWork( 1, 3, 6, 16 );
	} );
	practiceProbeExpect( 0 === $attempts->countPracticeHistory( 1, array( 5, 6 ), 3, 9 ) && 4 === $attempts->countPracticeHistory( 1, array( 15, 16 ), 3, 9 ), 'transfer preserves combined history and removes it from source lessons' );
	practiceProbeExpect( 15 === $submissions->find( $summaryId )?->groupLessonId, 'transfer preserves aggregate ID' );
	$submissions->withPracticeTransaction( function () use ( $transfer ): void {
		$transfer->moveWork( 1, 3, 15, 5 );
		$transfer->moveWork( 1, 3, 16, 6 );
	} );
	$submissions->withPracticeTransaction( function () use ( $submissions, $attempts, $checks, $step ): void {
		$submissions->deleteAllByStudentWorkLesson( 1, 5, 3, true );
		$attempts->deleteByStudentStep( 1, 5, $step, true );
		$checks->deleteByStudentWork( 1, 5, 3, true );
	} );
	practiceProbeExpect( null === $submissions->findAggregate( 1, 5, 3 ) && 0 === $attempts->countByStep( 1, 5, $step ) && array() === $checks->listByRound( 1, 5, 3, 1 ), 'reset deletes aggregate, history and old checks together' );
	echo 'PASS: practice storage smoke check completed' . PHP_EOL;
} finally {
	$wpdb->prefix = $originalPrefix;
	foreach ( $created as $table ) {
		$wpdb->query( $wpdb->prepare( 'DROP TEMPORARY TABLE IF EXISTS %i', $table ) );
	}
}
