<?php

declare( strict_types=1 );

namespace Inc\Callbacks\Course;

use Inc\Core\BaseController;
use Inc\Enums\Course\ProgressStatus;
use Inc\Enums\Wp\Nonce;
use Inc\Enums\Wp\PostMetaName;
use Inc\Managers\Assessment\AssessmentManager;
use Inc\Managers\Course\WorkManager;
use Inc\Managers\Wp\PostManager;
use Inc\Services\Course\BatchCheckService;
use Inc\Services\Course\CoursePreviewAccessGuard;
use Inc\Services\Task\TaskCheckerRegistry;
use Inc\Services\Template\TemplateResolver;
use Inc\Shared\Traits\Sanitizer;

/**
 * Class PreviewSolveCallbacks
 *
 * Dry-run проверка ответов в предпросмотре курса (#5): преподаватель/методист/
 * автор прорешивает задания и работы, видит вердикт — но НИЧЕГО не сохраняется
 * (ни попыток, ни оценок, ни прогресса). Переиспользует те же чистые проверяющие,
 * что и штатная сдача (`TaskCheckerRegistry`, `BatchCheckService`), только не
 * пишет результат.
 *
 * Гейт — `CoursePreviewAccessGuard::canPreviewMaterial()`: полномочия на
 * конкретный материал, а не только роль. Доступ ученика не меняется.
 *
 * @package Inc\Callbacks\Course
 */
class PreviewSolveCallbacks extends BaseController {

	use Sanitizer;

	public function __construct(
		private readonly PostManager              $posts,
		private readonly TaskCheckerRegistry      $checkers,
		private readonly TemplateResolver         $resolver,
		private readonly BatchCheckService        $batchCheck,
		private readonly AssessmentManager        $assessments,
		private readonly CoursePreviewAccessGuard $access,
		private readonly WorkManager $works,
	) {
		parent::__construct();
	}

	/**
	 * Нонс + право прорешивать предпросмотр. Отдельный метод вместо `authorize()`:
	 * правило доступа выражается гуардом, а не одной капабилити (см. класс-док).
	 * Эндпоинты priv-only (`ajaxActions()` в `PreviewSolveController`, без nopriv).
	 */
	private function authorizePreviewSolve( string $kind ): int {
		Nonce::PreviewSolve->verify();
		$id = $this->requireInt( 'ref' );
		if ( ! $this->access->canPreviewMaterial( get_current_user_id(), $id, $kind ) ) {
			$this->error( 'У вас недостаточно прав' );
		}
		return $id;
	}

	/**
	 * Проверка одного задания без сохранения.
	 *
	 * POST: ref (task post id), answer (JSON-encoded mixed).
	 */
	public function ajaxPreviewCheckTask(): void {
		$taskId    = $this->authorizePreviewSolve( 'task' );
		$rawAnswer = $this->sanitizeAnswerText( 'answer' );

		$task = $this->posts->get( $taskId );
		if ( ! $task ) {
			$this->error( 'Задание не найдено.' );
			return;
		}

		$checker = $this->checkers->get( $this->resolver->resolveEnum( $task ) );
		if ( null === $checker ) {
			$this->error( 'Задание проверяется вручную и не поддерживает авто-проверку.' );
			return;
		}

		$taskMeta = $this->posts->getMeta( $taskId, PostMetaName::Meta->value );
		$answer   = json_decode( $rawAnswer, true ) ?? $rawAnswer;
		$result   = $checker->check( is_array( $taskMeta ) ? $taskMeta : array(), $answer );

		// Dry-run: без попыток/прогресса/эталона. Шаг остаётся «доступным», чтобы
		// плеер не блокировал повторные прогоны (сохранения всё равно нет).
		$this->success( array(
			'is_correct'     => $result->isCorrect,
			'score'          => $result->score,
			'max_score'      => $result->maxScore,
			'item_feedback'  => $result->itemFeedback,
			'attempt_number' => 1,
			'attempts_used'  => 0,
			'max_attempts'   => 0,
			'reveal_hint'    => false,
			'step_status'    => ProgressStatus::Available->value,
		) );
	}

	/**
	 * Проверка работы (набора заданий) без сохранения.
	 *
	 * POST: ref (work post id; состав и стоимость задач читаются на сервере), answers
	 * (JSON: {"taskId": answer, ...}).
	 */
	public function ajaxPreviewCheckWork(): void {
		$id = $this->authorizePreviewSolve( 'work' );

		$answers = json_decode( $this->sanitizeAnswerText( 'answers' ), true );
		if ( ! is_array( $answers ) ) {
			$this->error( 'Неверный формат ответов.' );
			return;
		}

		$work = $this->works->get( $id );
		if ( null === $work ) {
			$this->error( 'Работа не найдена.' );
			return;
		}
		$points = array();
		foreach ( array_keys( $answers ) as $taskId ) {
			if ( (int) $taskId <= 0 || (string) (int) $taskId !== (string) $taskId || ! in_array( (int) $taskId, $work->itemIds, true ) ) {
				$this->error( 'Задание не входит в состав работы.' );
				return;
			}
			$points[ (int) $taskId ] = $work->pointsForTask( (int) $taskId );
		}
		$result = $this->batchCheck->check( $answers, $points );

		$this->success( array(
			'status'       => 'preview',
			'status_label' => __( 'Предпросмотр', 'fs-lms' ),
			'correct'      => (int) $result->correctCount,
			'score'        => $result->weightedScore,
			'max_score'    => $result->maxWeightedScore,
			'tally'        => $result->weightedScore . '/' . $result->maxWeightedScore,
			'total'        => (int) $result->totalCount,
			'per_task'     => $result->perTask,
			'submitted_at' => null,
		) );
	}

	/**
	 * Проверка контрольной/экзамена (набора заданий) без сохранения.
	 *
	 * POST: ref (assessment post id), answers (JSON: {"taskId": answer, ...}).
	 * Веса заданий и вид контрольной берём из самой контрольной — клиенту не
	 * доверяем (ЕГЭ-композит и per-task-баллы считаются корректно).
	 */
	public function ajaxPreviewCheckAssessment(): void {
		$id = $this->authorizePreviewSolve( 'assessment' );

		$assessment = $this->assessments->get( $id );
		$answers    = json_decode( $this->sanitizeAnswerText( 'answers' ), true );
		if ( null === $assessment || ! is_array( $answers ) ) {
			$this->error( 'Экзамен не найден или ответы некорректны.' );
			return;
		}

		foreach ( array_keys( $answers ) as $taskId ) {
			if ( (int) $taskId <= 0 || (string) (int) $taskId !== (string) $taskId || ! in_array( (int) $taskId, $assessment->taskIds, true ) ) {
				$this->error( 'Задание не входит в состав контрольной.' );
				return;
			}
		}
		$result = $this->batchCheck->check( $answers, $assessment->taskPoints, $assessment->kind );

		$this->success( array(
			'status'       => 'preview',
			'status_label' => __( 'Предпросмотр', 'fs-lms' ),
			'correct'      => (int) $result->correctCount,
			'total'        => (int) $result->totalCount,
			'per_task'     => $result->perTask,
			'submitted_at' => null,
		) );
	}
}
