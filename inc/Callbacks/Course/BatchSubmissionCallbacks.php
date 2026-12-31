<?php

declare( strict_types=1 );

namespace Inc\Callbacks\Course;

use Inc\Core\BaseController;
use Inc\DTO\Course\WorkTimingDTO;
use Inc\Enums\Access\Capability;
use Inc\Enums\Course\WorkType;
use Inc\Enums\Log\ErrorCode;
use Inc\Enums\Wp\Nonce;
use Inc\Managers\Course\WorkManager;
use Inc\Repositories\WPDBRepositories\GroupLessonRepository;
use Inc\Repositories\WPDBRepositories\PersonRepository;
use Inc\Repositories\WPDBRepositories\SubmissionRepository;
use Inc\Services\Course\ContinuationWorkProgressService;
use Inc\Services\Course\GroupAccessGuard;
use Inc\Services\Course\SubmissionService;
use Inc\Services\Course\WorkSolutionReveal;
use Inc\Services\Course\WorkTaskCheckService;
use Inc\Shared\CodedException;
use Inc\Shared\SafeHtml;
use Inc\Shared\Traits\Authorizer;
use Inc\Shared\Traits\AjaxResponse;
use Inc\Shared\Traits\Sanitizer;

/**
 * Class BatchSubmissionCallbacks
 *
 * AJAX-обработчики пакетной сдачи работы и ручной оценки свободных ответов (Этап 7).
 *
 * @package Inc\Callbacks\Course
 */
class BatchSubmissionCallbacks extends BaseController {

	use Authorizer;
	use AjaxResponse;
	use Sanitizer;

	public function __construct(
		private readonly SubmissionService     $submissionService,
		private readonly PersonRepository      $persons,
		private readonly SubmissionRepository  $submissionRepo,
		private readonly GroupLessonRepository $groupLessons,
		private readonly GroupAccessGuard      $guard,
		private readonly WorkManager           $works,
		private readonly WorkTaskCheckService  $taskChecks,
		private readonly WorkSolutionReveal    $solutionReveal,
		private readonly ContinuationWorkProgressService $continuations,
	) {
		parent::__construct();
	}

	/**
	 * Ученик сдаёт всю работу одной кнопкой.
	 *
	 * POST: group_lesson_id, work_id, answers (JSON: {"taskId": answer, ...}), security
	 */
	public function ajaxSubmitBatchWork(): void {
		Nonce::SubmitBatchWork->verify();

		$groupLessonId = $this->requireInt( 'group_lesson_id' );
		$workId        = $this->requireInt( 'work_id' );
		$answersRaw    = $this->sanitizeAnswerText( 'answers' );
		$timingRaw     = json_decode( $this->sanitizeText( 'timing' ), true );

		// Подробности для журнала «Ошибки»: по ним отказ находится без расспросов ученика.
		$logContext = array(
			'group_lesson_id' => $groupLessonId,
			'work_id'         => $workId,
		);

		$answers = json_decode( $answersRaw, true );
		if ( ! is_array( $answers ) ) {
			$this->fail( ErrorCode::WorkFormat, 'Неверный формат ответов.', $logContext );
			return;
		}

		$userId = get_current_user_id();
		$person = $this->persons->findByWpUserId( $userId );
		if ( ! $person ) {
			$this->fail( ErrorCode::WorkProfile, 'Профиль не найден.', $logContext );
			return;
		}

		// Работу сдаёт только ученик занятия: преподаватель открывает тот же урок
		// в teacher-режиме плеера, и его «Завершить работу» уходит в dry-run
		// (PreviewCheckWork) — но ручка обязана держаться и сама.
		$groupLesson = $this->groupLessons->find( $groupLessonId );
		if ( ! $groupLesson || ! $this->guard->isMemberEver( $groupLesson->groupId, $person->id ) ) {
			$this->fail( ErrorCode::WorkNotMember, 'Работу на этом занятии сдают только его ученики.', $logContext );
			return;
		}

		if ( WorkType::Practice === $this->works->get( $workId )?->workType ) {
			$this->fail( ErrorCode::WorkCheckKind, 'Практика теперь сдаётся по заданиям. Обновите страницу.', $logContext );
			return;
		}

		try {
			$aggregate = $this->submissionService->submitBatch(
				$person->id,
				$groupLessonId,
				$workId,
				$answers,
				timing: WorkTimingDTO::fromArray( is_array( $timingRaw ) ? $timingRaw : array() ),
				withUploads: true,
			);

			// T14.11: пооответные вердикты батч-проверки (агрегатная строка хранит
			// их JSON в answer_text) — плеер строит из них экран результатов.
			$perTask      = json_decode( (string) $aggregate->answerText, true );
			$perTask      = is_array( $perTask ) ? $perTask : array();
			$work         = $this->works->get( $workId );
			$attemptsUsed = $this->submissionService->workAttemptsUsed( $person->id, $groupLessonId, $workId );

			$taskResults = array();
			$continued = $this->submissionService->continuedWorkFacts( $person->id, $groupLessonId, $workId );
			foreach ( $continued['tasks'] ?? $this->submissionService->getSubmissionsForView( $person->id, $groupLessonId ) as $taskSubmission ) {
				if ( $taskSubmission->workId === $workId && null !== $taskSubmission->taskId ) {
					$taskResults[ $taskSubmission->taskId ] = array(
						'status'    => $taskSubmission->status->value,
						'answer'    => $taskSubmission->answerText,
						'files'     => $this->submissionService->answerFiles( $taskSubmission ),
						'score'     => $taskSubmission->score,
						'max_score' => $taskSubmission->maxScore,
						'feedback'  => null !== $taskSubmission->feedback ? SafeHtml::post( $taskSubmission->feedback ) : null,
					);
				}
			}
			$this->success(
				array(
				'submission_id' => $aggregate->id,
				'status'        => $aggregate->status->value,
				'status_label'  => $aggregate->status->label(),
					'correct'         => count( array_filter( $perTask, static fn( array $task ): bool => 'correct' === ( $task['verdict'] ?? '' ) ) ),
					'score'           => (float) ( $aggregate->score ?? 0 ),
					'max_score'       => (float) ( $aggregate->maxScore ?? 0 ),
					'total'           => count( $perTask ),
					'tally'           => ( $aggregate->score ?? 0 ) . '/' . ( $aggregate->maxScore ?? 0 ),
				'per_task'      => $perTask,
				'lesson_results' => $this->continuations->forSubmission( $groupLesson, $aggregate ),
					'task_results'    => $taskResults,
				// Решение вопросов опроса: после верного ответа или исчерпания попыток (иначе пусто).
				'solutions'     => null !== $work ? $this->solutionReveal->forStudent( $work, $perTask, $attemptsUsed ) : array(),
				'submitted_at'  => $aggregate->submittedAt,
				// Лимит сдач — настройка работы (0 = без ограничений): плеер обновляет
				// предупреждение и прячет «Пройти заново», не перезагружая урок.
				'attempts_used' => $attemptsUsed,
				'max_attempts'  => $work ? ( $this->submissionService->continuationAttemptLimit( $person->id, $groupLesson, $work ) ?? $work->maxAttempts ) : 0,
				// Засчитанные задания при пересдаче заблокированы (.docs/Tasks.md, п. 1).
				'locked_task_ids' => $this->submissionService->lockedTaskIds( $person->id, $groupLessonId, $workId ),
				)
			);
		} catch ( CodedException $e ) {
			$this->fail( $e->errorCode, $e->getMessage(), $logContext );
		} catch ( \InvalidArgumentException $e ) {
			$this->fail( ErrorCode::Ajax, $e->getMessage(), $logContext );
		}
	}

	/**
	 * Ученик проверяет один ответ кнопкой «Проверить ответ» — до сдачи работы.
	 * Эталона в ответе нет, только вердикт и счётчик проверок.
	 *
	 * POST: group_lesson_id, work_id, task_id, answer (JSON), security
	 */
	public function ajaxCheckWorkTask(): void {
		Nonce::SubmitBatchWork->verify();

		$groupLessonId = $this->requireInt( 'group_lesson_id' );
		$workId        = $this->requireInt( 'work_id' );
		$taskId        = $this->requireInt( 'task_id' );
		$rawAnswer     = $this->sanitizeAnswerText( 'answer' );

		$logContext = array(
			'group_lesson_id' => $groupLessonId,
			'work_id'         => $workId,
			'task_id'         => $taskId,
		);

		$person = $this->persons->findByWpUserId( get_current_user_id() );
		if ( ! $person ) {
			$this->fail( ErrorCode::WorkProfile, 'Профиль не найден.', $logContext );
			return;
		}

		// Как и сдача: проверять ответ может только ученик занятия — преподаватель
		// в teacher-режиме кнопки не видит, но ручка обязана держаться и сама.
		$groupLesson = $this->groupLessons->find( $groupLessonId );
		if ( ! $groupLesson || ! $this->guard->isMemberEver( $groupLesson->groupId, $person->id ) ) {
			$this->fail( ErrorCode::WorkNotMember, 'Ответы на этом занятии проверяют только его ученики.', $logContext );
			return;
		}

		if ( WorkType::Practice === $this->works->get( $workId )?->workType ) {
			$this->fail( ErrorCode::WorkCheckKind, 'Практика теперь сдаётся по заданиям. Обновите страницу.', $logContext );
			return;
		}

		try {
			$this->success(
				$this->taskChecks->check( $person->id, $groupLessonId, $workId, $taskId, json_decode( $rawAnswer, true ) ?? $rawAnswer )
			);
		} catch ( CodedException $e ) {
			$this->fail( $e->errorCode, $e->getMessage(), $logContext );
		}
	}

	/** Prepare old correct checks and return the current practice state. */
	public function ajaxPreparePractice(): void {
		$this->practiceRequest( false );
	}

	/** Submit one auto or manual task, never an entire practice. */
	public function ajaxSubmitPracticeTask(): void {
		$this->practiceRequest( true );
	}

	public function ajaxSavePracticeCode(): void {
		$this->practiceRequest( false, true );
	}

	private function practiceRequest( bool $submit, bool $saveCode = false ): void {
		Nonce::SubmitBatchWork->verify();
		$lesson = $this->requireInt( 'group_lesson_id' );
		$work = $this->requireInt( 'work_id' );
		$context = array( 'group_lesson_id' => $lesson, 'work_id' => $work );
		$person = $this->persons->findByWpUserId( get_current_user_id() );
		if ( ! $person ) {
			$this->fail( ErrorCode::WorkProfile, 'Профиль не найден.', $context );
			return;
		}
		$row = $this->groupLessons->find( $lesson );
		if ( ! $row || ! $this->guard->isMemberEver( $row->groupId, $person->id ) ) {
			$this->fail( ErrorCode::WorkNotMember, 'Работу на этом занятии сдают только его ученики.', $context );
			return;
		}
		try {
			if ( $saveCode ) {
				$task = $this->requireInt( 'task_id' );
				$context['task_id'] = $task;
				$code = json_decode( $this->sanitizeAnswerText( 'code' ), true );
				if ( ! is_string( $code ) ) {
					throw new CodedException( ErrorCode::WorkFormat, 'Неверный формат кода.' );
				}
				$this->success( $this->submissionService->savePracticeCode( $person->id, $lesson, $work, $task, $code, $this->requireText( 'revision' ) ) );
				return;
			}
			if ( $submit ) {
				$task = $this->requireInt( 'task_id' );
				$context['task_id'] = $task;
				$raw = $this->sanitizeAnswerText( 'answer' );
				$this->submissionService->submitPracticeTask( $person->id, $lesson, $work, $task, json_decode( $raw, true ) ?? $raw, (bool) $this->sanitizeInt( 'manual' ) );
			} else {
				$this->success( $this->submissionService->preparePracticePlayerState( $person->id, $lesson, $work ) );
				return;
			}
			$this->success( $this->submissionService->practicePlayerState( $person->id, $lesson, $work ) );
		} catch ( CodedException $e ) {
			$this->fail( $e->errorCode, $e->getMessage(), $context );
		} catch ( \InvalidArgumentException $e ) {
			$this->fail( ErrorCode::Ajax, $e->getMessage(), $context );
		} catch ( \RuntimeException $e ) {
			$this->fail( ErrorCode::Ajax, 'Не удалось сохранить или загрузить практику. Повторите действие.', $context );
		}
	}

	/**
	 * Преподаватель оценивает одно ручное задание («Развёрнутый ответ») в пакетной
	 * сдаче — поштучное оценивание submission-работы (D4, .docs/Tasks.md), та же
	 * проверка доступа, что у ajaxSaveGrade().
	 *
	 * POST: submission_id, score, feedback, security; `revoke_credit=1` — «Отменить зачёт» (score и feedback не читаются).
	 */
	public function ajaxGradeBatchTask(): void {
		$this->authorize( Nonce::GradeBatch, Capability::ManageLmsTeaching );

		$submissionId = $this->requireInt( 'submission_id' );
		$revokeCredit = (bool) $this->sanitizeInt( 'revoke_credit' );
		$score        = $revokeCredit ? 0.0 : $this->sanitizeFloat( 'score' );
		$feedback     = $revokeCredit ? '' : $this->sanitizeHtml( 'feedback' );

		$sub = $this->submissionRepo->find( $submissionId );
		if ( ! $sub ) {
			$this->error( 'Сдача не найдена.' );
			return;
		}

		$gl = $this->groupLessons->find( $sub->groupLessonId );
		if ( ! $gl || ! $this->guard->canWriteJournal( $gl->groupId, get_current_user_id(), $this->sanitizeBool( 'teacher_view' ) ) ) {
			$this->error( 'Нет доступа к этой группе.' );
			return;
		}

		$teacherUserId = get_current_user_id();
		$revision = WorkType::Practice === $sub->workType ? $this->sanitizeText( 'review_revision' ) : null;

		try {
			if ( $revokeCredit ) {
				// «Отменить зачёт»: задание возвращается к автоматической проверке.
				$this->submissionService->revokeBatchCredit( $submissionId, $teacherUserId, $revision );
			} else {
				$this->submissionService->gradeBatchTask( $submissionId, $score, $feedback, $teacherUserId, $revision );
			}
			$this->success( array( 'submission_id' => $submissionId ) );
		} catch ( \InvalidArgumentException $e ) {
			$this->error( $e->getMessage() );
		}
	}
}
