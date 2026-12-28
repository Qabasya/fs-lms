<?php

declare( strict_types=1 );

namespace Unit\Services\Course;

use Inc\Enums\Course\StepType;
use Inc\Managers\Course\LessonManager;
use Inc\Managers\Wp\PostManager;
use Inc\Managers\Wp\TermManager;
use Inc\Services\Course\LessonAuthoringService;
use Inc\Services\Task\TaskBundleService;
use PHPUnit\Framework\TestCase;

class LessonAuthoringServiceTest extends TestCase {

	private LessonAuthoringService $service;
	private LessonManager          $lessons;

	protected function setUp(): void {
		parent::setUp();
		fs_test_reset_posts();
		$posts         = new PostManager();
		$this->lessons = new LessonManager( $posts );
		$bankAccess = $this->getMockBuilder( \Inc\Services\Course\CourseMaterialAccessService::class )
			->setConstructorArgs( array( $posts, new \Inc\Managers\Course\CourseManager( $posts ),
				$this->createStub( \Inc\Services\Course\ContentUsageService::class ),
				$this->createStub( \Inc\Services\Course\CourseAuthorAccessService::class ) ) )
			->onlyMethods( array( 'canReadMaterial' ) )->getMock();
		$bankAccess->method( 'canReadMaterial' )->willReturn( true );
		$this->service = new LessonAuthoringService(
			$posts,
			$this->lessons,
			new \Inc\Services\Template\TemplateRegistry(),
			new TaskBundleService( $posts, $this->createMock( TermManager::class ) ),
			new \Inc\Managers\Assessment\AssessmentManager( $posts ),
			$bankAccess
		);
	}

	/**
	 * @param int $id
	 * @return string[] ключи шагов урока по порядку
	 */
	private function stepKeys( int $id ): array {
		return array_map( static fn ( $s ): string => $s->key, $this->lessons->get( $id )->steps );
	}

	private function seedLesson( int $id, string $subject, array $stepKeys ): void {
		$steps = array_map(
			static fn ( string $k ): array => array( 'key' => $k, 'type' => 'text', 'payload' => array( 'content' => $k ) ),
			$stepKeys
		);
		fs_test_seed_post(
			array( 'ID' => $id, 'post_type' => $subject . '_lessons', 'post_title' => 'Урок ' . $id ),
			array( 'fs_lms_meta' => array( 'steps' => $steps ) )
		);
	}

	public function test_work_candidates_expose_work_type_from_meta(): void {
		fs_test_seed_post(
			array( 'ID' => 1, 'post_type' => 'inf_works', 'post_title' => 'ДЗ' ),
			array( 'fs_lms_meta' => array( 'work_type' => 'homework' ) )
		);

		$candidates = $this->service->getWorkCandidates( 'inf', '', 'subject' );

		self::assertCount( 1, $candidates );
		self::assertSame( 'homework', $candidates[0]['work_type'] );
	}

	public function test_lesson_candidates_exclude_group_specific_forks(): void {
		$this->seedLesson( 10, 'inf', array( 's1' ) );
		$this->seedLesson( 11, 'inf', array( 's2' ) );
		update_post_meta( 11, \Inc\Enums\Wp\PostMetaName::ForkedForGroup->value, 4 );
		$this->seedLesson( 12, 'math', array( 's3' ) );
		self::assertSame( array( 10 ), array_column( $this->service->getStepCandidates( 'inf', 'lesson' ), 'id' ) );
	}

	public function test_work_candidates_filter_by_type(): void {
		fs_test_seed_post( array( 'ID' => 1, 'post_type' => 'inf_works' ), array( 'fs_lms_meta' => array( 'work_type' => 'homework' ) ) );
		fs_test_seed_post( array( 'ID' => 2, 'post_type' => 'inf_works' ), array( 'fs_lms_meta' => array( 'work_type' => 'practice' ) ) );

		$ids = array_column( $this->service->getWorkCandidates( 'inf', 'practice', 'subject' ), 'id' );

		self::assertSame( array( 2 ), $ids );
	}

	public function test_filtered_work_candidates_paginate_after_filtering(): void {
		for ( $id = 1; $id <= 105; $id++ ) {
			fs_test_seed_post( array( 'ID' => $id, 'post_type' => 'inf_works', 'post_title' => sprintf( 'Work %03d', $id ) ), array(
				'fs_lms_meta' => array( 'work_type' => 51 > $id ? 'homework' : 'practice' ),
			) );
		}
		$first = $this->service->getWorkCandidates( 'inf', 'practice', 'subject', '', 1 );
		$second = $this->service->getWorkCandidates( 'inf', 'practice', 'subject', '', 2 );
		self::assertCount( 50, $first );
		self::assertCount( 5, $second );
		self::assertSame( array(), array_intersect( array_column( $first, 'id' ), array_column( $second, 'id' ) ) );
	}

	public function test_validate_work_ids_drops_foreign(): void {
		fs_test_seed_post( array( 'ID' => 1, 'post_type' => 'inf_works' ) );
		fs_test_seed_post( array( 'ID' => 2, 'post_type' => 'inf_lessons' ) );

		self::assertSame( array( 1 ), $this->service->validateWorkIds( 'inf', array( 1, 2 ) ) );
	}

	public function test_build_steps_assigns_key_when_missing_and_keeps_existing(): void {
		$steps = $this->service->buildSteps( array(
			array( 'type' => 'text', 'payload' => array( 'content' => 'A' ) ),
			array( 'key' => 'fixed', 'type' => 'work', 'payload' => array( 'ref' => 5 ) ),
		) );

		self::assertCount( 2, $steps );
		self::assertNotSame( '', $steps[0]->key );
		self::assertSame( StepType::Text, $steps[0]->type );
		self::assertSame( 'fixed', $steps[1]->key );
		self::assertSame( 5, $steps[1]->payload['ref'] );
	}

	public function test_build_steps_drops_unknown_type_and_non_array(): void {
		$steps = $this->service->buildSteps( array(
			array( 'type' => 'bogus', 'payload' => array() ),
			'garbage',
			array( 'type' => 'video', 'payload' => array( 'url' => 'x' ) ),
		) );

		self::assertCount( 1, $steps );
		self::assertSame( StepType::Video, $steps[0]->type );
	}

	public function test_build_steps_rejects_retired_task_type(): void {
		self::assertSame( array(), $this->service->buildSteps( array(
			array( 'key' => 'old', 'type' => 'task', 'payload' => array( 'ref' => 42 ) ),
		), 'inf' ) );
	}

	public function test_build_steps_zeroes_ref_of_foreign_subject(): void {
		fs_test_seed_post( array( 'ID' => 7, 'post_type' => 'mat_works' ) ); // работа чужого предмета

		$steps = $this->service->buildSteps(
			array( array( 'type' => 'work', 'payload' => array( 'ref' => 7 ) ) ),
			'inf'
		);

		self::assertSame( 0, $steps[0]->payload['ref'] );
	}

	public function test_build_steps_keeps_ref_of_matching_subject(): void {
		fs_test_seed_post( array( 'ID' => 8, 'post_type' => 'inf_works' ) );

		$steps = $this->service->buildSteps(
			array( array( 'type' => 'work', 'payload' => array( 'ref' => 8 ) ) ),
			'inf'
		);

		self::assertSame( 8, $steps[0]->payload['ref'] );
	}

	public function test_two_lesson_steps_reference_the_same_existing_work(): void {
		fs_test_seed_post( array( 'ID' => 8, 'post_type' => 'inf_works' ) );
		$first = $this->service->buildSteps( array( array( 'key' => 'work-first', 'type' => 'work', 'payload' => array( 'ref' => 8 ) ) ), 'inf' );
		$second = $this->service->buildSteps( array( array( 'key' => 'work-second', 'type' => 'work', 'payload' => array( 'ref' => 8 ) ) ), 'inf' );

		self::assertNotSame( $first[0]->key, $second[0]->key );
		self::assertSame( 8, $first[0]->payload['ref'] );
		self::assertSame( 8, $second[0]->payload['ref'] );
	}



	private function seedAssessment( int $id, string $kind ): void {
		fs_test_seed_post(
			array( 'ID' => $id, 'post_type' => 'inf_assessments', 'post_title' => 'Работа ' . $id ),
			array( 'fs_lms_meta' => array( 'kind' => $kind ) )
		);
	}

	public function test_station_assessments_are_not_step_candidates(): void {
		$this->seedAssessment( 21, 'ege_computer' );
		$this->seedAssessment( 22, 'oge_computer' );

		self::assertSame( array(), $this->service->getStepCandidates( 'inf', 'assessment' ) );
	}

	public function test_control_assessments_are_step_candidates(): void {
		$this->seedAssessment( 23, 'control' );
		$this->seedAssessment( 24, 'ege_computer' );

		$candidates = $this->service->getStepCandidates( 'inf', 'assessment' );

		self::assertCount( 1, $candidates );
		self::assertSame( 23, $candidates[0]['id'] );
	}

	public function test_new_step_with_station_is_rejected(): void {
		$this->seedAssessment( 25, 'ege_computer' );

		$this->expectException( \InvalidArgumentException::class );
		$this->expectExceptionMessage( 'Экзамен-станцию нельзя добавить в урок' );

		$this->service->buildSteps( array( array( 'type' => 'assessment', 'payload' => array( 'ref' => 25 ) ) ), 'inf' );
	}

	public function test_existing_step_with_station_is_kept(): void {
		// Данные до запрета (dev): шаг, уже стоящий в уроке, не удаляется и не ломается при очередном сохранении.
		$this->seedAssessment( 26, 'oge_computer' );

		$steps = $this->service->buildSteps( array( array( 'type' => 'assessment', 'payload' => array( 'ref' => 26 ) ) ), 'inf', array( 26 ) );

		self::assertSame( 26, $steps[0]->payload['ref'] );
	}

	public function test_new_step_with_control_is_accepted(): void {
		$this->seedAssessment( 27, 'control' );

		$steps = $this->service->buildSteps( array( array( 'type' => 'assessment', 'payload' => array( 'ref' => 27 ) ) ), 'inf' );

		self::assertSame( 27, $steps[0]->payload['ref'] );
	}
	public function test_step_candidates_work(): void {
		fs_test_seed_post( array( 'ID' => 1, 'post_type' => 'inf_works', 'post_title' => 'ДЗ' ), array( 'fs_lms_meta' => array( 'work_type' => 'survey' ) ) );

		$candidates = $this->service->getStepCandidates( 'inf', 'work' );

		// Тип работы отдаётся для значка шага в конструкторе.
		self::assertSame( array( array( 'id' => 1, 'title' => 'ДЗ', 'work_type' => 'survey' ) ), $candidates );
	}

	public function test_step_candidates_task_source_subject_vs_bank(): void {
		fs_test_seed_post( array( 'ID' => 1, 'post_type' => 'inf_tasks', 'post_title' => 'Задача предмета' ) );
		// Банковская задача без метки предмета — source=subject её не подхватывает
		// (в отличие от source=bank, который видит весь банк без сужения).
		fs_test_seed_post( array( 'ID' => 2, 'post_type' => 'fs_lms_problems', 'post_title' => 'Задача банка (без метки)' ) );

		self::assertSame( array( 1 ), array_column( $this->service->getStepCandidates( 'inf', 'task', 'subject' ), 'id' ) );
		self::assertSame( array( 2 ), array_column( $this->service->getStepCandidates( 'inf', 'task', 'bank' ), 'id' ) );
	}

	/**
	 * Источник «публичные задачи» (кнопка «Выбрать из публичных задач» в шаге,
	 * работе и экзамене): только опубликованные задачи предмета. Черновики и
	 * банк — даже помеченный этим предметом — в список не идут: смысл источника
	 * в том, чтобы выбрать из каталога тренажёра, не просеивая всё остальное.
	 */
	public function test_step_candidates_task_source_public_returns_only_published_subject_tasks(): void {
		fs_test_seed_post( array( 'ID' => 1, 'post_type' => 'inf_tasks', 'post_title' => 'Опубликованная', 'post_status' => 'publish' ) );
		fs_test_seed_post( array( 'ID' => 2, 'post_type' => 'inf_tasks', 'post_title' => 'Черновик', 'post_status' => 'draft' ) );
		fs_test_seed_post(
			array( 'ID' => 3, 'post_type' => 'fs_lms_problems', 'post_title' => 'Банк, помечен предметом', 'post_status' => 'publish' ),
			array( \Inc\Enums\Wp\PostMetaName::BankTaskSubject->value => 'inf' )
		);

		$candidates = $this->service->getStepCandidates( 'inf', 'task', 'public' );

		self::assertSame( array( 1 ), array_column( $candidates, 'id' ) );
	}

	public function test_step_candidates_source_public_marks_origin_as_subject(): void {
		// Бейдж пикера и payload.source шага читают это поле: публичная задача
		// живёт в {key}_tasks, то есть для шага она «предметная», а не банковская.
		fs_test_seed_post( array( 'ID' => 1, 'post_type' => 'inf_tasks', 'post_title' => 'Задача', 'post_status' => 'publish' ) );

		$candidates = $this->service->getStepCandidates( 'inf', 'task', 'public' );

		self::assertSame( 'subject', $candidates[0]['source'] );
	}

	/**
	 * Задача может физически лежать в глобальном банке (fs_lms_problems), оставаясь
	 * «предметной» — привязку задаёт мета BankTaskSubject (страница банка задач,
	 * см. ProblemsController). Дефолтный дропдаун конструктора (source=subject)
	 * обязан подхватывать такие задачи, а не только {key}_tasks.
	 */
	public function test_step_candidates_task_source_subject_includes_subject_tagged_bank(): void {
		fs_test_seed_post( array( 'ID' => 1, 'post_type' => 'inf_tasks', 'post_title' => 'Задача предмета' ) );
		fs_test_seed_post(
			array( 'ID' => 2, 'post_type' => 'fs_lms_problems', 'post_title' => 'Банк, помечен предметом' ),
			array( \Inc\Enums\Wp\PostMetaName::BankTaskSubject->value => 'inf' )
		);
		fs_test_seed_post(
			array( 'ID' => 3, 'post_type' => 'fs_lms_problems', 'post_title' => 'Банк, другой предмет' ),
			array( \Inc\Enums\Wp\PostMetaName::BankTaskSubject->value => 'math' )
		);

		self::assertSame(
			array( 1, 2 ),
			array_column( $this->service->getStepCandidates( 'inf', 'task', 'subject' ), 'id' )
		);
	}

	public function test_step_candidates_task_all_merges_subject_and_bank(): void {
		fs_test_seed_post( array( 'ID' => 1, 'post_type' => 'inf_tasks', 'post_title' => 'Задача предмета' ) );
		fs_test_seed_post( array( 'ID' => 2, 'post_type' => 'fs_lms_problems', 'post_title' => 'Задача банка' ) );

		$all = $this->service->getStepCandidates( 'inf', 'task', 'all' );

		self::assertSame( array( 1, 2 ), array_column( $all, 'id' ) );
		self::assertSame( array( 'subject', 'bank' ), array_column( $all, 'source' ) );
	}

	public function test_step_candidates_unknown_kind_is_empty(): void {
		self::assertSame( array(), $this->service->getStepCandidates( 'inf', 'whatever' ) );
	}

	/**
	 * Задача C (.docs/Tasks.md): позиционный поиск (position задан) для
	 * ребёнка связки 19-21 отдаёт bundle_siblings — EGE-конструктор раскладывает
	 * номера 19/20/21 по позиционным слотам без ручного поиска каждого.
	 */
	public function test_step_candidates_task_with_position_exposes_bundle_siblings(): void {
		fs_test_seed_post(
			array( 'ID' => 100, 'post_type' => 'inf_tasks', 'post_title' => 'Связка' ),
			array( \Inc\Enums\Wp\PostMetaName::TaskBundleChildIds->value => array( 201, 202, 203 ) )
		);
		fs_test_seed_post(
			array( 'ID' => 201, 'post_type' => 'inf_tasks', 'post_title' => '№ 19. Связка' ),
			array( \Inc\Enums\Wp\PostMetaName::TaskBundleParentId->value => 100 )
		);
		fs_test_seed_post( array( 'ID' => 202, 'post_type' => 'inf_tasks', 'post_title' => '№ 20. Связка' ) );
		fs_test_seed_post( array( 'ID' => 203, 'post_type' => 'inf_tasks', 'post_title' => '№ 21. Связка' ) );

		$candidates = $this->service->getStepCandidates( 'inf', 'task', 'subject', '', '19' );
		$byId       = array();
		foreach ( $candidates as $c ) { $byId[ $c['id'] ] = $c; }

		self::assertArrayHasKey( 'bundle_siblings', $byId[201] );
		self::assertSame(
			array(
				'19' => array( 'id' => 201, 'title' => '№ 19. Связка' ),
				'20' => array( 'id' => 202, 'title' => '№ 20. Связка' ),
				'21' => array( 'id' => 203, 'title' => '№ 21. Связка' ),
			),
			$byId[201]['bundle_siblings']
		);
		self::assertArrayNotHasKey( 'bundle_siblings', $byId[202] );
	}

	public function test_step_candidates_lesson_kind(): void {
		fs_test_seed_post( array( 'ID' => 1, 'post_type' => 'inf_lessons', 'post_title' => 'Урок 1' ) );

		self::assertSame( array( array( 'id' => 1, 'title' => 'Урок 1' ) ), $this->service->getStepCandidates( 'inf', 'lesson' ) );
	}

	public function test_create_task_draft_makes_subject_task_draft(): void {
		$id   = $this->service->createTaskDraft( 'inf', 'Задача 1' );
		$post = get_post( $id );

		self::assertGreaterThan( 0, $id );
		self::assertSame( 'inf_tasks', $post->post_type );
		self::assertSame( 'draft', $post->post_status );
		self::assertSame( 'Задача 1', $post->post_title );
	}

	public function test_create_assessment_draft_uses_assessments_cpt(): void {
		$id = $this->service->createAssessmentDraft( 'inf', 'КР' );
		self::assertSame( 'inf_assessments', get_post( $id )->post_type );
	}

	public function test_create_article_draft_uses_articles_cpt(): void {
		$id = $this->service->createArticleDraft( 'inf', 'Статья' );
		self::assertSame( 'inf_articles', get_post( $id )->post_type );
	}
}
