<?php

declare( strict_types=1 );

namespace Inc\Callbacks\Assessment;

use Inc\Core\BaseController;
use Inc\Enums\Access\Capability;
use Inc\Enums\Wp\Nonce;
use Inc\Managers\Assessment\AssessmentManager;
use Inc\Services\Assessment\EgeCompletenessChecker;
use Inc\Services\Assessment\TaskPreviewService;
use Inc\Services\Course\LessonAuthoringService;
use Inc\Services\Exam\ExamVariantGuard;
use Inc\Shared\Traits\Authorizer;
use Inc\Shared\Traits\Sanitizer;

/**
 * Class AssessmentAuthorCallbacks
 *
 * AJAX-обработчики конструктора контрольной (степ-лист заданий).
 *
 * @package Inc\Callbacks\Assessment
 */
class AssessmentAuthorCallbacks extends BaseController {

	use Authorizer;
	use Sanitizer;

	public function __construct(
		private readonly AssessmentManager      $assessmentManager,
		private readonly LessonAuthoringService $authoringService,
		private readonly EgeCompletenessChecker $completeness,
		private readonly TaskPreviewService     $taskPreview,
		private readonly ExamVariantGuard       $variantGuard,
		private readonly \Inc\Services\Exam\HybridExamVariant $hybridExam,
		private readonly \Inc\Services\Course\CourseMaterialAccessService $materialAccess,
		private readonly \Inc\Services\Exam\ExamVariantAuthoringService $variants,
	) {
		parent::__construct();
	}

	public function ajaxGetExamVariants(): void {
		$this->authorize( Nonce::AuthorAssessment, Capability::AuthorLmsCourses );
		$id = $this->sanitizeInt( 'assessment_id' );
		try {
			$this->success( $id > 0 ? $this->variants->detail( get_current_user_id(), $id ) : $this->variants->catalog( get_current_user_id(), $this->requireKey( 'subject_key' ) ) );
		} catch ( \DomainException $e ) {
			$this->error( $e->getMessage() );
		}
	}

	public function ajaxSaveExamVariant(): void {
		$this->authorize( Nonce::AuthorAssessment, Capability::AuthorLmsCourses );
		$id = $this->sanitizeInt( 'assessment_id' );
		$title = $this->requireText( 'title' );
		try {
			$this->success( $id > 0 ? $this->variants->save( get_current_user_id(), $id, $title, $this->sanitizeBool( 'publish' ) ) : $this->variants->create( get_current_user_id(), $this->requireKey( 'subject_key' ), $title, $this->requireKey( 'kind' ) ) );
		} catch ( \DomainException $e ) {
			$this->error( $e->getMessage() );
		}
	}

	/**
	 * AJAX-автосейв степ-листа контрольной: упорядоченные task_ids.
	 * Params: assessment_id, item_ids[]
	 */
	public function ajaxSaveAssessmentItems(): void {
		$this->authorize( Nonce::AuthorAssessment, Capability::AuthorLmsCourses );

		$assessment_id = $this->requireInt( 'assessment_id' );
		if ( ! $this->materialAccess->canEditMaterial( $assessment_id, get_current_user_id() ) ) {
			$this->error( 'Контрольная недоступна для изменения.' );
			return;
		}
		if ( $this->variantGuard->isAssessmentFrozen( $assessment_id ) ) {
			$this->error( $this->variantGuard->reason( $assessment_id ) );
			return;
		}
		$item_ids      = $this->sanitizeIntList( 'item_ids' );
		// Раскладка по позициям вместе с пустыми слотами (нули) — см. AssessmentManager::slotLayout().
		$slot_ids      = $this->sanitizeIntList( 'slot_ids' );

		$raw_points  = $this->unslashArray( 'task_points' );
		$task_points = array();
		foreach ( $raw_points as $task_id => $points ) {
			$tid = (int) $task_id;
			$pts = (float) $points;
			if ( $tid > 0 && $pts >= 0 ) {
				$task_points[ $tid ] = $pts;
			}
		}

		try {
			$assessment = $this->assessmentManager->get( $assessment_id );
			if ( null !== $assessment ) {
				$this->variants->assertExamItems( $assessment, $item_ids, get_current_user_id() );
			}
			foreach ( array_diff( $item_ids, $assessment?->taskIds ?? array() ) as $id ) {
				if ( ! $this->materialAccess->canLinkMaterial( (int) $id, $assessment_id, get_current_user_id() ) ) {
					$this->error( 'Задача недоступна по ссылке. Создайте копию.' );
					return;
				}
			}
			$numbers = null;
			if ( $assessment?->kind->isHybridExam() ) {
				$derived = $this->hybridExam->authoringWeights( $item_ids, $assessment->subjectKey, $assessment->kind, $slot_ids );
				$task_points = $derived['points'];
				$numbers = $derived['numbers'];
			}
			$saved = $this->assessmentManager->setItemIds( $assessment_id, $item_ids, $task_points, $numbers, $slot_ids );
		} catch ( \DomainException $error ) {
			$this->error( $error->getMessage() );
			return;
		} catch ( \Throwable $error ) {
			\Inc\Shared\PluginLogger::exception( 'AssessmentSnapshot', $error, array( 'assessment_id' => $assessment_id ), true );
			$this->error( 'Не удалось сохранить вариант и обновить снимки экзаменов. Повторите попытку.' );
			return;
		}
		if ( ! $saved ) {
			$this->error( 'Экзамен не найден.' );
			return;
		}

		$response = array( 'count' => count( $item_ids ) );

		// T16.10: для ЕГЭ/КЕГЭ возвращаем строгий вердикт полноты (D16.2) —
		// живой индикатор «заполнено X/N» и подсветка пропусков/дублей в конструкторе.
		$assessment = $this->assessmentManager->get( $assessment_id );
		if ( null !== $assessment && $assessment->kind->needsCompletenessCheck() ) {
			$result                   = $this->completeness->validate( $assessment, $assessment->subjectKey );
			$response['completeness'] = array(
				'isComplete'    => $result->isStrictlyComplete(),
				'expectedCount' => $result->expectedCount,
				'actualCount'   => $result->actualCount,
				'missing'       => $result->missing,
				'duplicated'    => $result->duplicated,
				'orphans'       => $result->orphans,
				'summary'       => $result->summary(),
			);
		}

		$this->success( $response );
	}

	/**
	 * Возвращает превью задачи для конструктора контрольной.
	 * Params: task_id, subject_key
	 */
	public function ajaxGetTaskPreview(): void {
		$this->authorize( Nonce::AuthorAssessment, Capability::AuthorLmsCourses );

		$task_id = $this->requireInt( 'task_id' );
		if ( ! $this->materialAccess->canReadMaterial( $task_id, get_current_user_id() ) ) {
			$this->error( 'Задача не найдена.' );
			return;
		}
		$data    = $this->taskPreview->getTaskPreview( $task_id );
		if ( null === $data ) {
			$this->error( 'Задача не найдена.' );
			return;
		}

		$this->success( $data );
	}

	/**
	 * Возвращает список задач работы или контрольной для отображения в степ-редакторе урока.
	 * Params: ref_id, ref_type (work|assessment)
	 */
	public function ajaxGetRefPreview(): void {
		$this->authorize( Nonce::AuthorAssessment, Capability::AuthorLmsCourses );

		$ref_id   = $this->requireInt( 'ref_id' );
		if ( ! $this->materialAccess->canReadMaterial( $ref_id, get_current_user_id() ) ) {
			$this->error( 'Не найдено.' );
			return;
		}
		$ref_type = $this->sanitizeKey( 'ref_type' );

		$data = $this->taskPreview->getRefPreview( $ref_id, $ref_type );
		if ( null === $data ) {
			$this->error( 'Не найдено.' );
			return;
		}

		$this->success( $data );
	}

	/**
	 * Создаёт приватную задачу в банке задач предмета (не видна студентам).
	 * Params: subject_key, title
	 */
	public function ajaxCreateAssessmentTaskDraft(): void {
		$this->authorize( Nonce::AuthorAssessment, Capability::AuthorLmsCourses );

		$subject_key = $this->requireKey( 'subject_key' );
		$this->requireStaffSubject( $subject_key );
		$title       = $this->sanitizeText( 'title' ) ?: 'Новая задача';
		$id          = $this->authoringService->createPrivateTaskDraft( $subject_key, $title );

		if ( $id > 0 ) {
			$this->success( array( 'id' => $id, 'title' => $title ) );
		} else {
			$this->error( 'Не удалось создать задачу.' );
		}
	}
}
