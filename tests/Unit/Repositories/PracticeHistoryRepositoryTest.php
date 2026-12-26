<?php

declare( strict_types=1 );

namespace Tests\Unit\Repositories;

use Inc\Enums\Course\AttemptSource;
use Inc\Repositories\WPDBRepositories\TaskAttemptRepository;
use PHPUnit\Framework\TestCase;

class PracticeHistoryRepositoryTest extends TestCase {

	public function test_combines_scoped_history_and_excludes_only_migrated_checks(): void {
		$db = new \FakeWpdb();
		$db->queueCol( array( '17', '18' ) )->queueVar( '21' );
		$repo = new TaskAttemptRepository( $db );
		self::assertSame( 21, $repo->countPracticeHistory( 10, array( 5, 6, 5 ), 3, 42 ) );
		$sql = $db->lastQuery();
		self::assertStringContainsString( 'UNION ALL', $sql );
		self::assertStringContainsString( 'id NOT IN (17, 18)', $sql );
		self::assertSame( 2, substr_count( $sql, 'student_person_id = 10 AND group_lesson_id IN (5, 6)' ) );
		self::assertStringContainsString( "step_key = '" . AttemptSource::workStepKey( 3 ) . "' AND task_id = 42", $sql );
		self::assertStringContainsString( 'work_id = 3 AND task_id = 42', $sql );

		$db->queueCol( array( '17', '18' ) )->queueResults( array( array(
			'id' => 19, 'student_person_id' => 10, 'group_lesson_id' => 6,
			'step_key' => AttemptSource::workStepKey( 3 ), 'task_id' => 42, 'attempt_number' => 2,
			'answer' => '"wrong"', 'is_correct' => 0, 'score' => null, 'max_score' => null,
			'item_feedback' => '{"legacy_precheck":true}', 'created_at' => '2026-12-25 12:00:00',
		) ) );
		$page = $repo->listPracticeHistoryPage( 10, array( 5, 6 ), 3, 42, 20, 20 );
		self::assertStringContainsString( 'ORDER BY created_at DESC, sort_source DESC, id DESC LIMIT 20 OFFSET 20', $db->lastQuery() );
		self::assertSame( 'wrong', $page[0]->answer );
		self::assertFalse( $page[0]->isCorrect );
		self::assertNull( $page[0]->score );
		self::assertTrue( $page[0]->itemFeedback['legacy_precheck'] );
	}

	public function test_empty_scope_does_not_read_database(): void {
		$db = new \FakeWpdb();
		$repo = new TaskAttemptRepository( $db );
		self::assertSame( 0, $repo->countPracticeHistory( 10, array(), 3, 42 ) );
		self::assertSame( array(), $repo->listPracticeHistoryPage( 10, array(), 3, 42, 20, 0 ) );
		self::assertSame( array(), $db->queries );
	}
}
