<?php

declare( strict_types=1 );

namespace Unit\Templates;

use Inc\Enums\Subject\TaskTemplate;
use PHPUnit\Framework\TestCase;

class StepTaskTemplateTest extends TestCase {

	public function test_student_sees_both_oge_13_conditions_and_materials(): void {
		$step = array( 'type' => 'task', 'title' => 'ОГЭ №13' );
		$render = array(
			'template'       => TaskTemplate::AlternativeConditions->value,
			'auto_grade'     => false,
			'condition_html' => array( 1 => '<p>Создайте презентацию</p>', 2 => '<p>Создайте документ</p>' ),
			'files'          => array( array( 'name' => 'Материалы.zip', 'url' => '/oge-13.zip' ) ),
		);

		ob_start();
		include __DIR__ . '/../../../templates/frontend/lesson-player/partials/step-task.php';
		$html = (string) ob_get_clean();

		self::assertStringContainsString( 'Условие 1', $html );
		self::assertStringContainsString( '<p>Создайте презентацию</p>', $html );
		self::assertStringContainsString( 'Условие 2', $html );
		self::assertStringContainsString( '<p>Создайте документ</p>', $html );
		self::assertStringContainsString( 'href="/oge-13.zip"', $html );
		self::assertStringNotContainsString( 'fs-task-submit', $html );
	}
}
