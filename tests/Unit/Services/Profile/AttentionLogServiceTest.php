<?php

declare( strict_types=1 );

namespace Unit\Services\Profile;

use Inc\Services\Profile\AttentionLogService;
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
}
