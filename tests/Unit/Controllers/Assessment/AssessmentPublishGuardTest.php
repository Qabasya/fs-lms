<?php

declare( strict_types=1 );

namespace Unit\Controllers\Assessment;

use Inc\Controllers\Assessment\AssessmentMetaBoxController;
use Inc\DTO\Assessment\AssessmentDTO;
use Inc\Enums\Assessment\AssessmentKind;
use Inc\Enums\Assessment\ScoringPolicy;
use Inc\Managers\Assessment\AssessmentManager;
use Inc\Managers\Wp\MetaBoxManager;
use Inc\Managers\Wp\PostManager;
use Inc\MetaBoxes\Templates\AssessmentTemplate;
use Inc\Registrars\MetaBoxRegistrar;
use Inc\Repositories\OptionsRepositories\SubjectRepository;
use Inc\Services\Task\TaskPublishGuard;
use PHPUnit\Framework\TestCase;

/**
 * Публикация контрольной: станции КЕГЭ/КОГЭ публикуются с любым составом —
 * не все номера и задания не на своих позициях больше не блокируют.
 */
class AssessmentPublishGuardTest extends TestCase {

	private AssessmentManager $assessments;
	private AssessmentMetaBoxController $controller;
	private \Inc\Services\Assessment\AssessmentKindGuard $kindGuard;
	private PostManager $taskPosts;
	private \Inc\Managers\Wp\TermManager $taskTerms;

	protected function setUp(): void {
		parent::setUp();
		unset( $_POST['fs_lms_meta'] );
		$this->assessments = $this->createMock( AssessmentManager::class );
		$this->kindGuard = $this->createMock( \Inc\Services\Assessment\AssessmentKindGuard::class );
		$this->taskPosts = $this->createStub( PostManager::class );
		$this->taskTerms = $this->createStub( \Inc\Managers\Wp\TermManager::class );

		$this->controller = new AssessmentMetaBoxController(
			$this->createMock( SubjectRepository::class ),
			$this->createMock( MetaBoxRegistrar::class ),
			$this->createMock( MetaBoxManager::class ),
			$this->createMock( AssessmentTemplate::class ),
			$this->createMock( PostManager::class ),
			$this->assessments,
			new TaskPublishGuard(),
			$this->createMock( \Inc\Services\Task\TaskBundleService::class ),
			$this->createMock( \Inc\Services\Assessment\AssessmentSlugService::class ),
			new \Inc\Services\Exam\ExamFormatRegistry(),
			$this->kindGuard,
			new \Inc\Services\Exam\HybridExamVariant( $this->taskPosts, $this->taskTerms ),
		);
	}

	private function assessment( AssessmentKind $kind, string $subject = 'inf' ): AssessmentDTO {
		return new AssessmentDTO(
			id: 7, subjectKey: $subject, title: 'ЕГЭ', taskIds: array( 1, 2 ),
			timeLimit: 0, attemptsAllowed: 0, passScore: 0.0,
			scoringPolicy: ScoringPolicy::Highest, status: 'draft',
			kind: $kind, taskPoints: array(), scoreMap: array(),
		);
	}

	/** @return array<string, mixed> */
	private function publishData( string $title = 'ЕГЭ' ): array {
		return array( 'post_type' => 'inf_assessments', 'post_status' => 'publish', 'post_title' => $title );
	}

	public function test_station_with_partial_composition_publishes(): void {
		$this->assessments->method( 'get' )->willReturn( $this->assessment( AssessmentKind::EgeComputer ) );

		$out = $this->controller->validateAssessmentTitle( $this->publishData(), array( 'ID' => 7 ) );

		$this->assertSame( 'publish', $out['post_status'] );
	}

	public function test_incomplete_hybrid_exam_cannot_be_published(): void {
		$this->assessments->method( 'get' )->willReturn( $this->assessment( AssessmentKind::EgeMathPaper, 'math_ege' ) );
		$data = array( 'post_type' => 'math_ege_assessments', 'post_status' => 'publish', 'post_title' => 'Пробник' );
		$out = $this->controller->validateAssessmentTitle( $data, array( 'ID' => 7 ) );
		self::assertSame( 'draft', $out['post_status'] );
	}

	public function test_hybrid_kind_selected_before_save_is_validated(): void {
		$this->assessments->method( 'get' )->willReturn( $this->assessment( AssessmentKind::Control, 'math_ege' ) );
		$this->kindGuard->method( 'allowedKind' )->with( 7, AssessmentKind::EgeMathPaper )->willReturn( AssessmentKind::EgeMathPaper );
		$_POST['fs_lms_meta'] = array( 'kind' => AssessmentKind::EgeMathPaper->value );
		$data = array( 'post_type' => 'math_ege_assessments', 'post_status' => 'publish', 'post_title' => 'Пробник' );
		$out = $this->controller->validateAssessmentTitle( $data, array( 'ID' => 7 ) );
		self::assertSame( 'draft', $out['post_status'] );
	}

	public function test_complete_hybrid_exam_with_text_answer_publishes(): void {
		$maxima = ( new \Inc\Services\Exam\PaperMathExamConfig() )->unitMaxScores();
		$this->taskPosts->method( 'get' )->willReturnCallback( static fn ( int $id ): \WP_Post => new \WP_Post( array( 'ID' => $id, 'post_type' => 'math_ege_tasks' ) ) );
		$this->taskTerms->method( 'getPostTerms' )->willReturnCallback( static fn ( int $id ): array => array( (object) array( 'name' => (string) $id ) ) );
		$this->taskPosts->method( 'getMeta' )->willReturnCallback( static fn ( int $id ): array => $id <= 12
			? array( 'task_answer' => 4 === $id ? 'четыре' : '1' )
			: array( 'task_criteria' => array( 'criteria' => array( array( 'label' => 'Решение', 'max_points' => $maxima[$id] ) ) ) )
		);
		$this->assessments->method( 'get' )->willReturn( new AssessmentDTO(
			id: 7, subjectKey: 'math_ege', title: 'Пробник', taskIds: range( 1, 19 ),
			timeLimit: 235, attemptsAllowed: 1, passScore: 0.0, scoringPolicy: ScoringPolicy::Highest,
			status: 'draft', kind: AssessmentKind::EgeMathPaper, taskPoints: array(), scoreMap: array()
		) );
		$data = array( 'post_type' => 'math_ege_assessments', 'post_status' => 'publish', 'post_title' => 'Пробник' );
		self::assertSame( 'publish', $this->controller->validateAssessmentTitle( $data, array( 'ID' => 7 ) )['post_status'] );
	}

	public function test_publish_without_title_reverts_to_draft(): void {
		$this->assessments->method( 'get' )->willReturn( $this->assessment( AssessmentKind::OgeComputer ) );

		$out = $this->controller->validateAssessmentTitle( $this->publishData( '' ), array( 'ID' => 7 ) );

		$this->assertSame( 'draft', $out['post_status'] );
	}
}
