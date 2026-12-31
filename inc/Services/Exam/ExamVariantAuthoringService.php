<?php

declare( strict_types=1 );

namespace Inc\Services\Exam;

use Inc\DTO\Assessment\AssessmentDTO;
use Inc\Enums\Assessment\AssessmentKind;
use Inc\Enums\Wp\PostMetaName;
use Inc\Managers\Assessment\AssessmentManager;
use Inc\Managers\Wp\PostManager;
use Inc\Managers\Wp\TermManager;
use Inc\Services\Assessment\EgeCompletenessChecker;
use Inc\Services\Course\CourseAuthorAccessService;
use Inc\Services\Course\CourseMaterialAccessService;
use Inc\Services\Course\LessonAuthoringService;
use Inc\Services\Course\TeacherSubjectsService;
use Inc\Services\Subject\PostTypeResolver;

/** Редактирование самостоятельных экзаменационных вариантов в кабинете методиста. */
class ExamVariantAuthoringService {

	public function __construct(
		private readonly AssessmentManager $assessments,
		private readonly PostManager $posts,
		private readonly CourseAuthorAccessService $authors,
		private readonly CourseMaterialAccessService $materials,
		private readonly LessonAuthoringService $lessons,
		private readonly ExamFormatRegistry $formats,
		private readonly ExamVariantPolicy $policy,
		private readonly ExamVariantGuard $guard,
		private readonly EgeCompletenessChecker $completeness,
		private readonly TermManager $terms,
	) {}

	public function catalog( int $actor, string $subject ): array {
		$this->assertAuthor( $actor );
		if ( ! TeacherSubjectsService::allowsSubject( $actor, $subject ) || ! $this->formats->supportsSubject( $subject ) ) {
			throw new \DomainException( 'Предмет не имеет настроенного формата экзамена.' );
		}
		$rows = array();
		foreach ( $this->assessments->getBankBySubject( $subject ) as $assessment ) {
			if ( $assessment->kind->isExam() && $this->materials->canReadMaterial( $assessment->id, $actor ) ) {
				$rows[] = $this->summary( $assessment, $actor );
			}
		}
		return array( 'variants' => $rows, 'formats' => array_values( array_filter( $this->formats->optionsForSubject( $subject ), static fn ( array $format ): bool => AssessmentKind::tryFrom( $format['value'] )?->isExam() ?? false ) ) );
	}

	public function detail( int $actor, int $id ): array {
		$assessment = $this->requireVariant( $actor, $id );
		$slots = $this->assessments->slotLayout( $id ) ?: $assessment->taskIds;
		if ( $assessment->kind->isHybridExam() ) {
			$format = $this->formats->for( $assessment->kind, $assessment->subjectKey );
			if ( null !== $format && count( $slots ) < $format->unitCount ) {
				$slots = array_pad( $slots, $format->unitCount, 0 );
			}
		}
		$tasks = array();
		foreach ( $assessment->taskIds as $taskId ) {
			$post = $this->posts->get( $taskId );
			$number = (string) ( $assessment->taskNumbers[ $taskId ] ?? '' );
			if ( '' === $number && $post ) {
				$terms = $this->terms->getPostTerms( $taskId, PostTypeResolver::getTaskTaxonomy( $assessment->subjectKey ) );
				$term = reset( $terms );
				$number = (string) ( $term->name ?? $this->posts->getMeta( $taskId, PostMetaName::BankTaskNumber->value ) );
			}
			$tasks[] = array( 'id' => $taskId, 'title' => $post?->post_title ?? 'Задание #' . $taskId, 'points' => $assessment->taskPoints[ $taskId ] ?? 1, 'number' => $number );
		}
		$completeness = $assessment->kind->needsCompletenessCheck() ? $this->completeness->validate( $assessment, $assessment->subjectKey )->summary() : '';
		return $this->summary( $assessment, $actor ) + array( 'tasks' => $tasks, 'slots' => $slots, 'completeness' => $completeness, 'publish_error' => $this->policy->check( $id, $assessment->subjectKey, false ), 'preview_url' => (string) get_preview_post_link( $id ) );
	}

	/** Проверяет добавляемые в экзамен задания; обычный редактор контрольной сохраняет свой контракт. */
	public function assertExamItems( AssessmentDTO $assessment, array $ids, int $actor ): void {
		if ( ! $assessment->kind->isExam() ) {
			return;
		}
		$this->assertAuthor( $actor );
		foreach ( $ids as $id ) {
			$post = $this->posts->get( $id );
			if ( ! $post || ! $this->materials->canReadMaterial( $id, $actor )
				|| ( PostTypeResolver::tasks( $assessment->subjectKey ) !== $post->post_type
					&& ! PostTypeResolver::isProblemPostType( $post->post_type ) ) ) {
				throw new \DomainException( 'Задание недоступно для этого экзамена.' );
			}
		}
	}

	public function create( int $actor, string $subject, string $title, string $kind ): array {
		$this->assertAuthor( $actor );
		if ( ! TeacherSubjectsService::allowsSubject( $actor, $subject ) || ! $this->formats->supportsSubject( $subject ) || ! ( AssessmentKind::tryFrom( $kind )?->isExam() ?? false )
			|| ! in_array( $kind, array_column( $this->formats->optionsForSubject( $subject ), 'value' ), true ) || '' === $title ) {
			throw new \DomainException( 'Укажите название и формат экзамена этого предмета.' );
		}
		$id = $this->lessons->createAssessmentDraft( $subject, $title );
		if ( $id <= 0 ) {
			throw new \DomainException( 'Не удалось создать вариант.' );
		}
		$this->posts->updateMeta( $id, PostMetaName::Meta->value, array( 'kind' => $kind ) );
		return $this->detail( $actor, $id );
	}

	public function save( int $actor, int $id, string $title, bool $publish ): array {
		$assessment = $this->requireVariant( $actor, $id );
		if ( ! $this->materials->canEditMaterial( $id, $actor ) || $this->guard->isAssessmentFrozen( $id ) ) {
			throw new \DomainException( 'Вариант доступен только для чтения. Создайте копию.' );
		}
		if ( '' === $title ) {
			throw new \DomainException( 'Укажите название варианта.' );
		}
		if ( $publish ) {
			$reason = $this->policy->check( $id, $assessment->subjectKey, false );
			if ( null !== $reason ) {
				throw new \DomainException( $reason );
			}
		}
		if ( ! $this->posts->update( $id, array( 'post_title' => $title, 'post_status' => $publish ? 'publish' : $assessment->status ) ) ) {
			throw new \DomainException( 'Не удалось сохранить вариант.' );
		}
		$saved = $this->detail( $actor, $id );
		if ( $publish && 'publish' !== $saved['status'] ) {
			throw new \DomainException( 'Вариант не прошёл проверку публикации.' );
		}
		return $saved;
	}

	private function requireVariant( int $actor, int $id ): AssessmentDTO {
		$this->assertAuthor( $actor );
		$assessment = $this->assessments->get( $id );
		if ( null === $assessment || ! $assessment->kind->isExam() || ! $this->materials->canReadMaterial( $id, $actor ) ) {
			throw new \DomainException( 'Вариант недоступен.' );
		}
		return $assessment;
	}

	private function assertAuthor( int $actor ): void {
		if ( ! $this->authors->eligibleAuthor( $actor ) ) {
			throw new \DomainException( 'Создание вариантов доступно методисту.' );
		}
	}

	private function summary( AssessmentDTO $assessment, int $actor ): array {
		return array( 'id' => $assessment->id, 'title' => $assessment->title, 'status' => $assessment->status, 'kind' => $assessment->kind->value,
			'kind_label' => $assessment->kind->label(), 'subject_key' => $assessment->subjectKey,
			'editable' => $this->materials->canEditMaterial( $assessment->id, $actor ) && ! $this->guard->isAssessmentFrozen( $assessment->id ),
			'count' => count( $assessment->taskIds ), 'hybrid' => $assessment->kind->isHybridExam() );
	}
}
