<?php

declare( strict_types=1 );

namespace Unit\Services\Profile;

use Inc\Services\Profile\AttentionLogService;
use Inc\Repositories\WPDBRepositories\Log\AttentionLogRepository;
use PHPUnit\Framework\TestCase;

final class AttentionLogServiceTest extends TestCase {
	public function test_description_contains_group_and_event_details_without_actor_name(): void {
		$row = array(
			'group_name' => 'Математика ЕГЭ',
			'teacher_name' => 'Иван Иванов',
			'student_name' => 'Пётр Петров',
			'topic' => 'Уравнения',
			'date' => '2026-12-16',
			'start' => '15:00',
			'count' => 3,
		);
		$expected = array(
			'journal' => 'Группа: Математика ЕГЭ · Уравнения · 16.12',
			'fill' => 'Группа: Математика ЕГЭ · Уравнения · 16.12',
			'absence' => 'Группа: Математика ЕГЭ · Пропущено подряд: 3',
			'homework' => 'Группа: Математика ЕГЭ · Не сдано подряд ДЗ: 3',
			'review' => 'Группа: Математика ЕГЭ · Ученик: Пётр Петров · Уравнения',
			'missing_topic' => 'Группа: Математика ЕГЭ · 16.12 · 15:00',
			'queue' => 'Группа: Математика ЕГЭ · Работ на проверке: 3',
		);
		foreach ( $expected as $kind => $description ) {
			self::assertSame( $description, AttentionLogService::describe( array( 'kind' => $kind ) + $row ) );
		}
	}

	public function test_legacy_description_removes_repeated_actor_and_does_not_invent_group(): void {
		self::assertSame( 'пропущено подряд: 3', AttentionLogService::displayDescription( 'Пётр Петров — пропущено подряд: 3', 'Пётр Петров', 'absence' ) );
		self::assertSame( 'Группа не зафиксирована', AttentionLogService::displayDescription( 'Иван Иванов', 'Иван Иванов', 'missing_topic' ) );
		self::assertSame( 'Группа: Математика · Работ на проверке: 3', AttentionLogService::displayDescription( 'Группа: Математика · Работ на проверке: 3', 'Иван Иванов', 'queue' ) );
	}
	public function test_snapshot_preserves_keys_roles_and_first_occurrence(): void {
		$repo = $this->createMock( AttentionLogRepository::class );
		$repo->expects( self::once() )->method( 'synchronize' )->with( array(
			hash( 'sha256', 'absence|7|9|12' ) => array(
				'actor_role' => 'student', 'actor_id' => 9, 'actor_name' => 'Student', 'event_type' => 'absence',
				'description' => 'Группа: Test · Пропущено подряд: 3',
			),
			hash( 'sha256', 'fill|7|0|22' ) => array(
				'actor_role' => 'staff', 'actor_id' => 0, 'actor_name' => 'Не назначен', 'event_type' => 'fill',
				'description' => 'Группа: Test',
			),
			hash( 'sha256', 'queue|7|0|' ) => array(
				'actor_role' => 'staff', 'actor_id' => 8, 'actor_name' => 'Teacher', 'event_type' => 'queue',
				'description' => 'Группа: Test · Работ на проверке: 4',
			),
		), false );
		$alert = array( 'kind' => 'absence', 'group_id' => 7, 'group_name' => 'Test', 'person_id' => 9, 'student_name' => 'Student', 'first_lesson_id' => 12, 'count' => 3 );
		( new AttentionLogService( $repo ) )->record( array(
			'alerts' => array( $alert, array( 'count' => 4 ) + $alert ),
			'to_fill' => array( array( 'group_id' => 7, 'group_name' => 'Test', 'group_lesson_id' => 22 ) ),
			'to_review' => array( array( 'group_id' => 7, 'group_name' => 'Test', 'teacher_id' => 8, 'teacher_name' => 'Teacher', 'count' => 4 ) ),
		) );
	}

	public function test_incomplete_snapshot_is_not_synchronized(): void {
		$repo = $this->createMock( AttentionLogRepository::class );
		$repo->expects( self::never() )->method( 'synchronize' );
		( new AttentionLogService( $repo ) )->record( array( 'alerts' => array() ) );
	}

}
