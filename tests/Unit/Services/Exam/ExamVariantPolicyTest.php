<?php

declare( strict_types=1 );

namespace Tests\Unit\Services\Exam;

use Inc\DTO\Assessment\AssessmentDTO;
use Inc\DTO\Exam\ExamFormatDTO;
use Inc\Enums\Assessment\AssessmentKind;
use Inc\Enums\Assessment\ScoringPolicy;
use Inc\Enums\Exam\ExamDirection;
use Inc\Enums\Log\ErrorCode;
use Inc\Managers\Assessment\AssessmentManager;
use Inc\Services\Exam\ExamFormatRegistry;
use Inc\Services\Exam\ExamVariantPolicy;
use Inc\Shared\CodedException;
use PHPUnit\Framework\TestCase;

class ExamVariantPolicyTest extends TestCase {

	private AssessmentManager $assessments;
	private ExamFormatRegistry $formats;
	private ExamVariantPolicy $policy;

	protected function setUp(): void {
		parent::setUp();
		$this->assessments  = $this->createMock( AssessmentManager::class );
		$this->formats      = $this->createMock( ExamFormatRegistry::class );
		$this->policy       = new ExamVariantPolicy( $this->assessments, $this->formats, new \Inc\Services\Exam\HybridExamVariant( $this->createStub( \Inc\Managers\Wp\PostManager::class ), $this->createStub( \Inc\Managers\Wp\TermManager::class ) ) );
	}

	/** @param int[] $taskIds */
	private function assessment( string $subject = 'inf_ege', AssessmentKind $kind = AssessmentKind::EgeComputer, string $status = 'publish', array $taskIds = array( 1, 2, 3 ) ): AssessmentDTO {
		return new AssessmentDTO(
			id: 1, subjectKey: $subject, title: 'Вариант 1', taskIds: $taskIds,
			timeLimit: 235, attemptsAllowed: 1, passScore: 0.0,
			scoringPolicy: ScoringPolicy::Highest, status: $status,
			kind: $kind, taskPoints: array(), scoreMap: array(),
		);
	}

	private function format( AssessmentKind $kind = AssessmentKind::EgeComputer ): ExamFormatDTO {
		return new ExamFormatDTO(
			kind: $kind, direction: ExamDirection::Ege, unitCount: 27, primaryMax: 29,
			secondaryMax: 100, gradeMax: 0, durationMinutes: 235, scale: array(), unitMaxScores: array(),
		);
	}

	public function test_variant_of_same_subject_and_station_kind_passes(): void {
		$this->assessments->method( 'get' )->with( 1 )->willReturn( $this->assessment() );
		$this->formats->method( 'for' )->with( AssessmentKind::EgeComputer )->willReturn( $this->format() );

		self::assertNull( $this->policy->check( 1, 'inf_ege' ) );
	}

	public function test_paper_math_variant_reports_missing_positions(): void {
		$this->assessments->method( 'get' )->willReturn( $this->assessment( 'math', AssessmentKind::EgeMathPaper, 'publish', array() ) );

		self::assertStringContainsString( 'отсутствуют задания № 1, 2', (string) $this->policy->check( 1, 'math' ) );
	}

	public function test_paper_math_variant_resolves_numbered_tasks_and_criteria(): void {
		$posts = $this->createStub( \Inc\Managers\Wp\PostManager::class );
		$posts->method( 'get' )->willReturnCallback( static fn( int $id ): \WP_Post => new \WP_Post( array( 'ID' => $id, 'post_type' => 'math_tasks' ) ) );
		$posts->method( 'getMeta' )->willReturnCallback( static fn ( int $id ): array => $id <= 12
			? array( 'task_answer' => '0,50' )
			: array( 'task_criteria' => array( 'criteria' => array( array( 'label' => 'Решение', 'max_points' => ( new \Inc\Services\Exam\PaperMathExamConfig() )->unitMaxScores()[ $id ] ) ) ) ) );
		$variant = new \Inc\Services\Exam\HybridExamVariant( $posts, $this->createStub( \Inc\Managers\Wp\TermManager::class ) );
		$assessment = new AssessmentDTO(
			id: 1, subjectKey: 'math', title: 'Вариант 1', taskIds: range( 19, 1 ),
			timeLimit: 235, attemptsAllowed: 1, passScore: 0.0, scoringPolicy: ScoringPolicy::Highest,
			status: 'publish', kind: AssessmentKind::EgeMathPaper,
			taskPoints: array_map( 'floatval', ( new \Inc\Services\Exam\PaperMathExamConfig() )->unitMaxScores() ), scoreMap: array(),
			taskNumbers: array_combine( range( 1, 19 ), array_map( 'strval', range( 1, 19 ) ) ),
		);

		$tasks = $variant->tasks( $assessment );

		self::assertSame( range( 1, 19 ), array_keys( $tasks ) );
		self::assertSame( '0.5', $tasks[1]['answer'] );
		self::assertSame( array( array( 'label' => 'Решение', 'max' => 2 ) ), $tasks[13]['criteria'] );
	}

	public function test_catalog_returns_reason_for_incomplete_exam(): void {
		$assessment = $this->assessment( 'math', AssessmentKind::EgeMathPaper, 'publish', array() );
		$this->assessments->method( 'getBankBySubject' )->with( 'math' )->willReturn( array( $assessment ) );
		$this->assessments->method( 'get' )->with( 1 )->willReturn( $assessment );
		$result = $this->policy->catalogForSubject( 'math' );
		self::assertSame( array(), $result['variants'] );
		self::assertSame( 'Вариант 1', $result['unavailable_variants'][0]['title'] );
		self::assertStringContainsString( 'отсутствуют задания', $result['unavailable_variants'][0]['reason'] );
	}

	public function test_bank_variant_reads_current_numbers_and_falls_back_to_saved_slots(): void {
		$posts = $this->createStub( \Inc\Managers\Wp\PostManager::class );
		$posts->method( 'get' )->willReturnCallback( static fn ( int $id ): \WP_Post => new \WP_Post( array( 'ID' => $id, 'post_type' => 'fs_lms_problems' ) ) );
		$maxima = ( new \Inc\Services\Exam\PaperMathExamConfig() )->unitMaxScores();
		$posts->method( 'getMeta' )->willReturnCallback( static function ( int $id, string $key ) use ( $maxima ): mixed {
			return match ( $key ) {
				\Inc\Enums\Wp\PostMetaName::BankTaskSubject->value => 'math_ege',
				\Inc\Enums\Wp\PostMetaName::BankTaskNumber->value => 3 === $id ? '' : (string) $id,
				default => $id <= 12 ? array( 'task_answer' => 4 === $id ? 'четыре' : '42' ) : array( 'task_criteria' => array( 'criteria' => array( array( 'label' => 'Решение', 'max_points' => $maxima[$id] ) ) ) ),
			};
		} );
		$manager = $this->createStub( AssessmentManager::class );
		$manager->method( 'slotLayout' )->willReturn( range( 1, 19 ) );
		$variant = new \Inc\Services\Exam\HybridExamVariant( $posts, $this->createStub( \Inc\Managers\Wp\TermManager::class ), assessments: $manager );
		$assessment = $this->assessment( 'math_ege', AssessmentKind::EgeMathPaper, 'publish', range( 1, 19 ) );
		$tasks = $variant->tasks( $assessment );
		self::assertSame( range( 1, 19 ), array_keys( $tasks ) );
		self::assertSame( 'text', $tasks[4]['answer_mode'] );
		self::assertSame( 'четыре', $tasks[4]['answer'] );
		self::assertSame( 'numeric', $tasks[1]['answer_mode'] );
	}

	public function test_missing_variant_is_rejected(): void {
		$this->assessments->method( 'get' )->willReturn( null );

		self::assertSame( 'Вариант не найден.', $this->policy->check( 1, 'inf_ege' ) );
	}

	public function test_variant_of_other_subject_is_rejected(): void {
		$this->assessments->method( 'get' )->willReturn( $this->assessment( 'inf_oge' ) );

		self::assertStringContainsString( 'другому предмету', (string) $this->policy->check( 1, 'inf_ege' ) );
	}

	public function test_control_kind_is_rejected(): void {
		$this->assessments->method( 'get' )->willReturn( $this->assessment( 'inf_ege', AssessmentKind::Control ) );

		self::assertStringContainsString( 'только работа формата экзамена', (string) $this->policy->check( 1, 'inf_ege' ) );
	}

	public function test_rejected_when_format_registry_empty(): void {
		$this->assessments->method( 'get' )->willReturn( $this->assessment() );
		$this->formats->method( 'for' )->willReturn( null );

		self::assertStringContainsString( 'модуль экзаменов выключен', (string) $this->policy->check( 1, 'inf_ege' ) );
	}

	public function test_draft_variant_is_rejected(): void {
		$this->assessments->method( 'get' )->willReturn( $this->assessment( 'inf_ege', AssessmentKind::EgeComputer, 'draft' ) );
		$this->formats->method( 'for' )->willReturn( $this->format() );

		self::assertStringContainsString( 'не опубликован', (string) $this->policy->check( 1, 'inf_ege' ) );
	}

	public function test_variant_with_repeated_task_numbers_passes(): void {
		// Несколько заданий одного номера (например, два №14) — не причина отказа.
		$this->assessments->method( 'get' )->willReturn( $this->assessment( 'inf_ege', AssessmentKind::EgeComputer, 'publish', array( 1, 2 ) ) );
		$this->formats->method( 'for' )->willReturn( $this->format() );

		self::assertNull( $this->policy->check( 1, 'inf_ege' ) );
	}

	public function test_variant_without_tasks_is_rejected(): void {
		$this->assessments->method( 'get' )->willReturn( $this->assessment( 'inf_ege', AssessmentKind::EgeComputer, 'publish', array() ) );
		$this->formats->method( 'for' )->willReturn( $this->format() );

		self::assertSame( 'В варианте нет заданий.', $this->policy->check( 1, 'inf_ege' ) );
	}

	public function test_assert_throws_coded_exception_with_exam_state(): void {
		$this->assessments->method( 'get' )->willReturn( null );

		try {
			$this->policy->assert( 1, 'inf_ege' );
			self::fail( 'Ожидалось исключение.' );
		} catch ( CodedException $e ) {
			self::assertSame( ErrorCode::ExamState, $e->errorCode );
		}
	}
	public function test_paper_variant_freezes_exclusive_levels_and_content_without_summing_levels(): void {
		$config = new \Inc\Services\Exam\PaperMathExamConfig();
		$posts = $this->createStub( \Inc\Managers\Wp\PostManager::class );
		$posts->method( 'get' )->willReturnCallback( static fn( int $id ): \WP_Post => new \WP_Post( array( 'ID' => $id, 'post_type' => 'math_tasks' ) ) );
		$posts->method( 'getMeta' )->willReturnCallback( static function ( int $id ) use ( $config ): array {
			if ( $id <= 12 ) {
				return array( 'task_answer' => '-0,500', 'task_condition' => 'Условие' );
			}
			$levels = array();
			foreach ( range( 0, $config->unitMaxScores()[$id] ) as $score ) {
				$levels[] = array( 'label' => 'Уровень ' . $score, 'max_points' => $score );
			}
			return array( 'solution_text' => '<p>Эталон</p>', 'task_code' => 'x = 2', 'task_criteria' => array( 'mode' => 'levels', 'criteria' => $levels ) );
		} );
		$meta = $this->createStub( \Inc\Services\Task\TaskMetaService::class );
		$meta->method( 'getCombinedCondition' )->willReturn( '<p>Снимок условия</p>' );
		$meta->method( 'getTaskFiles' )->willReturn( array( array( 'url' => 'https://example.test/file.pdf' ) ) );
		$meta->method( 'getTaskMaterials' )->willReturn( array( array( 'url' => 'https://example.test/material.pdf' ) ) );
		$variant = new \Inc\Services\Exam\HybridExamVariant( $posts, $this->createStub( \Inc\Managers\Wp\TermManager::class ), new ExamFormatRegistry( $config ), $meta );
		$assessment = new AssessmentDTO(
			id: 1, subjectKey: 'math', title: 'Вариант', taskIds: range( 1, 19 ), timeLimit: 235,
			attemptsAllowed: 1, passScore: 0.0, scoringPolicy: ScoringPolicy::Highest, status: 'publish',
			kind: AssessmentKind::EgeMathPaper, taskPoints: array_map( 'floatval', $config->unitMaxScores() ),
			scoreMap: array(), taskNumbers: array_combine( range( 1, 19 ), array_map( 'strval', range( 1, 19 ) ) ),
		);
		$tasks = $variant->tasks( $assessment, true );
		self::assertSame( '-0.5', $tasks[1]['answer'] );
		self::assertSame( array( 'html' => '<p>Эталон</p>', 'code' => 'x = 2' ), $tasks[18]['review_solution'] );
		self::assertSame( 'levels', $tasks[18]['criteria_mode'] );
		self::assertSame( 4, $tasks[18]['max'] );
		self::assertSame( 'Уровень 0', $tasks[18]['levels'][0] );
		self::assertSame( array(), $tasks[18]['criteria'] );
		self::assertSame( 32, array_sum( array_column( $tasks, 'max' ) ) );
		self::assertSame( '<p>Снимок условия</p>', $tasks[1]['condition_html'] );
		self::assertCount( 2, $tasks[1]['files'] );
	}

	public function test_paper_variant_rejects_wrong_rubric_maximum_even_if_saved_weight_matches(): void {
		$posts = $this->createStub( \Inc\Managers\Wp\PostManager::class );
		$posts->method( 'get' )->willReturnCallback( static fn( int $id ): \WP_Post => new \WP_Post( array( 'ID' => $id, 'post_type' => 'math_tasks' ) ) );
		$posts->method( 'getMeta' )->willReturn( array( 'task_criteria' => array( 'criteria' => array( array( 'label' => 'Решение', 'max_points' => 2 ) ) ) ) );
		$variant = new \Inc\Services\Exam\HybridExamVariant( $posts, $this->createStub( \Inc\Managers\Wp\TermManager::class ) );
		$assessment = new AssessmentDTO(
			id: 1, subjectKey: 'math', title: 'Вариант', taskIds: array(14), timeLimit: 235,
			attemptsAllowed: 1, passScore: 0.0, scoringPolicy: ScoringPolicy::Highest, status: 'publish',
			kind: AssessmentKind::EgeMathPaper, taskPoints: array(14 => 2.0), scoreMap: array(), taskNumbers: array(14 => '14'),
		);
		$this->expectExceptionMessage( 'У задания №14 сумма максимумов по критериям должна совпадать с весом задания' );
		$variant->tasks( $assessment );
	}

}
