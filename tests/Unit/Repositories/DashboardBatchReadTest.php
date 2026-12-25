<?php

declare( strict_types=1 );

namespace Tests\Unit\Repositories;

use Inc\Repositories\WPDBRepositories\GroupLessonRepository;
use Inc\Repositories\WPDBRepositories\StudentRecordRepository;
use Inc\Repositories\WPDBRepositories\SubstitutionRepository;
use Inc\Managers\Course\LessonManager;
use Inc\Managers\Wp\PostManager;
use Inc\Services\Subject\PostTypeResolver;
use PHPUnit\Framework\TestCase;

final class DashboardBatchReadTest extends TestCase {
	public function test_rosters_read_twenty_groups_with_one_query(): void {
		$db = $this->createMock( \wpdb::class );
		$db->expects( self::once() )->method( 'prepare' )->willReturnCallback( static function ( string $sql, array $args ): string {
			self::assertStringContainsString( 'status = %s', $sql );
			self::assertSame( range( 1, 20 ), array_slice( $args, 1, -1 ) );
			self::assertSame( 'active', end( $args ) );
			return $sql;
		} );
		$db->expects( self::once() )->method( 'get_results' )->willReturn( array(
			array( 'group_id' => 1, 'student_person_id' => 2, 'snapshot_last_name' => 'А', 'snapshot_first_name' => 'Б' ),
			array( 'group_id' => 1, 'student_person_id' => 3, 'snapshot_last_name' => 'В', 'snapshot_first_name' => 'Г' ),
			array( 'group_id' => 20, 'student_person_id' => 2, 'snapshot_last_name' => 'А', 'snapshot_first_name' => 'Б' ),
		) );
		self::assertSame( array( 1 => array( 'count' => 2, 'names' => array( 2 => 'А Б', 3 => 'В Г' ) ), 20 => array( 'count' => 1, 'names' => array( 2 => 'А Б' ) ) ), ( new StudentRecordRepository( $db ) )->activeRostersByGroups( array_merge( range( 1, 20 ), array( 1 ) ) ) );
	}

	public function test_lessons_and_substitutions_each_read_twenty_groups_with_one_query(): void {
		$db = $this->createMock( \wpdb::class );
		$db->expects( self::exactly( 2 ) )->method( 'get_results' )->willReturnOnConsecutiveCalls(
			array( array( 'id' => 1, 'group_id' => 1, 'position' => 0, 'has_attendance' => 1 ), array( 'id' => 2, 'group_id' => 20, 'position' => 0 ) ),
			array( array( 'id' => 1, 'group_id' => 20, 'substitute_teacher_id' => 15, 'valid_from' => '2026-05-01', 'valid_to' => '2026-05-31' ) )
		);
		$db->expects( self::exactly( 2 ) )->method( 'prepare' )->willReturnCallback( static function ( string $sql, array $args ): string {
			self::assertSame( range( 1, 20 ), array_slice( $args, -20 ) );
			self::assertStringContainsString( 'ORDER BY', $sql );
			return $sql;
		} );
		$rows = ( new GroupLessonRepository( $db ) )->listByGroups( range( 1, 20 ), true );
		self::assertSame( array( 1, 20 ), array_keys( $rows ) );
		self::assertTrue( $rows[1][0]->hasAttendance );
		$subs = ( new SubstitutionRepository( $db ) )->listByGroups( range( 1, 20 ) );
		self::assertSame( 15, $subs[20][0]->substituteTeacherId );
	}

	public function test_active_enrollments_for_streaks_are_read_once_for_twenty_groups(): void {
		$db = $this->createMock( \wpdb::class );
		$db->expects( self::once() )->method( 'prepare' )->willReturnCallback( static function ( string $sql, array $args ): string {
			self::assertStringContainsString( 'ORDER BY group_id ASC, enrolled_at DESC', $sql );
			self::assertSame( range( 1, 20 ), array_slice( $args, 1, -1 ) );
			self::assertSame( 'active', end( $args ) );
			return $sql;
		} );
		$db->expects( self::once() )->method( 'get_results' )->willReturn( array(
			array( 'group_id' => 1, 'student_person_id' => 2, 'enrolled_at' => '2026-05-20 10:00:00', 'snapshot_last_name' => 'Test' ),
			array( 'group_id' => 20, 'student_person_id' => 3, 'enrolled_at' => '2026-05-01 10:00:00' ),
		) );
		$records = ( new StudentRecordRepository( $db ) )->findActiveByGroups( range( 1, 20 ) );
		self::assertSame( array( 1, 20 ), array_keys( $records ) );
		self::assertSame( '2026-05-20 10:00:00', $records[1][0]->enrolledAt );
		self::assertSame( 3, $records[20][0]->studentPersonId );
	}

	public function test_current_candidates_query_only_time_window_and_minimal_fields(): void {
		$db = $this->createMock( \wpdb::class );
		$now = '2026-05-20 10:00:00';
		$from = '2026-05-20 09:00:00';
		$db->expects( self::once() )->method( 'prepare' )->willReturnCallback( static function ( string $sql, array $args ) use ( $now, $from ): string {
			self::assertSame( array( 1, 20, $now, $now, $from ), array_slice( $args, 1 ) );
			self::assertStringContainsString( 'scheduled_at <= %s AND (ends_at >= %s OR (ends_at IS NULL AND scheduled_at > %s))', $sql );
			self::assertStringNotContainsString( 'SELECT *', $sql );
			self::assertStringNotContainsString( 'EXISTS', $sql );
			self::assertStringContainsString( 'ORDER BY group_id ASC, position ASC, id ASC', $sql );
			return $sql;
		} );
		$db->expects( self::once() )->method( 'get_results' )->willReturn( array(
			array( 'id' => 7, 'group_id' => 20, 'position' => 2, 'scheduled_at' => $from, 'ends_at' => $now, 'teacher_user_id' => 99, 'kind' => 'individual' ),
		) );
		$repo = new GroupLessonRepository( $db );
		self::assertSame( array(), $repo->currentCandidatesByGroups( array(), $now, $from ) );
		$rows = $repo->currentCandidatesByGroups( array( 1, 20, 1 ), $now, $from );
		self::assertSame( array( 20 ), array_keys( $rows ) );
		self::assertSame( 99, $rows[20][0]->teacherUserId );
		self::assertTrue( $rows[20][0]->kind->isIndividual() );
	}

	public function test_empty_batches_do_not_query(): void {
		$db = $this->createMock( \wpdb::class );
		$db->expects( self::never() )->method( 'get_results' );
		self::assertSame( array(), ( new GroupLessonRepository( $db ) )->listByGroups( array(), true ) );
		self::assertSame( array(), ( new StudentRecordRepository( $db ) )->activeRostersByGroups( array() ) );
		self::assertSame( array(), ( new SubstitutionRepository( $db ) )->listByGroups( array() ) );
	}

	public function test_sql_error_does_not_look_like_empty_schedule(): void {
		$db = $this->createMock( \wpdb::class );
		$db->last_error = 'test error';
		$db->method( 'get_results' )->willReturn( array() );
		$this->expectException( \RuntimeException::class );
		( new GroupLessonRepository( $db ) )->listByGroups( array( 1 ), true );
	}

	public function test_title_projection_primes_posts_once_without_metadata(): void {
		$posts = $this->createMock( PostManager::class );
		$posts->expects( self::once() )->method( 'primePostCache' )->with( array( 1, 2, 3 ) );
		$posts->expects( self::never() )->method( 'getMeta' );
		$posts->expects( self::exactly( 3 ) )->method( 'get' )->willReturnMap( array(
			array( 1, new \WP_Post( array( 'ID' => 1, 'post_type' => PostTypeResolver::lessons( 'inf' ), 'post_title' => 'Тема' ) ) ),
			array( 2, new \WP_Post( array( 'ID' => 2, 'post_type' => 'post', 'post_title' => 'Не урок' ) ) ),
			array( 3, null ),
		) );
		self::assertSame( array( 1 => 'Тема' ), ( new LessonManager( $posts ) )->topicsByIds( array( 1, 1, 2, 3 ) ) );
	}
}
