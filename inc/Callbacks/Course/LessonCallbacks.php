<?php

declare( strict_types=1 );

namespace Inc\Callbacks\Course;

use Inc\Core\BaseController;
use Inc\DTO\Course\LessonDTO;
use Inc\Enums\Access\Capability;
use Inc\Enums\Subject\TemplateCategory;
use Inc\Enums\Wp\Nonce;
use Inc\Managers\Course\LessonManager;
use Inc\Services\Course\LessonAuthoringService;
use Inc\Services\Course\CourseMaterialAccessService;
use Inc\Services\Course\LessonVisibilityService;
use Inc\Shared\Traits\Authorizer;
use Inc\Shared\Traits\Sanitizer;

/**
 * Class LessonCallbacks
 *
 * Admin-AJAX обработчики для конструктора бакетов урока.
 *
 * @package Inc\Callbacks\Course
 */
class LessonCallbacks extends BaseController {

	use Authorizer;
	use Sanitizer;

	public function __construct(
		private readonly LessonAuthoringService  $authoringService,
		private readonly LessonManager           $lessonManager,
		private readonly LessonVisibilityService $visibilityService,
		private readonly CourseMaterialAccessService $materialAccess,
	) {
		parent::__construct();
	}

	/**
	 * Список кандидатов-работ для селектора урока.
	 * Params: subject_key, work_type (string), scope (mine|subject), search (string)
	 */
	public function ajaxGetLessonWorkCandidates(): void {
		$this->authorize( Nonce::AuthorLesson, Capability::AuthorLmsCourses );

		$subject_key = $this->requireKey( 'subject_key' );
		$this->requireStaffSubject( $subject_key );
		$work_type   = $this->sanitizeKey( 'work_type' );
		$scope       = $this->sanitizeKey( 'scope' );
		$search      = $this->sanitizeText( 'search' );

		if ( ! in_array( $scope, array( 'mine', 'subject' ), true ) ) {
			$scope = 'mine';
		}

		$this->success(
			$this->authoringService->getWorkCandidates( $subject_key, $work_type, $scope, $search, max( 1, $this->sanitizeInt( 'page' ) ) )
		);
	}

	/**
	 * Создаёт черновик урока из конструктора курса.
	 * Params: subject_key, title
	 */
	public function ajaxCreateLessonDraft(): void {
		$this->authorize( Nonce::AuthorLesson, Capability::AuthorLmsCourses );

		$subject_key = $this->requireKey( 'subject_key' );
		$this->requireStaffSubject( $subject_key );
		$title       = $this->sanitizeText( 'title' ) ?: 'Новый урок';

		$dto = LessonDTO::fromArray( array(
			'id'          => 0,
			'subject_key' => $subject_key,
			'topic'       => $title,
			'steps'       => array(),
			'author_id'   => get_current_user_id(),
			'status'      => 'draft',
		) );

		try {
			$lesson_id = $this->lessonManager->create( $subject_key, $dto );
			$this->success( array( 'id' => $lesson_id, 'title' => $title ) );
		} catch ( \Throwable $e ) {
			$this->error( 'Не удалось создать урок: ' . $e->getMessage() );
		}
	}

	/**
	 * Статьи предмета для ArticleRefField.
	 * Params: subject_key
	 */
	public function ajaxGetLessonArticles(): void {
		$this->authorize( Nonce::AuthorLesson, Capability::AuthorLmsCourses );

		$subject_key = $this->requireKey( 'subject_key' );
		$this->requireStaffSubject( $subject_key );
		$articles    = $this->authoringService->getArticles( $subject_key );

		$result = array();
		foreach ( $articles as $id => $title ) {
			$result[] = array( 'id' => $id, 'title' => $title );
		}

		$this->success( $result );
	}

	/**
	 * Кандидаты для шага-ссылки (модалка билдера).
	 * Params: subject_key, kind (work|task|assessment|article), source (subject|bank), search,
	 * position (опц.: номер позиции экзамена — конструктор ЕГЭ/ОГЭ)
	 */
	public function ajaxGetStepCandidates(): void {
		$this->authorize( Nonce::AuthorLesson, Capability::AuthorLmsCourses );

		$subject_key = $this->requireKey( 'subject_key' );
		$this->requireStaffSubject( $subject_key );
		$kind        = $this->sanitizeKey( 'kind' );
		$source      = $this->sanitizeKey( 'source' );
		$search      = $this->sanitizeText( 'search' );
		$position    = $this->sanitizeText( 'position' );

		$this->success( $this->authoringService->getStepCandidates( $subject_key, $kind, $source, $search, $position ) );
	}

	/**
	 * Черновик subject-задачи из билдера. Params: subject_key, title, category (question|code)
	 */
	public function ajaxCreateTaskDraft(): void {
		$this->authorize( Nonce::AuthorLesson, Capability::AuthorLmsCourses );

		$subject_key = $this->requireKey( 'subject_key' );
		$this->requireStaffSubject( $subject_key );
		$title       = $this->sanitizeText( 'title' ) ?: 'Новая задача';
		$categoryRaw = $this->sanitizeKey( 'category' );
		$category    = '' !== $categoryRaw ? TemplateCategory::fromValueOrDefault( $categoryRaw ) : null;
		$id          = $this->authoringService->createTaskDraft( $subject_key, $title, $category );

		$this->success( array( 'id' => $id, 'title' => $title ) );
	}

	/**
	 * Черновик контрольной из билдера. Params: subject_key, title
	 */
	public function ajaxCreateAssessmentDraft(): void {
		$this->authorize( Nonce::AuthorLesson, Capability::AuthorLmsCourses );

		$subject_key = $this->requireKey( 'subject_key' );
		$this->requireStaffSubject( $subject_key );
		$title       = $this->sanitizeText( 'title' ) ?: 'Новая контрольная';
		$id          = $this->authoringService->createAssessmentDraft( $subject_key, $title );

		$this->success( array( 'id' => $id, 'title' => $title ) );
	}

	/**
	 * Черновик статьи предмета (материал) из билдера. Params: subject_key, title
	 */
	public function ajaxCreateArticleDraft(): void {
		$this->authorize( Nonce::AuthorLesson, Capability::ManageLmsArticles );

		$subject_key = $this->requireKey( 'subject_key' );
		$this->requireStaffSubject( $subject_key );
		$title       = $this->sanitizeText( 'title' ) ?: 'Новый материал';
		$id          = $this->authoringService->createArticleDraft( $subject_key, $title );

		$this->success( array( 'id' => $id, 'title' => $title ) );
	}

	/**
	 * Сохраняет последовательность шагов урока (билдер).
	 * Params: lesson_id, subject_key, steps[]
	 */
	public function ajaxSaveLessonSteps(): void {
		$this->authorize( Nonce::AuthorLesson, Capability::AuthorLmsCourses );

		$lesson_id   = $this->requireInt( 'lesson_id' );
		$subject_key = $this->requireKey( 'subject_key' );
		$this->requireStaffSubject( $subject_key );
		$raw_steps   = $this->unslashArray( 'steps' );
		$raw_steps   = is_array( $raw_steps ) ? $raw_steps : array();

		$lesson = $this->lessonManager->get( $lesson_id );
		if ( ! $this->materialAccess->canEditLesson( $lesson_id, get_current_user_id() ) ) {
			$this->error( 'Урок недоступен для изменения.' );
			return;
		}
		if ( null === $lesson ) {
			$this->error( 'Урок не найден.' );
			return;
		}

		$expected = $this->hasParam( 'expected_steps_revision' ) ? $this->sanitizeText( 'expected_steps_revision' ) : null;
		if ( null !== $expected && ! hash_equals( $lesson->stepsRevision(), $expected ) ) {
			$this->error( 'Шаги урока изменились в другой вкладке. Обновите урок перед сохранением.' );
			return;
		}
		$sanitized = array_map( array( $this->authoringService, 'sanitizeStep' ), $raw_steps );
		// Предмет берём из самого урока (тип поста), а не из клиентского subject_key —
		// чтобы проверка принадлежности ref не опиралась на подделываемый ввод (Р0.7).
		try {
			$steps = $this->authoringService->buildSteps( $sanitized, $lesson->subjectKey, $lesson->assessmentIds() );
		} catch ( \InvalidArgumentException $e ) {
			$this->error( $e->getMessage() );
			return;
		}

		$existingRefs = array();
		foreach ( $lesson->steps as $step ) {
			if ( $step->type->isRef() ) {
				$existingRefs[ $step->type->value . ':' . (int) ( $step->payload['ref'] ?? 0 ) ] = true;
			}
		}
		foreach ( $steps as $step ) {
			$ref = (int) ( $step->payload['ref'] ?? 0 );
			if ( $ref > 0 && $step->type->isRef() && ! isset( $existingRefs[ $step->type->value . ':' . $ref ] )
				&& ! $this->materialAccess->canLinkMaterial( $ref, $lesson_id, get_current_user_id() ) ) {
				$this->error( 'Материал шага недоступен по ссылке. Выберите независимую копию из банка.' );
				return;
			}
		}

		if ( count( $steps ) > LessonAuthoringService::MAX_STEPS_PER_LESSON ) {
			$this->error( sprintf( 'В одном уроке не может быть больше %d шагов.', LessonAuthoringService::MAX_STEPS_PER_LESSON ) );
			return;
		}

		$dto = new LessonDTO(
			id        : $lesson_id,
			subjectKey: $lesson->subjectKey,
			topic     : $lesson->topic,
			steps     : $steps,
			authorId  : $lesson->authorId,
			status    : $lesson->status,
		);
		try {
			if ( $this->visibilityService->capturesRankingAssignments() ) {
				if ( ! $this->visibilityService->saveStepsWithHistory( $lesson_id, $dto, $lesson->stepsRevision() ) ) {
					$this->error( 'Не удалось сохранить шаги урока.' );
					return;
				}
			} else {
				if ( ! $this->lessonManager->saveSteps( $lesson_id, $dto, $lesson->stepsRevision() ) ) {
					$this->error( 'Не удалось сохранить шаги урока.' );
					return;
				}
				// Уже открытым для групп занятиям — доложить новые работы урока (copy-on-publish).
				$this->visibilityService->syncExtraWorksForOpenOccurrences( $lesson_id );
			}

		} catch ( \InvalidArgumentException $error ) {
			$this->error( $error->getMessage() );
			return;
		}
		$this->success( array( 'count' => count( $steps ), 'steps_revision' => $dto->stepsRevision() ) );
	}
}
