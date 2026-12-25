<?php

declare(strict_types=1);

namespace Unit\Repositories;

use Inc\Repositories\WPDBRepositories\AssessmentAttemptRepository;
use Inc\Repositories\WPDBRepositories\AttendanceRepository;
use Inc\Repositories\WPDBRepositories\SubmissionRepository;
use PHPUnit\Framework\TestCase;

final class JournalMonthlyReadTest extends TestCase {
	public function test_monthly_queries_restrict_delivery_ids_and_keep_gradebook_predicates(): void {
		$db = new \FakeWpdb();
		$submissions = new SubmissionRepository( $db );
		$attempts = new AssessmentAttemptRepository( $db );
		$attendance = new AttendanceRepository( $db );
		$submissions->listForGradebookByGroupLessons( 7, array( 10, 11 ) );
		self::assertStringContainsString( 'gl.group_id = 7 AND s.group_lesson_id IN (10, 11)', $db->lastQuery() );
		self::assertStringContainsString( "s.task_id IS NULL AND s.status IN ('graded','submitted','pending_review')", $db->lastQuery() );
		$attempts->listByGroupLessonsForGradebook( 7, array( 10, 11 ) );
		self::assertStringContainsString( 'group_id = 7 AND group_lesson_id IN (10, 11)', $db->lastQuery() );
		self::assertStringContainsString( "status IN ('graded','submitted') AND exam_participation_id IS NULL", $db->lastQuery() );
		$attendance->listByGroupLessonIds( array( 10, 11 ) );
		self::assertStringContainsString( 'group_lesson_id IN (10, 11)', $db->lastQuery() );
		$count = count( $db->queries );
		$submissions->listForGradebookByGroupLessons( 7, array() );
		$attempts->listByGroupLessonsForGradebook( 7, array() );
		$attendance->listByGroupLessonIds( array() );
		self::assertCount( $count, $db->queries );
		$db->queueCol( array( 'homework', 'practice' ) );
		self::assertSame( array( 'homework', 'practice' ), $submissions->gradebookWorkTypes( 7 ) );
		self::assertStringContainsString( 'SELECT DISTINCT s.work_type', $db->lastQuery() );
		$db->queueCol( array( '2', '3' ) );
		self::assertSame( array( 2, 3 ), $attempts->journalAssessmentIds( 7 ) );
		self::assertStringContainsString( 'group_lesson_id IS NOT NULL', $db->lastQuery() );
	}
}
