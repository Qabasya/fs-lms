<?php

declare( strict_types=1 );

namespace Inc\Services\Course;

use Inc\Shared\SafeHtml;
use Inc\DTO\Task\TaskCriteriaDTO;
use Inc\Enums\Subject\TaskTemplate;
use Inc\Enums\Course\AttemptSource;
use Inc\Enums\Course\SubmissionStatus;
use Inc\Enums\Course\WorkSourceType;
use Inc\Enums\Wp\PostMetaName;
use Inc\Managers\Assessment\AssessmentManager;
use Inc\Managers\Course\WorkManager;
use Inc\Managers\Wp\MediaManager;
use Inc\Managers\Wp\PostManager;
use Inc\Repositories\WPDBRepositories\AssessmentAnswerRepository;
use Inc\Repositories\WPDBRepositories\AssessmentAttemptRepository;
use Inc\Repositories\WPDBRepositories\GroupLessonRepository;
use Inc\Repositories\WPDBRepositories\StudentRecordRepository;
use Inc\Repositories\WPDBRepositories\SubmissionRepository;
use Inc\Repositories\WPDBRepositories\ExamParticipantRepository;
use Inc\Repositories\WPDBRepositories\ExamParticipationRepository;
use Inc\Repositories\WPDBRepositories\TaskAttemptRepository;
use Inc\Services\Assessment\ScoringUnits;
use Inc\Services\Exam\GuestParticipantMaterializer;
use Inc\Services\Task\CorrectAnswerResolver;
use Inc\Services\Task\TaskMetaService;
use Inc\Services\Task\TaskSolutionService;

/**
 * Class WorkDetailService
 *
 * Деталь работы для «Сводки по ученику» (Эпик 10 T10.9): по `source_type` из
 * GradebookEntryDTO собирает условия задач, ответ ученика, вердикт и баллы.
 *  - `submission` (source_id = id агрегатной строки сдачи) — «работа».
 *  - `attempt`    (source_id = id попытки ассессмента)      — экзамен.
 *
 * Правильные ответы НЕ отдаются (чекеры возвращают только вердикт; см.
 * страница экзамена отдаёт только whitelist полей) — показываем условие + ответ
 * ученика + вердикт/баллы.
 * `group_id` в результате — только для проверки доступа в колбэке (удаляется перед отдачей).
 *
 * @package Inc\Services\Course
 */
class WorkDetailService {

	/**
	 * WP filter: рубрика ручной проверки для задания станции «Компьютерный ОГЭ»
	 * (13/14/15/16) — единый балл + текст всех уровней, вместо покритерийной
	 * суммы (см. .docs/Tasks.md §3.4). Ядро не знает о модуле — тот же приём, что
	 * `AssessmentManager::STATION_SETTINGS_FILTER`.
	 *
	 *   apply_filters( self::OGE_RUBRIC_FILTER, null, $assessment, $taskId )
	 *
	 * @see \Inc\DTO\Assessment\AssessmentDTO $assessment
	 * @return array{max_points: int, html: string}|null
	 */
	public const OGE_RUBRIC_FILTER = 'fs_lms_oge_manual_rubric';

	/**
	 * WP filter: приводит сериализованный табличный ответ (№17/18/20/25/26/27
	 * «Компьютерного ЕГЭ» — станция кодирует несколько ячеек одной строкой,
	 * `|` разделяет столбцы, `\n` строки) к читаемому виду для экрана «Работы»
	 * учителя. Без фильтра здесь остаётся сырой вид с `|` — модуль сам решает,
	 * какие номера заданий табличные (ядро не знает о модулях), тот же приём,
	 * что `OGE_RUBRIC_FILTER`.
	 *
	 *   apply_filters( self::TABLE_ANSWER_FILTER, $answerText, $assessment, $taskId )
	 *
	 * @see \Inc\DTO\Assessment\AssessmentDTO $assessment
	 */
	public const TABLE_ANSWER_FILTER = 'fs_lms_kege_table_answer';

	public function __construct(
		private readonly SubmissionRepository        $submissions,
		private readonly WorkManager                 $works,
		private readonly PostManager                 $posts,
		private readonly GroupLessonRepository       $groupLessons,
		private readonly AssessmentAttemptRepository $attempts,
		private readonly AssessmentAnswerRepository  $answers,
		private readonly AssessmentManager           $assessments,
		private readonly CorrectAnswerResolver       $correctAnswers,
		private readonly MediaManager                $media,
		private readonly TaskMetaService             $taskMeta,
		private readonly TaskAttemptRepository       $taskAttempts,
		private readonly StudentRecordRepository     $studentRecords,
		private readonly TaskSolutionService         $solutions,
		private readonly ScoringUnits                $scoringUnits,
		private readonly ExamParticipationRepository $examParticipations,
		private readonly ExamParticipantRepository   $examParticipants,
		private readonly GuestParticipantMaterializer $guestData,
		private readonly StepContentRenderer         $stepContent,
		private readonly ?\Inc\Services\Exam\HybridExamReviewService $hybridReview = null,
		private readonly ?WorkProgressService $workProgress = null,
	) {}

	/**
	 * @param bool $collapseCommon Общее (типовое) условие заданий сворачивается: экран проверки преподавателя
	 *                             не должен прокручивать его в каждом задании; ученику и гостю оно показывается целиком.
	 *
	 * @return array<string,mixed>|null  null, если работа не найдена / тип неизвестен
	 */
	public function forWork( string $sourceType, int $sourceId, bool $collapseCommon = false ): ?array {
		return match ( WorkSourceType::fromValueOrNull( $sourceType ) ) {
			WorkSourceType::Submission => $this->fromSubmission( $sourceId, $collapseCommon ),
			WorkSourceType::Attempt    => $this->fromAttempt( $sourceId, $collapseCommon ),
			default                    => null,
		};
	}

	/**
	 * История всех попыток сдачи работы (submission), сгруппированных по
	 * раунду сдачи. `SubmissionService::submitBatch()` перезаписывает текущую
	 * строку `fs_lms_submissions` при пересдаче («Пройти заново»), но КАЖДАЯ
	 * сдача пишет отдельные строки в `fs_lms_task_attempts` с общим для всех
	 * задач работы `attemptNumber` (см. `SubmissionService::recordWorkAttempt()`)
	 * — этот номер и есть «раунд», по нему группируем историю без изменения
	 * модели данных.
	 *
	 * Экзамены (WorkSourceType::Attempt) сюда не относятся — у `fs_lms_assessment_attempts`
	 * каждая попытка и так отдельная запись, история видна без этого метода.
	 *
	 * @param int $submissionId ID агрегатной строки сдачи (fs_lms_submissions)
	 *
	 * @return array<int, array{
	 *   round: int,
	 *   submitted_at: string,
	 *   duration_sec: ?int,
	 *   is_current: bool,
	 *   tasks: array<int, array{n:int, condition:string, answer:?string, code:?string, correct:?string, solution:?array, verdict:string, score:?float, max_score:?float, answered_at:?string, answer_first_sec:?int, answer_last_sec:?int}>
	 * }>|null null, если сдача не найдена
	 */
	public function attemptHistory( int $submissionId ): ?array {
		$sub = $this->submissions->find( $submissionId );
		if ( ! $sub ) {
			return null;
		}

		// Новая практика загружает историю по заданию и не строит копии целой работы.
		if ( null !== $sub->taskwisePracticeVerdicts() ) {
			return array();
		}

		$attempts = $this->taskAttempts->listByStep(
			$sub->studentPersonId,
			$sub->groupLessonId,
			AttemptSource::workStepKey( $sub->workId )
		);
		if ( empty( $attempts ) ) {
			return array();
		}

		$rounds = array();
		foreach ( $attempts as $attempt ) {
			$rounds[ $attempt->attemptNumber ][] = $attempt;
		}
		ksort( $rounds );
		$maxRound = max( array_keys( $rounds ) );

		$work    = $this->works->get( $sub->workId );
		$itemIds = $work?->itemIds ? array_map( 'intval', $work->itemIds ) : array();

		// Засчитанное задание при пересдаче не перепроверяется, и в позднем раунде
		// его попытки нет — показываем последнюю прежнюю (ответ в силе и сейчас).
		$lastByTask = array();

		$result = array();
		foreach ( $rounds as $round => $roundAttempts ) {
			$byTask = $lastByTask;
			foreach ( $roundAttempts as $a ) {
				$byTask[ $a->taskId ] = $a;
			}
			$lastByTask = $byTask;

			$orderedTaskIds = $itemIds ?: array_keys( $byTask );
			$submittedAt    = $roundAttempts[0]->createdAt;
			// Замер пишется одинаковым во все строки раунда; у сдач до замера — null.
			$durationSec    = $roundAttempts[0]->durationSec;
			$tasks          = array();
			$n              = 0;

			foreach ( $orderedTaskIds as $taskId ) {
				$a = $byTask[ $taskId ] ?? null;
				if ( ! $a ) {
					continue;
				}
				if ( $a->createdAt > $submittedAt ) {
					$submittedAt = $a->createdAt;
				}

				[ $answer, $code ] = $this->splitAttemptAnswer( $taskId, $a->answer );

				$tasks[] = array(
					'n'         => ++$n,
					'condition' => $this->condition( $taskId, true ),
					'task_files' => $this->taskFiles( $taskId ),
					'answer'    => $answer,
					'code'      => $code,
					// Эталон нужен и в прошлых раундах (Tasks.md, п. 1): read-only
					// снимок (`historyTaskBlock()`) показывает его по тому же
					// правилу, что и текущая сдача — только у нерешённой задачи.
					'correct'   => $this->correctAnswers->resolve( $taskId ),
					'solution'  => $this->reviewSolution( $taskId ),
					'verdict'   => true === $a->isCorrect
						? 'correct'
						: ( false === $a->isCorrect
							? ( $this->correctAnswers->isEmptyStudentAnswer( $a->answer ) ? 'unanswered' : 'incorrect' )
							: 'pending' ),
					'score'     => $a->score,
					'max_score' => $a->maxScore,
					'answered_at' => $a->answeredAt,
					'answer_first_sec' => $a->firstAnswerSec,
					'answer_last_sec'  => $a->lastAnswerSec,
				);
			}

			$result[] = array(
				'round'        => $round,
				'submitted_at' => $submittedAt,
				'duration_sec' => $durationSec,
				'is_current'   => $round === $maxRound,
				'tasks'        => $tasks,
			);
		}

		return $result;
	}

	/** История отправленных ответов практики. Текущая оценка преподавателя остаётся в детали задания. */
	public function practiceAttemptHistory( int $submissionId, int $taskId, int $page ): ?array {
		$sub = $this->submissions->find( $submissionId );
		$snapshot = $sub?->taskwisePracticeVerdicts();
		if ( null === $snapshot || ! isset( $snapshot[ $taskId ] ) ) {
			return null;
		}

		$pageSize = 20;
		$row = $this->groupLessons->find( $sub->groupLessonId );
		$lessonIds = $row ? $this->workProgress?->lessonIds( $row, $sub->studentPersonId, $sub->workId ) : null;
		$lessonIds = array_values( array_unique( array_merge( array( $sub->groupLessonId ), $lessonIds ?? array() ) ) );
		$total = $this->taskAttempts->countPracticeHistory( $sub->studentPersonId, $lessonIds, $sub->workId, $taskId );
		$pages = max( 1, (int) ceil( $total / $pageSize ) );
		$page = max( 1, min( $page, $pages ) );
		$offset = ( $page - 1 ) * $pageSize;
		$attempts = $this->taskAttempts->listPracticeHistoryPage( $sub->studentPersonId, $lessonIds, $sub->workId, $taskId, $pageSize, $offset );
		$template = $this->taskTemplate( $taskId );
		$result = array();
		$currentFileIds = array();
		foreach ( $attempts as $index => $attempt ) {
			[ $answer, $code ] = $this->splitAttemptAnswer( $taskId, $attempt->answer );
			$files = array();
			$fileUnavailable = false;
			$fileId = $attempt->itemFeedback['practice_file_id'] ?? null;
			$rawFiles = is_array( $attempt->answer ) ? ( $attempt->answer['files'] ?? null ) : null;
			$preliminary = true === ( $attempt->itemFeedback['legacy_precheck'] ?? false );
			if ( ! $preliminary && ( null !== $fileId || ( $template->isFileOnlyAnswer() && is_array( $rawFiles ) ) ) ) {
				$answer = null;
				// For legacy records only trust a file that is also the current
				// server-side attachment for this exact student, work and task.
				if ( null === $fileId ) {
					if ( ! array_key_exists( $attempt->groupLessonId, $currentFileIds ) ) {
						$currentFileIds[ $attempt->groupLessonId ] = $this->submissions->findForWork( $sub->studentPersonId, $attempt->groupLessonId, $sub->workId, $taskId )?->attachmentId;
					}
					$currentFileId = $currentFileIds[ $attempt->groupLessonId ];
					if ( null !== $currentFileId && in_array( $currentFileId, $rawFiles, true ) ) {
						$fileId = $currentFileId;
					}
				}
				if ( is_int( $fileId ) && $fileId > 0 && ( $file = $this->media->describe( $fileId ) ) ) {
					$files[] = $file;
				} else {
					$fileUnavailable = true;
				}
			}

			$result[] = array(
				'number' => $total - $offset - $index,
				'submitted_at' => get_date_from_gmt( $attempt->createdAt ),
				'answer' => $answer,
				'code' => $code,
				'files' => $files,
				'file_unavailable' => $fileUnavailable,
				'preliminary' => $preliminary,
				'verdict' => match ( $attempt->isCorrect ) {
					true => 'correct',
					false => ! $preliminary && $template->needsManualReview() ? 'pending' : 'incorrect',
					null => 'pending',
				},
				// Историческая запись отражает результат проверки в момент отправки.
				'score' => $template->needsManualReview() ? null : $attempt->score,
				'max_score' => $attempt->maxScore,
			);
		}
		return array( 'attempts' => $result, 'page' => $page, 'pages' => $pages, 'total' => $total );
	}

	/**
	 * Разбирает декодированный ответ попытки (уже `mixed` из `TaskAttemptDTO`) на
	 * текст + необязательный код — та же логика, что {@see parseCodeAnswer()},
	 * только источник не JSON-строка `answer_text`, а уже декодированное значение
	 * из `fs_lms_task_attempts`.
	 *
	 * @param int   $taskId    ID задания
	 * @param mixed $rawAnswer Декодированный ответ попытки (строка/массив/null)
	 *
	 * @return array{0: string|null, 1: string|null} [answer, code]
	 */
	private function splitAttemptAnswer( int $taskId, mixed $rawAnswer ): array {
		if ( is_string( $rawAnswer ) ) {
			return array( $rawAnswer, null );
		}

		if ( ! is_array( $rawAnswer ) ) {
			return array( null, null );
		}

		if ( $this->taskTemplate( $taskId )->hasCodeField() && array_key_exists( 'text', $rawAnswer ) ) {
			$code = isset( $rawAnswer['code'] ) && '' !== $rawAnswer['code'] ? (string) $rawAnswer['code'] : null;

			return array( (string) $rawAnswer['text'], $code );
		}

		// Структурный ответ (сопоставление/сортировка/пропуски/выбор) — тот же
		// человекочитаемый вид, что и на основном экране проверки (Tasks.md, п. 5),
		// иначе в истории попыток вместо ответа стоял прочерк.
		return array( $this->correctAnswers->formatStudentAnswer( $taskId, (string) wp_json_encode( $rawAnswer ) ), null );
	}

	private function fromSubmission( int $submissionId, bool $collapseCommon = false ): ?array {
		$sub = $this->submissions->find( $submissionId );
		if ( ! $sub ) {
			return null;
		}
		$work    = $this->works->get( $sub->workId );
		$perTask = $this->decode( $sub->answerText );
		$taskwisePractice = null !== $sub->taskwisePracticeVerdicts();

		// Per-task строки сдачи (task_id NOT NULL) — источник ответа ученика И, для
		// ручных заданий, авторитетного вердикта/балла ПОСЛЕ оценки (D4, .docs/Tasks.md):
		// `SubmissionService::gradeBatchTask()` пишет score/status в саму эту строку,
		// не трогая JSON-снапшот агрегата ($perTask выше) — он остаётся авто-проверкой
		// на момент сдачи и достоверен только для авто-проверяемых заданий.
		$rowsByTask = array();
		foreach ( $this->submissions->listPerTaskByStudentWorkLesson( $sub->studentPersonId, $sub->groupLessonId, $sub->workId ) as $row ) {
			if ( null !== $row->taskId ) {
				$rowsByTask[ $row->taskId ] = $row;
			}
		}

		if ( $taskwisePractice && $this->workProgress ) {
			$lesson = $this->groupLessons->find( $sub->groupLessonId );
			$ids = $lesson ? $this->workProgress->lessonIds( $lesson, $sub->studentPersonId, $sub->workId ) : array();
			if ( count( $ids ) > 1 ) {
				$rowsByTask = $this->workProgress->facts( $ids, $sub->studentPersonId, $sub->workId )['tasks'];
			}
		}

		$answeredAt = $taskwisePractice
			? array_map( static fn( $row ) => array( 'at' => $row->submittedAt ), $rowsByTask )
			: $this->lastAnsweredAt( $sub->studentPersonId, $sub->groupLessonId, $sub->workId );

		$itemIds  = $work?->itemIds ?: array_map( 'intval', array_keys( $perTask ) );
		$tasks    = array();
		$n        = 0;
		$hasGradableTask = false;
		foreach ( $itemIds as $taskId ) {
			$taskId   = (int) $taskId;
			$pt       = $perTask[ $taskId ] ?? array();
			$row      = $rowsByTask[ $taskId ] ?? null;
			$template = $this->taskTemplate( $taskId );
			$gradable = $template->needsManualReview() || null !== $row?->attachmentId;
			if ( $gradable ) {
				$hasGradableTask = true;
			}

			// Задания с кодом (Code/FileCode) хранят ответ JSON {"text","code"} —
			// разбираем на текст (участвует в вердикте/сверке) и код (только для показа).
			$rawAnswer = (string) ( $row->answerText ?? '' );
			$answer    = $rawAnswer;
			$code      = null;
			$files     = array();
			if ( $template->hasCodeField() ) {
				$parsedCode = $this->parseCodeAnswer( $rawAnswer );
				$answer     = $parsedCode['text'];
				$code       = $parsedCode['code'];
			} elseif ( null !== $row?->attachmentId ) {
				$file = $this->media->describe( $row->attachmentId );
				$files = null === $file ? array() : array( $file );
			}

			// Структурные шаблоны (choice/matching/ordering/fill/triple) хранят ответ
			// JSON-ом — приводим к человекочитаемому виду, иначе учитель видит сырое
			// `[{"left":…,"right":…}]` вместо ответа (Tasks.md, п. 5).
			$readable = $this->correctAnswers->formatStudentAnswer( $taskId, $rawAnswer );
			if ( null !== $readable && ! $template->isFileOnlyAnswer() ) {
				$answer = $readable;
			}

			// Ручное задание (file_answer_task) с уже начатой/законченной проверкой —
			// per-task строка авторитетнее авто-снапшота агрегата (см. докблок выше).
			if ( $gradable && $row ) {
				$verdict = SubmissionStatus::PendingReview === $row->status
					? 'pending'
					: $this->verdictFor( ( $row->score ?? 0.0 ) >= ( $row->maxScore ?? 1.0 ), $row->score, $row->maxScore ?? 1.0, false );
				if ( ! $taskwisePractice && $template->isCodeOnlyAnswer() && null === $row->gradedByUserId ) {
					$verdict = '' === trim( (string) $code ) ? 'unanswered' : 'incorrect';
				}
				if ( $template->isFileOnlyAnswer() && '' === $answer && array() === $files && null === $row->gradedByUserId ) {
					$verdict = 'unanswered';
				}
				if ( $taskwisePractice && SubmissionStatus::Returned === $row->status ) {
					$verdict = 'returned';
				}
				$tasks[] = array(
					'n'                  => ++$n,
					'task_id'            => $taskId,
					'condition'          => $this->condition( $taskId, $collapseCommon ),
					'task_files'          => $this->taskFiles( $taskId ),
					'answer'             => $answer,
					'files'              => $files,
					'code'               => $code,
					'correct'            => $this->correctAnswers->resolve( $taskId ),
					'solution'           => $this->reviewSolution( $taskId ),
					'verdict'            => $verdict,
					'score'              => $row->score,
					'max_score'          => $row->maxScore,
					'feedback'           => $row->feedback,
					'gradable'           => true,
					'robo'               => $template->isCodeOnlyAnswer(),
					'task_submission_id' => $row->id,
					'review_revision' => $taskwisePractice ? $row->reviewRevision() : null,
					'manually_graded'    => null !== $row->gradedByUserId && ( ! $taskwisePractice || SubmissionStatus::Graded === $row->status ),
					'accepted' => $taskwisePractice && (bool) ( $pt['accepted'] ?? false ),
					'can_return' => $taskwisePractice && SubmissionStatus::PendingReview === $row->status,
					'answered_at'        => $answeredAt[ $taskId ]['at'] ?? null,
					'answer_first_sec'   => $answeredAt[ $taskId ]['first'] ?? null,
					'answer_last_sec'    => $answeredAt[ $taskId ]['last'] ?? null,
				);
				continue;
			}

			// Балл автопроверенной задачи мог быть выставлен преподавателем вручную
			// (Tasks.md, п. 6). Отдельной колонки для этого не нужно: авто-проверка
			// при сдаче `graded_by_user_id` не пишет (`SubmissionService::submitBatch()`),
			// значит непустое значение — след ручного вмешательства. Такая строка
			// авторитетнее авто-снапшота агрегата: тот пишется один раз при сдаче,
			// и у сдач, сделанных до появления синхронизации снимка, зачёт в нём не
			// отражён вовсе.
			$manuallyGraded = null !== $row?->gradedByUserId;
			$verdict        = (string) ( $pt['verdict'] ?? 'pending' );
			$score          = isset( $pt['score'] ) ? (float) $pt['score'] : null;
			$maxScore       = isset( $pt['maxScore'] ) ? (float) $pt['maxScore'] : null;
			if ( $manuallyGraded && $row ) {
				$score    = $row->score;
				$maxScore = $row->maxScore ?? $maxScore;
				$verdict  = $this->verdictFor( ( $row->score ?? 0.0 ) >= ( $row->maxScore ?? 1.0 ), $row->score, $row->maxScore ?? 1.0, false );
			}
			// Ответа на задание не было вовсе — «Нерешено», а не «Неверно» (оценку преподавателя не трогаем).
			if ( 'incorrect' === $verdict && ! $manuallyGraded && $this->correctAnswers->isEmptyStudentAnswer( $rawAnswer ) ) {
				$verdict = 'unanswered';
			}

			if ( $template->isCodeOnlyAnswer() && ! $manuallyGraded && ! $taskwisePractice ) {
				$verdict = '' === trim( (string) $code ) ? 'unanswered' : 'incorrect';
			}

			$tasks[] = array(
				'n'                  => ++$n,
				'task_id'            => $taskId,
				'condition'          => $this->condition( $taskId, $collapseCommon ),
				'task_files'          => $this->taskFiles( $taskId ),
				'answer'             => $answer,
				'code'               => $code,
				'correct'            => $this->correctAnswers->resolve( $taskId ),
				'solution'           => $this->reviewSolution( $taskId ),
				'verdict'            => $verdict,
				'score'              => $score,
				'max_score'          => $maxScore,
				'feedback'           => $manuallyGraded ? $row?->feedback : null,
				'gradable'           => $gradable,
				'task_submission_id' => $row?->id,
				'review_revision' => $taskwisePractice ? $row?->reviewRevision() : null,
				'accepted' => $taskwisePractice && (bool) ( $pt['accepted'] ?? false ),
				'can_return' => $taskwisePractice && $gradable && SubmissionStatus::PendingReview === $row?->status,
				'manually_graded'    => $manuallyGraded,
				'answered_at'        => $answeredAt[ $taskId ]['at'] ?? null,
					'answer_first_sec'   => $answeredAt[ $taskId ]['first'] ?? null,
					'answer_last_sec'    => $answeredAt[ $taskId ]['last'] ?? null,
				// Верно после ошибки в проверке кнопкой до сдачи (жёлтая отметка).
				'corrected'          => 'correct' === $verdict && ! $manuallyGraded && ! empty( $pt['corrected'] ),
			);
		}

		// Фолбэк: свободный ответ (не разложен по задачам) — единый блок, старая
		// цельная форма оценивания (см. `gradable` ниже) остаётся для этого случая.
		if ( empty( $tasks ) && null !== $sub->answerText && '' !== $sub->answerText ) {
			$tasks[] = array(
				'n'         => 1,
				'condition' => $work?->instructions ? SafeHtml::post( $work->instructions ) : '',
				'answer'    => (string) $sub->answerText,
				'correct'   => null,
				'verdict'   => 'pending',
				'score'     => $sub->score,
				'max_score' => $sub->maxScore,
				'feedback'  => null,
				'gradable'  => false,
				'task_submission_id' => null,
			);
		}

		// Решено (D): submission-работы с разбором по заданиям оцениваются поштучно,
		// как экзамены — единая форма «Сохранить оценку» под всей сдачей нужна только
		// фолбэку выше (свободный ответ без разбора на задачи).
		$wholeSubmissionGradable = ! $hasGradableTask && empty( $work?->itemIds );

		// T13.1: вложение ученика (фото/файл решения) — форма одиночной сдачи уже
		// принимает файл (SubmissionService::submit → MediaManager::uploadFromRequest),
		// но деталь работы его раньше не отдавала — учитель не мог его увидеть.
		$attachmentUrl  = null;
		$attachmentMime = null;
		if ( $sub->attachmentId ) {
			$attachmentUrl  = $this->media->url( $sub->attachmentId );
			$attachmentMime = get_post_mime_type( $sub->attachmentId ) ?: null;
		}

		$groupId = $this->groupLessons->find( $sub->groupLessonId )?->groupId ?? 0;

		return array(
			'kind'            => 'work',
			'title'           => $work?->title ?? 'Работа',
			// Лимит сдач работы (0 — без ограничений) — счётчик попыток на экране проверки.
			'max_attempts'    => $taskwisePractice ? 0 : ( $work?->maxAttempts ?? 0 ),
			'taskwise_practice' => $taskwisePractice,
			'status'          => $sub->status->value,
			'score'           => $sub->score,
			'max_score'       => $sub->maxScore,
			'feedback'        => $sub->feedback,
			'gradable'        => $wholeSubmissionGradable,
			'submission_id'   => $sub->id,
			'tasks'           => $tasks,
			'submitted_at'    => $sub->submittedAt,
			'duration_sec'    => $sub->durationSec,
			// T12.2 (D13): дедлайн работы (снимок на момент сдачи) + постоянная метка «Просрочено».
			'due_at'          => $sub->dueAt,
			'is_late'         => $sub->isLate(),
			'attachment_url'  => $attachmentUrl,
			'attachment_mime' => $attachmentMime,
			'group_id'        => $groupId,
			'student_name'    => $this->studentName( $sub->studentPersonId, $groupId ),
		);
	}

	private function fromAttempt( int $attemptId, bool $collapseCommon = false ): ?array {
		$attempt = $this->attempts->find( $attemptId );
		if ( ! $attempt ) {
			return null;
		}
		$assessment = $this->assessments->get( $attempt->assessmentId );

		$snapshot = $this->hybridReview?->snapshot( $attempt );
		if ( null === $snapshot && $assessment?->kind->isHybridExam() ) {
			return null;
		}

		$rows = null !== $snapshot ? array() : $this->answers->listByAttempt( $attemptId );

		// ID заданий приходят из таблицы ответов и состава работы, не из WP_Query — прогреваем
		// мета-кэш одним запросом (в цикле по два чтения меты на задание).
		$this->posts->primeMetaCache( array_merge(
			array_map( static fn( $a ) => $a->taskId, $rows ),
			array_map( 'intval', $assessment?->taskIds ?? array() )
		) );

		// Строки ответов идут в порядке вставки (когда ученик отвечал), а не в
		// порядке позиций экзамена — «Задача 1» рендерилась бы тем заданием,
		// которое сохранилось первым (нередко №25/№27, набранные не по порядку).
		// Идём по составу работы — как KegeResultSheetService::assemble() для листа
		// результатов; задание, на которое ответа нет вовсе (ученик не открывал),
		// остаётся в списке без строки ответа.
		$byTaskId = array();
		foreach ( $rows as $ans ) {
			$byTaskId[ $ans->taskId ] = $ans;
		}
		$entries = array();
		foreach ( null !== $snapshot ? array() : ( $assessment?->taskIds ?? array() ) as $taskId ) {
			$taskId    = (int) $taskId;
			$entries[] = array( $taskId, $byTaskId[ $taskId ] ?? null );
			unset( $byTaskId[ $taskId ] );
		}
		// Остаток (ответ на задание, которого больше нет в task_ids контрольной) —
		// в хвост, как и раньше, чтобы ни одна сдача не потерялась молча.
		foreach ( $byTaskId as $taskId => $ans ) {
			$entries[] = array( (int) $taskId, $ans );
		}

		$unitKeys = null === $snapshot && null !== $assessment ? $this->scoringUnits->keysFor( $assessment ) : array();

		$tasks = array();
		$n     = 0;
		foreach ( $entries as [ $taskId, $ans ] ) {
			// Эпик 13 (D16/D17): «Развёрнутый ответ» — ответ закодирован как JSON
			// {"text","files":[attachment_ids]}; плюс опциональные критерии оценивания.
			$template = TaskTemplate::fromDatabase(
				(string) $this->posts->getMeta( $taskId, PostMetaName::TemplateType->value )
			);
			// Ручная проверка нужна ТОЛЬКО этой форме ответа (TaskCheckerRegistry не
			// умеет её проверить автоматически) — балл/чекбокс/комментарий учителя на
			// экране показываем только здесь; для авто-проверяемых задач эти поля
			// никто не читает (итог считает AutoGradeService по task_checker'у), и
			// показанная форма вводила в заблуждение — заполнялась, но не влияла.
			$isManual = $template->needsManualReview();
			$code     = null;
			if ( $template->isCodeOnlyAnswer() ) {
				// «Задание Робо»: ответ — только код ({text:"",code}; поле попытки
				// может прислать и голый текст — тогда он и есть код).
				$parsed     = $this->parseCodeAnswer( $ans?->answerText );
				$answerText = '';
				$files      = array();
				$code       = $parsed['code'] ?? ( '' !== $parsed['text'] ? $parsed['text'] : null );
			} elseif ( $template->isFileAnswerShape() ) {
				$parsed     = $this->parseFileAnswer( $ans?->answerText );
				$answerText = $parsed['text'];
				$files      = $parsed['files'];
			} else {
				$answerText = (string) ( $ans?->answerText ?? '' );
				$files      = array();

				// Структурные шаблоны (choice/matching/ordering/fill/triple) хранят
				// ответ JSON-ом — приводим к человекочитаемому виду (Tasks.md, п. 5).
				$readable = $this->correctAnswers->formatStudentAnswer( $taskId, $answerText );
				if ( null !== $readable ) {
					$answerText = $readable;
				}
			}
			// Табличные задания станции (№17/18/20/25/26/27) кодируют ответ одной
			// строкой (`|` между столбцами, `\n` между строками таблицы) — без
			// фильтра здесь остался бы сырой вид с `|`.
			$answerText = (string) apply_filters( self::TABLE_ANSWER_FILTER, $answerText, $assessment, $taskId );

			$score    = $ans?->score ?? ( null === $ans ? 0.0 : null );
			$maxScore = $ans?->maxScore ?? ( null === $ans ? ( $assessment?->taskPoints[ $taskId ] ?? null ) : null );
			$empty    = '' === trim( $answerText ) && array() === $files && ( null === $code || '' === trim( $code ) );
			$verdict  = null === $ans ? 'unanswered' : $this->verdictFor( $ans->isCorrect, $score, $maxScore, $empty );

			if ( $template->isCodeOnlyAnswer() && null === $ans?->gradedByUserId ) {
				$verdict = $empty ? 'unanswered' : 'incorrect';
			}

			$unitKey = $unitKeys[ $taskId ] ?? 't:' . $taskId;

			$tasks[] = array(
				'n'          => ++$n,
				'task_id'    => $taskId,
				'unit_key'   => $unitKey,
				'number'     => str_starts_with( $unitKey, 'n:' ) ? substr( $unitKey, 2 ) : '',
				// Устойчив к порядку и повторам номера: не индекс строки, а единица + задание.
				'anchor'     => 'u-' . md5( $unitKey . ':' . $taskId ),
				'condition'  => $this->condition( $taskId, $collapseCommon ),
				'task_files'  => $this->taskFiles( $taskId ),
				'answer'     => $answerText,
				'code'       => $code,
				'files'      => $files,
				'correct'    => $this->correctAnswers->resolve( $taskId ),
				'solution'   => $this->reviewSolution( $taskId ),
				'verdict'    => $verdict,
				'score'      => $score,
				'max_score'  => $maxScore,
				// Время ответа — секунды от начала попытки (местное время обеих меток).
				'answer_first_sec' => $this->offsetSec( $attempt->startedAt, $ans?->firstAnsweredAt ),
				'answer_last_sec'  => $this->offsetSec( $attempt->startedAt, $ans?->answeredAt ),
				'manual'     => $isManual,
				'robo'       => $template->isCodeOnlyAnswer(),
				// Балл мог быть выставлен/зачтён преподавателем вручную (Tasks.md,
				// п. 6) — авто-оценка `graded_by_user_id` не пишет.
				'manually_graded' => null !== $ans?->gradedByUserId,
				'feedback'   => $ans?->graderNote,
				'criteria'   => $this->criteriaFor( $taskId, $ans?->criteriaScores ),
				'oge_rubric' => $assessment ? apply_filters( self::OGE_RUBRIC_FILTER, null, $assessment, $taskId ) : null,
			);
		}
		if ( null !== $snapshot ) {
			$tasks = $this->hybridReview->taskRows( $attempt, $snapshot );
		}
		return array(
			'hybrid'        => null !== $snapshot,
			'kind'          => 'exam',
			'title'         => $assessment?->title ?? 'Экзамен',
			'status'        => $attempt->status->value,
			'score'         => $attempt->totalScore,
			'max_score'     => $attempt->maxScore,
			'feedback'      => null,
			'gradable'      => false, // целиком не оценивается — грейдинг по задачам (T11.9)
			'submission_id' => null,
			'attempt_id'      => $attemptId,
			'tasks'           => $tasks,
			'submitted_at'    => $attempt->submittedAt,
			'duration_sec'    => $attempt->actualDurationSeconds(),
			'group_id'        => $attempt->groupId ?? 0,
			'student_name'    => $this->studentName( $attempt->studentPersonId, $attempt->groupId ?? 0, $attempt->examParticipationId ),
			// D18: «Утвердить работу» — для kind без ручной проверки заданий (ЕГЭ
			// компьютерный) Graded наступает сразу при сдаче и не значит «учитель
			// посмотрел»; approved_at — отдельный явный шаг (см. AttemptRevealPolicy).
			'assessment_kind' => $assessment?->kind->value,
			'approved_at'     => $attempt->approvedAt,
			// Лист результата этой попытки (таблица, как у ученика) — только у станций ЕГЭ/ОГЭ и только у ученика:
			// гостю лист открывает его собственная ссылка результата (кнопка на экране проверки), а адрес `?attempt=`
			// без входа в WordPress отдаёт пустую страницу.
			'review_url'      => null === $attempt->studentPersonId ? '' : $this->reviewUrl( $attempt, $assessment ),
		);
	}

	/**
	 * Вердикт задания экзамена — порядок проверок как в таблице спецификации 7.2.1.
	 * `pending` не превращается в 0, пустой ответ не считается «неверно».
	 */
	private function verdictFor( ?bool $isCorrect, ?float $score, ?float $maxScore, bool $emptyAnswer ): string {
		if ( null === $isCorrect ) {
			return 'pending';
		}
		if ( $emptyAnswer && ( null === $score || $score <= 0.0 ) ) {
			return 'unanswered';
		}
		if ( null !== $score && null !== $maxScore && $score > 0.0 && $score < $maxScore ) {
			return 'partial';
		}
		return $isCorrect ? 'correct' : 'incorrect';
	}

	/**
	 * ФИО ученика по снимку записи в группе (не из зашифрованных документов — как в очереди проверки).
	 * '' — записи нет (экзамен вне группы).
	 */
	private function studentName( ?int $studentPersonId, int $groupId, ?int $examParticipationId = null ): string {
		if ( null === $studentPersonId ) {
			// Гость экзамена: Person нет, имя — из его заявки (как в таблице сеанса).
			$participation = null !== $examParticipationId ? $this->examParticipations->find( $examParticipationId ) : null;
			$participant   = null !== $participation ? $this->examParticipants->find( $participation->participantId ) : null;

			return null !== $participant ? ( $this->guestData->displayName( $participant ) ?? sprintf( 'Гость #%d', $participant->id ) ) : '';
		}
		$records = $groupId > 0 ? $this->studentRecords->findAllByStudentAndGroup( $studentPersonId, $groupId ) : array();
		$record  = $records[0] ?? null;

		return $record
			? trim( $record->snapshotLastName . ' ' . $record->snapshotFirstName . ' ' . ( $record->snapshotMiddleName ?? '' ) )
			: '';
	}

	/**
	 * Адрес листа результата конкретной попытки станции (`?attempt=ID`); '' — у вида
	 * работы такого листа нет (контрольная) или адреса нет.
	 */
	private function reviewUrl( \Inc\DTO\Assessment\AttemptDTO $attempt, ?\Inc\DTO\Assessment\AssessmentDTO $assessment ): string {
		if ( null === $assessment || ! $assessment->kind->isStation() ) {
			return '';
		}

		$url = get_permalink( $attempt->assessmentId );

		return $url ? (string) add_query_arg( array( 'attempt' => $attempt->id ), $url ) : '';
	}

	/**
	 * Момент и смещение от начала раунда последнего ответа ученика на каждое задание работы — из истории
	 * попыток: засчитанное задание при пересдаче не перепроверяется, поэтому его
	 * время остаётся от того раунда, где ответ был принят.
	 *
	 * @return array<int, array{at: ?string, first: ?int, last: ?int}> taskId → время ответа
	 */
	private function lastAnsweredAt( int $studentPersonId, int $groupLessonId, int $workId ): array {
		$out = array();
		foreach ( $this->taskAttempts->listByStep( $studentPersonId, $groupLessonId, AttemptSource::workStepKey( $workId ) ) as $a ) {
			if ( null === $a->answeredAt && null === $a->lastAnswerSec ) {
				continue;
			}
			$out[ $a->taskId ] = array(
				'at'    => $a->answeredAt,
				'first' => $a->firstAnswerSec,
				'last'  => $a->lastAnswerSec,
			);
		}
		return $out;
	}

	/** Секунд от начала попытки до метки; null — метки нет или она раньше начала (не бывает, но не показываем минус). */
	private function offsetSec( string $startedAt, ?string $at ): ?int {
		if ( null === $at ) {
			return null;
		}
		$diff = strtotime( $at ) - strtotime( $startedAt );

		return $diff >= 0 ? $diff : null;
	}

	/** Условие задания хранится в мете (`task_condition` и составные шаблоны), не в `post_content`. */
	private function condition( int $taskId, bool $collapseCommon = false ): string {
		return $this->taskMeta->getCombinedCondition( $this->posts->taskMeta( $taskId ), $collapseCommon );
	}

	/**
	 * Файлы, приложенные к заданию автором (материалы, файлы шаблона), — те же, что видит ученик в плеере.
	 *
	 * @return list<array{name: string, url: string, download: bool}>
	 */
	private function taskFiles( int $taskId ): array {
		return array_values( $this->stepContent->buildFiles( $this->posts->taskMeta( $taskId ) ) );
	}

	/**
	 * Авторское решение для экрана преподавателя. Один лишь правильный ответ
	 * не создаёт кнопку: она показывает только текст решения и/или листинг кода.
	 *
	 * @return array{html:string, code:string}|null
	 */
	private function reviewSolution( int $taskId ): ?array {
		$solution = $this->solutions->forTask( $taskId, $this->posts->taskMeta( $taskId ) );
		if ( null === $solution || ( '' === $solution['html'] && '' === $solution['code'] ) ) {
			return null;
		}

		return array( 'html' => $solution['html'], 'code' => $solution['code'] );
	}

	/** Резолвит шаблон задания по его типу из меты. */
	private function taskTemplate( int $taskId ): TaskTemplate {
		return TaskTemplate::fromDatabase(
			(string) $this->posts->getMeta( $taskId, PostMetaName::TemplateType->value )
		);
	}

	/**
	 * Разбор ответа заданий с кодом (Code/FileCode, {@see TaskTemplate::
	 * hasCodeField()}): ответ хранится JSON `{"text","code"}` (см.
	 * `src/js/frontend/components/task-widget.js::buildTextAnswerWidget()`), код —
	 * необязателен. Не-JSON (старая запись без кода, до появления этого поля) —
	 * весь текст как есть, без кода.
	 *
	 * @return array{text: string, code: string|null}
	 */
	private function parseCodeAnswer( ?string $answerText ): array {
		$decoded = is_string( $answerText ) && '' !== $answerText ? json_decode( $answerText, true ) : null;
		if ( ! is_array( $decoded ) || ! array_key_exists( 'text', $decoded ) ) {
			return array( 'text' => (string) $answerText, 'code' => null );
		}

		return array(
			'text' => (string) $decoded['text'],
			'code' => isset( $decoded['code'] ) ? (string) $decoded['code'] : null,
		);
	}

	/**
	 * Разбор ответа «Развёрнутый ответ» (Эпик 13): JSON {"text","files":[ids]} →
	 * текст + резолвленные файлы (url/name/mime). Не-JSON (или пустой) ответ —
	 * весь текст как есть, без файлов.
	 *
	 * @return array{text: string, files: array<int, array{url: string, name: string, mime: string}>}
	 */
	private function parseFileAnswer( ?string $answerText ): array {
		$decoded = is_string( $answerText ) && '' !== $answerText ? json_decode( $answerText, true ) : null;
		if ( ! is_array( $decoded ) ) {
			return array( 'text' => (string) $answerText, 'files' => array() );
		}

		$ids   = is_array( $decoded['files'] ?? null ) ? $decoded['files'] : array();
		$files = array();
		foreach ( $ids as $attachmentId ) {
			$file = $this->media->describe( (int) $attachmentId );
			if ( null !== $file ) {
				$files[] = $file;
			}
		}

		return array( 'text' => (string) ( $decoded['text'] ?? '' ), 'files' => $files );
	}

	/**
	 * Критерии оценивания задачи (Эпик 13, D17) + уже начисленные баллы (если
	 * оценено). Пустой список — у задачи нет критериев (обычный один балл).
	 *
	 * @return array<int, array{label: string, max_points: float, awarded: float|null}>
	 */
	private function criteriaFor( int $taskId, ?array $criteriaScores ): array {
		return TaskCriteriaDTO::fromMeta( $this->posts->getMeta( $taskId, PostMetaName::Meta->value ) )->additiveRows( $criteriaScores );
	}

	/** @return array<int|string,mixed> */
	private function decode( ?string $json ): array {
		if ( null === $json || '' === $json ) {
			return array();
		}
		$decoded = json_decode( $json, true );
		return is_array( $decoded ) ? $decoded : array();
	}
}
