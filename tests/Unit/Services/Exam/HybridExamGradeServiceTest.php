<?php

declare( strict_types=1 );

namespace Tests\Unit\Services\Exam;

use Inc\Services\Exam\PaperMathExamConfig;
use Inc\Services\Exam\HybridExamGradeService;
use PHPUnit\Framework\TestCase;

class HybridExamGradeServiceTest extends TestCase {
	public function test_text_preserves_leading_zero_and_uses_existing_normalization(): void {
		$tasks = array(
			1 => array( 'task_id' => 1, 'max' => 2, 'online' => true, 'answer_mode' => 'text', 'answer' => 'слово' ),
			2 => array( 'task_id' => 2, 'max' => 1, 'online' => true, 'answer_mode' => 'text', 'answer' => '012' ),
		);
		$result = ( new HybridExamGradeService() )->evaluate( $tasks, array( 1 => array( 'answer' => 'СЛО ВО' ), 2 => array( 'answer' => '12' ) ), true );
		self::assertTrue( $result['ready'] );
		self::assertSame( 2, $result['primary'] );
		self::assertSame( 'СЛО ВО', $result['tasks'][1]['answer'] );
	}

	private function tasks(): array {
		$tasks = array();
		foreach ( ( new PaperMathExamConfig() )->unitMaxScores() as $number => $max ) {
			$tasks[$number] = array( 'task_id' => $number + 100, 'online' => $number <= 12, 'max' => $max, 'answer' => $number <= 12 ? '0.5' : null, 'criteria' => array() );
			if ( $number > 12 ) {
				$tasks[$number]['criteria_mode'] = 'sum';
				$tasks[$number]['criteria'] = array( array( 'label' => 'A', 'max' => 1 ), array( 'label' => 'B', 'max' => $max - 1 ) );
			}
		}
		$tasks[13]['criteria_mode'] = 'levels';
		$tasks[13]['levels'] = array( 0 => 'Нет решения', 1 => 'Часть', 2 => 'Полное' );
		$tasks[13]['criteria'] = array();
		return $tasks;
	}

	public function test_empty_and_zero_are_distinct_and_wrong_text_is_scored_zero(): void {
		$service = new HybridExamGradeService();
		$result = $service->evaluate( $this->tasks(), array(
			1 => array( 'answer' => '0,500' ),
			2 => array( 'answer' => '0' ),
			3 => array( 'answer' => '1,2.3' ),
		), true );
		self::assertSame( 1, $result['tasks'][1]['score'] );
		self::assertSame( '0,500', $result['tasks'][1]['answer'] );
		self::assertSame( 0, $result['tasks'][2]['score'] );
		self::assertSame( 'graded', $result['tasks'][2]['state'] );
		self::assertArrayNotHasKey( 3, $result['errors'] );
		self::assertSame( 0, $result['tasks'][3]['score'] );
		self::assertSame( 'not_started', $result['tasks'][4]['state'] );
		self::assertFalse( $result['ready'] );
		self::assertNull( $result['primary'] );
	}

	public function test_levels_are_exclusive_and_incomplete_criteria_are_pending(): void {
		$result = ( new HybridExamGradeService() )->evaluate( $this->tasks(), array(
			13 => array( 'state' => 'graded', 'level' => '0' ),
			14 => array( 'state' => 'graded', 'scores' => array( 0 => 1 ) ),
			15 => array( 'state' => 'graded', 'scores' => array( 0 => 0, 1 => 0 ) ),
			16 => array( 'state' => 'not_started' ),
			17 => array( 'state' => 'graded', 'scores' => array( 0 => 2, 1 => 1 ) ),
		), false );
		self::assertSame( 0, $result['tasks'][13]['level'] );
		self::assertSame( 'graded', $result['tasks'][13]['state'] );
		self::assertSame( array( 0 => 1 ), $result['tasks'][14]['criteria_scores'] );
		self::assertNull( $result['tasks'][14]['score'] );
		self::assertSame( 'graded', $result['tasks'][15]['state'] );
		self::assertSame( 0, $result['tasks'][15]['score'] );
		self::assertSame( 'not_started', $result['tasks'][16]['state'] );
		self::assertSame( 0, $result['tasks'][16]['score'] );
		self::assertArrayHasKey( 17, $result['errors'] );
		self::assertFalse( $result['ready'] );
	}

	public function test_full_frozen_variant_has_32_primary_points(): void {
		$tasks = $this->tasks();
		$entries = array();
		foreach ( $tasks as $number => $task ) {
			$entries[$number] = $number <= 12
				? array( 'answer' => '0.50' )
				: ( 13 === $number ? array( 'state' => 'graded', 'level' => 2 ) : array( 'state' => 'graded', 'scores' => array_column( $task['criteria'], 'max' ) ) );
		}
		$result = ( new HybridExamGradeService() )->evaluate( $tasks, $entries, true );
		self::assertTrue( $result['ready'] );
		self::assertSame( 32, $result['primary'] );
		self::assertSame( array(), $result['errors'] );
	}
	
	public function test_unknown_position_is_rejected(): void {
		$this->expectException( \InvalidArgumentException::class );
		( new HybridExamGradeService() )->evaluate( $this->tasks(), array( 20 => array( 'answer' => '1' ) ), true );
	}
}
