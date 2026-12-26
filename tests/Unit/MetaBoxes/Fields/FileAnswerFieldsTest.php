<?php

declare( strict_types=1 );

namespace Unit\MetaBoxes\Fields;

use Inc\Enums\Subject\TaskTemplate;
use Inc\MetaBoxes\Fields\CriteriaField;
use Inc\MetaBoxes\Fields\FileAttachmentsField;
use Inc\MetaBoxes\Templates\FileAnswerTaskTemplate;
use PHPUnit\Framework\TestCase;

/** Поля шаблона «Развёрнутый ответ» (Эпик 13, D16/D17). */
class FileAnswerFieldsTest extends TestCase {

	/* ── FileAttachmentsField ────────────────────────────────────────────── */

	public function test_materials_sanitize_keeps_positive_ints_only(): void {
		$field = new FileAttachmentsField();

		self::assertSame(
			array( 'attachment_ids' => array( 5, 12 ) ),
			$field->sanitize( array( 'attachment_ids' => array( '5', '0', 'abc', 12, -3 ) ) )
		);
	}

	public function test_materials_sanitize_non_array_yields_empty(): void {
		$field = new FileAttachmentsField();

		self::assertSame( array( 'attachment_ids' => array() ), $field->sanitize( 'garbage' ) );
	}

	/* ── CriteriaField (D17: point-sum, без весов) ───────────────────────── */

	public function test_criteria_keep_multiline_text_and_integer_maximum(): void {
		$text = "Обоснование\n\nИЛИ\n\\frac{1}{2}";
		$input = array( 'criteria' => array( array( 'label' => $text, 'max_points' => 2.0 ) ) );
		self::assertSame( $input, ( new CriteriaField() )->sanitize( $input ) );
	}

	public function test_fractional_criterion_maximum_is_rejected(): void {
		$this->expectException( \InvalidArgumentException::class );
		( new CriteriaField() )->sanitize( array( 'criteria' => array(
			array( 'label' => 'К1', 'max_points' => 1.5 ),
		) ) );
	}

	public function test_invalid_row_blocks_the_whole_save(): void {
		$this->expectException( \InvalidArgumentException::class );
		( new CriteriaField() )->sanitize( array( 'criteria' => array(
			array( 'label' => 'К1', 'max_points' => 2 ),
			array( 'label' => '', 'max_points' => 1 ),
		) ) );
	}

	public function test_criteria_sanitize_non_array_yields_empty(): void {
		$field = new CriteriaField();

		self::assertSame( array( 'criteria' => array() ), $field->sanitize( null ) );
	}

	/* ── Шаблон и enum ───────────────────────────────────────────────────── */

	public function test_template_exposes_expected_field_keys(): void {
		$tpl = new FileAnswerTaskTemplate();

		self::assertSame( 'file_answer_task', $tpl->get_id() );
		self::assertSame(
			array( 'common_condition', 'task_condition', 'task_materials', 'rename_files', 'solution_text', 'task_code', 'task_criteria' ),
			array_keys( $tpl->get_fields() )
		);
	}

	public function test_enum_resolves_file_answer_case(): void {
		self::assertSame( TaskTemplate::FileAnswer, TaskTemplate::fromDatabase( 'file_answer_task' ) );
		self::assertSame( FileAnswerTaskTemplate::class, TaskTemplate::FileAnswer->class() );
	}

	public function test_level_mode_preserves_zero(): void {
		$value = array( 'mode' => 'levels', 'criteria' => array(
			array( 'label' => 'Ноль', 'max_points' => 0 ),
			array( 'label' => 'Полное', 'max_points' => 1 ),
		) );
		self::assertSame( $value, ( new CriteriaField() )->sanitize( $value ) );
	}

	#[\PHPUnit\Framework\Attributes\DataProvider( 'invalidLevels' )]
	public function test_invalid_levels_are_rejected_without_dropping_rows( array $levels ): void {
		$this->expectException( \InvalidArgumentException::class );
		( new CriteriaField() )->sanitize( array( 'mode' => 'levels', 'criteria' => array_map(
			static fn ( mixed $points ): array => array( 'label' => 'Описание', 'max_points' => $points ), $levels
		) ) );
	}

	public static function invalidLevels(): array {
		return array( array( array( 0, 0.5, 2 ) ), array( array( 0, 0 ) ), array( array( 0, 2 ) ), array( array( 1 ) ), array( array() ) );
	}
}
