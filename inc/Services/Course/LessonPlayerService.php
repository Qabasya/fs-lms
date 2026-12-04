<?php

declare( strict_types=1 );

namespace Inc\Services\Course;

use Inc\Services\Enrollment\SelfPacedAccessPolicy;
use Inc\Shared\SafeHtml;
use Inc\DTO\Course\GroupLessonDTO;
use Inc\DTO\Course\LessonDTO;
use Inc\DTO\Course\StepDTO;
use Inc\DTO\Course\SubmissionDTO;
use Inc\Enums\Course\GateState;
use Inc\Enums\Course\ProgressStatus;
use Inc\Enums\Subject\TaskTemplate;
use Inc\Managers\Course\LessonManager;
use Inc\Managers\Course\WorkManager;
use Inc\Enums\Course\StepType;
use Inc\Enums\Course\SubmissionStatus;
use Inc\Repositories\WPDBRepositories\GroupsRepository;
use Inc\Repositories\WPDBRepositories\TaskAttemptRepository;
use Inc\Services\Task\CorrectAnswerResolver;
use Inc\Services\Task\TaskSolutionService;

/**
 * Class LessonPlayerService
 *
 * Сборка view-модели пошагового плеера урока (★, T1.5.12): упорядоченные шаги с
 * гейтом (доступ) и статусом (прогресс) для конкретного ученика в уроке программы.
 * Инлайн-шаги отдают контент для рендера; task-шаги — данные виджета без правильных ответов (Этап 6).
 * Чистый рендер контента шага (условие/виджет/видео/контрольная) — в `StepContentRenderer`,
 * общем с preview-плеером курса (Фаза 5); здесь остаётся то, что завязано на ученика/занятие
 * (гейт, прогресс, попытки, сдачи, эталон после исчерпания).
 *
 * @package Inc\Services\Course
 */
class LessonPlayerService {

	/** Ключ виртуального шага «Трансляция» / «Запись занятия»: прогресс по нему не пишется. */
	public const LIVE_STEP_KEY = '__live';

	public function __construct(
		private readonly LessonManager                $lessons,
		private readonly LessonGateResolver           $gate,
		private readonly LessonProgressService        $progress,
		private readonly TaskAttemptRepository        $taskAttempts,
		private readonly EffectiveStepSettingsResolver $settingsResolver,
		private readonly CorrectAnswerResolver        $correctAnswers,
		private readonly TaskSolutionService          $solutions,
		private readonly WorkManager                  $works,
		private readonly SubmissionService            $submissionService,
		private readonly StepContentRenderer          $stepRenderer,
		private readonly CourseNavService             $nav,
		private readonly WorkTaskCheckService         $taskChecks,
		private readonly GroupsRepository             $groups,
		private readonly WorkSolutionReveal           $solutionReveal,
		private readonly SelfPacedAccessPolicy $selfPacedAccess,
		private readonly ContinuationWorkProgressService $continuations,
	) {}

	/**
	 * Полная сборка данных плеера для маршрута (Р2.7): view (ученик/teacher) +
	 * оболочка + расчёт блокировки по времени. Контроллер отвечает
	 * только за авторизацию, выбор шаблона и include — вся сборка данных здесь.
	 *
	 * @param int            $personId  ID person ученика (0 в teacher-режиме)
	 * @param GroupLessonDTO $row       Занятие группы
	 * @param bool           $isTeacher Teacher-режим (гейты открыты, прогресс не читается)
	 *
	 * @return array{view:array<string,mixed>, locked:bool, locked_scheduled:?string, locked_seconds:?int, locked_soon:bool, locked_stream_url:string}|null
	 *         null — у урока нет контента (контроллер рендерит themed-фолбэк locked.php)
	 */
	public function buildRouteView( int $personId, GroupLessonDTO $row, bool $isTeacher ): ?array {
		$view = $isTeacher ? $this->buildTeacherView( $row ) : $this->buildView( $personId, $row );
		if ( null === $view ) {
			return null;
		}

		$view['shell'] = $this->nav->shell( $personId, $row );

		// Блокировка по времени/предусловию: teacher-режим всегда открыт (гейта нет).
		$locked    = ! $isTeacher && GateState::Locked === $this->gate->resolveLesson( $personId, $row );
		$scheduled = $row->scheduledAt ?? null;
		$seconds   = ( $locked && null !== $scheduled && '' !== $scheduled )
			? strtotime( $scheduled ) - strtotime( current_time( 'mysql' ) )
			: null;

		// Ссылка на встречу группы — для кнопки «Подключиться» в оверлее до начала занятия.
		$group = ( $locked && $row->groupId > 0 ) ? $this->groups->findById( $row->groupId ) : null;

		return array(
			'locked_stream_url' => $row->effectiveBroadcastUrl( $group->broadcast_url ?? null ),
			'view'             => $view,
			'locked'           => $locked,
			'locked_scheduled' => $scheduled,
			'locked_seconds'   => $seconds,
			'locked_soon'      => null !== $seconds && $seconds > 0 && $seconds <= HOUR_IN_SECONDS,
		);
	}

	/**
	 * @return array{group_lesson_id:int, lesson_id:int, topic:string, steps:array<int, array<string,mixed>>}|null
	 */
	public function buildView( int $studentPersonId, GroupLessonDTO $groupLesson ): ?array {
		if ( ! $this->selfPacedAccess->canAccessGroup( $groupLesson->groupId, $studentPersonId ) ) {
			return null;
		}

		$lesson = $groupLesson->lessonId ? $this->lessons->get( $groupLesson->lessonId ) : null;
		if ( null === $lesson ) {
			return null;
		}

		return $this->assembleView(
			$lesson,
			$groupLesson,
			$studentPersonId,
			$this->progress->getStepStatuses( $studentPersonId, $groupLesson->id )
		);
	}

	/**
	 * View урока для преподавателя (Этап 2, teacher-режим плеера): без ученика —
	 * прогресс не читается (гейты открыты, статусы Available). Попытки/сдачи
	 * фактически пусты — рендер-хелперы читают их по `studentPersonId = 0`,
	 * для которого строк в `task_attempts`/`submissions` не существует, поэтому
	 * ничего лишнего не подгружается и НИЧЕГО не пишется (эти хелперы — read-only).
	 *
	 * @return array{group_lesson_id:int, lesson_id:int, topic:string, steps:array<int, array<string,mixed>>}|null
	 */
	public function buildTeacherView( GroupLessonDTO $groupLesson ): ?array {
		$lesson = $groupLesson->lessonId ? $this->lessons->get( $groupLesson->lessonId ) : null;
		if ( null === $lesson ) {
			return null;
		}

		// $statuses === null → teacher-режим: прогресс не читается, гейты/статусы Available.
		return $this->assembleView( $lesson, $groupLesson, 0, null );
	}

	/**
	 * Собирает view урока. `$statuses === null` — teacher-режим (гейты/статусы
	 * Available, прогресс не читается); иначе ученический (статусы из прогресса,
	 * гейт по {@see LessonGateResolver::resolveStep}). Дедуп buildView/buildTeacherView (Р2.3).
	 *
	 * @param array<string, ProgressStatus>|null $statuses
	 *
	 * @return array{group_lesson_id:int, lesson_id:int, topic:string, steps:array<int, array<string,mixed>>}
	 */
	private function assembleView( LessonDTO $lesson, GroupLessonDTO $groupLesson, int $studentPersonId, ?array $statuses ): array {
		$isTeacher = null === $statuses;
		$steps     = array();

		// Виртуальный первый шаг занятия: трансляция во время занятия, запись после него.
		$live = $this->liveStep( $groupLesson, $isTeacher );
		if ( null !== $live ) {
			$steps[] = $live;
		}

		foreach ( $lesson->steps as $step ) {
			$status = $isTeacher
				? ProgressStatus::Available
				: ( $statuses[ $step->key ] ?? ProgressStatus::Available );
			$gate   = $isTeacher
				? GateState::Available
				: $this->gate->resolveStep( $studentPersonId, $groupLesson, $step->key );

			$steps[] = array(
				'key'    => $step->key,
				'type'   => $step->type->value,
				'title'  => $this->stepRenderer->resolveTitle( $step ),
				'gate'   => $gate->value,
				'status' => $status->value,
				'render' => $this->renderData( $step, $groupLesson, $studentPersonId, $isTeacher ),
			);
		}

		return array(
			'group_lesson_id' => $groupLesson->id,
			'lesson_id'       => $lesson->id,
			'topic'           => $lesson->topic,
			'steps'           => $steps,
		);
	}

	/**
	 * Ссылка на трансляцию для плашки «Подключиться к трансляции» в шапке плеера:
	 * только пока занятие идёт (началось и не закончилось), иначе пусто.
	 *
	 * @param array<string, mixed> $view Вид плеера ({@see self::buildRouteView()}).
	 */
	public function liveStreamUrl( GroupLessonDTO $groupLesson, array $view ): string {
		$now = current_time( 'mysql' );
		if ( null === $groupLesson->scheduledAt || $groupLesson->scheduledAt > $now || $groupLesson->isOver( $now ) ) {
			return '';
		}
		foreach ( (array) ( $view['steps'] ?? array() ) as $step ) {
			if ( self::LIVE_STEP_KEY === ( $step['key'] ?? '' ) ) {
				return (string) ( $step['render']['stream_url'] ?? '' );
			}
		}
		return '';
	}

	/**
	 * Виртуальный первый шаг занятия группы (в уроке не хранится).
	 *
	 * - Во время занятия — «Трансляция»: кнопка на ссылку группы (`groups.broadcast_url`).
	 * - После занятия — «Запись занятия»: встроенный плеер (запись из S3 через фильтр
	 *   `fs_lms_recording_url`) и/или кнопка на внешнюю ссылку преподавателя.
	 *
	 * Ученику шаг показывается, только когда есть что показать (ссылка группы / запись);
	 * преподавателю — всегда: через него он вставляет ссылку на запись.
	 *
	 * @return array<string, mixed>|null
	 */
	private function liveStep( GroupLessonDTO $groupLesson, bool $isTeacher ): ?array {
		$isOver = $groupLesson->isOver( current_time( 'mysql' ) );
		if ( $isOver && null !== $groupLesson->sessionHeadId && ! $groupLesson->hasRecording() ) {
			return null;
		}
		$group  = $groupLesson->groupId > 0 ? $this->groups->findById( $groupLesson->groupId ) : null;

		// Generic-шов V4: модуль VideoLibrary подменяет указатель s3://… presigned-ссылкой.
		$render = $this->stepRenderer->renderBroadcastData(
			$isOver ? '' : $groupLesson->effectiveBroadcastUrl( $group->broadcast_url ?? null ),
			null !== $groupLesson->recordingUrl
				? apply_filters( 'fs_lms_recording_url', $groupLesson->recordingUrl, $groupLesson )
				: null,
			$groupLesson->recordingLink,
			$isOver
		);

		// Запись не прикрепилась: преподавателю — список подходящих записей (даёт модуль через фильтр; без модуля null).
		if ( $isTeacher && $isOver && '' === $render['video_url'] && '' === $render['record_link'] ) {
			$render['recording_picker'] = apply_filters( 'fs_lms_recording_candidates', null, $groupLesson );
		}

		// Запись отменена преподавателем: без записи шаг у ученика и так не показывается, преподавателю остаётся «вернуть».
		$render['recording_skipped'] = $isOver && $groupLesson->recordingSkipped;

		// Generic-шов: модуль VideoLibrary подставляет конфиг heartbeat просмотра (учёт трафика S3).
		$render['watch'] = apply_filters( 'fs_lms_recording_watch', null, $groupLesson );

		$hasContent = $isOver
			? ( '' !== $render['video_url'] || '' !== $render['record_link'] )
			: '' !== $render['stream_url'];

		if ( ! $isTeacher && ! $hasContent ) {
			return null;
		}

		return array(
			'key'     => self::LIVE_STEP_KEY,
			'type'    => StepType::Broadcast->value,
			'title'   => $isOver ? __( 'Запись занятия', 'fs-lms' ) : __( 'Трансляция', 'fs-lms' ),
			'gate'    => GateState::Available->value,
			'status'  => ProgressStatus::Available->value,
			'virtual' => true,
			'render'  => $render,
		);
	}

	/**
	 * Данные для рендера шага по типу.
	 *
	 * @param bool $isTeacher Teacher-режим: к задачам добавляется эталон («Показать решение»).
	 *
	 * @return array<string, mixed>
	 */
	private function renderData( StepDTO $step, GroupLessonDTO $groupLesson, int $studentPersonId, bool $isTeacher ): array {
		return match ( $step->type->value ) {
			'text', 'video' => $this->stepRenderer->renderInlineData( $step ),
			'task'       =>$this->renderTaskData( $step, $groupLesson, $studentPersonId, $isTeacher ),
			'work'       => $this->renderWorkData( $step, $groupLesson, $studentPersonId, $isTeacher ),
			'assessment' => $this->renderAssessmentData( $step, $isTeacher ),
			default      => array( 'ref' => (int) ( $step->payload['ref'] ?? 0 ) ),
		};
	}

	/**
	 * Данные шага-контрольной. Ученику — ссылка на отдельную страницу попытки; в
	 * teacher-режиме добавляются задачи с эталоном: преподаватель читает контрольную
	 * прямо в плеере («Показать решение»), проходить её ему не нужно.
	 *
	 * @return array<string, mixed>
	 */
	private function renderAssessmentData( StepDTO $step, bool $isTeacher ): array {
		$data = $this->stepRenderer->renderAssessmentData( $step );
		if ( ! $isTeacher || empty( $data['title'] ) ) {
			return $data;
		}

		$tasks = array();
		foreach ( $this->stepRenderer->assessmentTaskBundles( (int) $data['ref'] ) as $bundle ) {
			$tasks[] = $this->solutions->attachTo( $bundle, (int) $bundle['task_id'] );
		}

		return $data + array(
			'assessment_found' => true,
			'tasks'            => $tasks,
		);
	}

	/**
	 * Данные work-шага для прохождения в плеере (D19, T14.9): задачи работы
	 * (условия + виджеты БЕЗ ответов, как task-шаги), мета работы и текущая
	 * сдача (агрегат + пооответные вердикты/баллы/фидбек).
	 *
	 * @param bool $isTeacher Teacher-режим: к каждой задаче добавляется эталон.
	 *
	 * @return array<string, mixed>
	 */
	private function renderWorkData( StepDTO $step, GroupLessonDTO $groupLesson, int $studentPersonId, bool $isTeacher ): array {
		$workId = (int) ( $step->payload['ref'] ?? 0 );
		$empty  = array(
			'ref'        => $workId,
			'work_found' => false,
		);

		if ( ! $workId ) {
			return $empty;
		}

		$work = $this->works->get( $workId );
		if ( null === $work ) {
			return $empty;
		}

		// Эталон каждой задачи работы — только преподавателю («Показать решение»).
		$tasks = array();
		foreach ( $this->stepRenderer->workTaskBundles( $work ) as $bundle ) {
			$tasks[] = $this->solutions->attachTo( $bundle, (int) $bundle['task_id'], $isTeacher );
		}

		$attemptsUsed = $this->submissionService->workAttemptsUsed( $studentPersonId, $groupLesson->id, $workId );
		$current      = $this->currentSubmission( $studentPersonId, $groupLesson, $workId );
		foreach ( $tasks as &$task ) {
			$taskId = (int) $task['task_id'];
			// Цена сданной задачи — снимок, изменения работы не меняют её задним числом.
			$task['max_score'] = $current['task_results'][ $taskId ]['max_score']
				?? $current['submission']['verdicts'][ $taskId ]['maxScore']
				?? $task['max_score'];
		}
		unset( $task );
		$totalPoints = (int) array_sum( array_column( $tasks, 'max_score' ) );
		if ( ! empty( $current['continued_work'] ) && null !== $current['submission'] ) {
			$current['submission']['max_score'] = $totalPoints;
		}

		return array(
			'ref'             => $workId,
			'work_found'      => true,
			'title'           => $work->title,
			'work_type'       => $work->workType->value,
			'work_type_label' => $work->workType->label(),
			'instructions'    => SafeHtml::post( $work->instructions ),
			'task_count'      => count( $tasks ),
			// Сумма цен задач с учётом сохранённых снимков сдачи.
			'total_points'    => $totalPoints,
			'tasks'           => $tasks,
			// Лимит сдач — настройка работы (0 = без ограничений): плеер предупреждает
			// о предпоследней и последней попытке и прячет «Пройти заново».
			'attempts_used'   => $attemptsUsed,
			'max_attempts'    => $this->submissionService->continuationAttemptLimit( $studentPersonId, $groupLesson, $work ) ?? $work->maxAttempts,
			// Срок сдачи вышел: пересдача (кнопка «Исправить и сдать заново») закрыта.
			'past_due'        => $this->submissionService->isPastDue( $groupLesson, $work ),
			// Решение вопросов опроса: после верного ответа или исчерпания попыток (иначе пусто).
			// Преподавателю решения приходят в самих заданиях — для него здесь пусто.
			'solutions'       => $isTeacher ? array() : $this->solutionReveal->forStudent( $work, $current['submission']['verdicts'] ?? array(), $attemptsUsed ),
			// Засчитанные задания: при пересдаче их ответы остаются, но правке закрыты.
			'locked_task_ids' => $this->submissionService->lockedTaskIds( $studentPersonId, $groupLesson->id, $workId ),
			// Проверки ответа кнопкой в текущем раунде сдачи: состояние чипов после перезагрузки.
			'checks'          => $this->taskChecks->state( $studentPersonId, $groupLesson->id, $workId ),
			'checks_max'      => WorkTaskCheckService::MAX_CHECKS,
		) + $current;
	}

	/**
	 * Текущая сдача работы учеником: агрегатная строка (task_id = null, в ней
	 * вердикты батч-проверки) + пооответные строки (статус/баллы/фидбек).
	 *
	 * @return array{submission: array<string,mixed>|null, task_results: array<int, array<string,mixed>>}
	 */
	private function currentSubmission( int $studentPersonId, GroupLessonDTO $row, int $workId ): array {
		$continued = $this->submissionService->continuedWorkFacts( $studentPersonId, $row->id, $workId );
		if ( null !== $continued ) {
			$latest = $continued['latest'];
			$verdicts = $continued['verdicts'];
			$status = in_array( 'pending', array_column( $verdicts, 'verdict' ), true )
				? SubmissionStatus::PendingReview
				: ( $latest?->status ?? SubmissionStatus::Graded );
			return array(
				'continued_work' => true,
				'resume_work' => $row->progressId() !== $continued['source_id'],
				'submission' => $latest || $verdicts ? array(
					'status' => $status->value,
					'status_label' => $status->label(),
					'score' => array_sum( array_column( $verdicts, 'score' ) ),
					'max_score' => array_sum( array_column( $verdicts, 'maxScore' ) ),
					'submitted_at' => $continued['submitted_at'],
					'verdicts' => $verdicts,
					'lesson_results' => $latest ? $this->continuations->forSubmission( $row, $latest ) : array(),
				) : null,
				'task_results' => array_map( fn( SubmissionDTO $task ): array => $this->taskResult( $task ), $continued['tasks'] ),
			);
		}
		$aggregate   = null;
		$taskResults = array();

		foreach ( $this->submissionService->getSubmissionsForView( $studentPersonId, $row->id ) as $submission ) {
			if ( $submission->workId !== $workId ) {
				continue;
			}

			if ( null === $submission->taskId ) {
				$verdicts  = json_decode( (string) $submission->answerText, true );
				$aggregate = array(
					'status'       => $submission->status->value,
					'status_label' => $submission->status->label(),
					'score'        => $submission->score,
					'max_score'    => $submission->maxScore,
					'submitted_at' => $submission->submittedAt,
					'verdicts'     => is_array( $verdicts ) ? $verdicts : array(),
					'lesson_results' => $this->continuations->forSubmission( $row, $submission ),
				);
				continue;
			}

			$taskResults[ $submission->taskId ] = $this->taskResult( $submission );
		}

		return array(
			'submission'   => $aggregate,
			'task_results' => $taskResults,
		);
	}

	/**
	 * @return array<string, mixed>
	 */
	private function taskResult( SubmissionDTO $submission ): array {
		return array(
			'status'    => $submission->status->value,
			'answer'    => $submission->answerText,
			'files'     => $this->submissionService->answerFiles( $submission ),
			'score'     => $submission->score,
			'max_score' => $submission->maxScore,
			'feedback'  => null !== $submission->feedback ? SafeHtml::post( $submission->feedback ) : null,
		);
	}

	/**
	 * Данные task-шага: условие, виджет (без ответов), подсказка, настройки, прогресс.
	 *
	 * @param bool $isTeacher Teacher-режим: добавляется эталон («Показать решение»).
	 *
	 * @return array<string, mixed>
	 */
	private function renderTaskData( StepDTO $step, GroupLessonDTO $groupLesson, int $studentPersonId, bool $isTeacher ): array {
		$empty = array(
			'auto_grade'     => false,
			'template'       => '',
			'condition_html' => '',
			'widget_data'    => array(),
			'files'          => array(),
			'hint_html'      => '',
			'settings'       => array(),
			'attempts_used'  => 0,
			'reveal_hint'    => false,
		);

		$taskId = (int) ( $step->payload['ref'] ?? 0 );
		if ( ! $taskId ) {
			return $empty;
		}

		$bundle = $this->stepRenderer->taskBundle( $taskId, false, true );
		if ( null === $bundle ) {
			return $empty;
		}

		$template  = TaskTemplate::from( $bundle['template'] );
		$autoGrade = $bundle['auto_grade'];
		$meta      = $bundle['meta'];

		$settings   = $this->settingsResolver->resolve( $step, $groupLesson, $template );
		// Шафл (если включён настройками шага) не зашит в bundle — считаем виджет заново
		// с нужным shuffle, а не берём bundle['widget_data'] с shuffle=false по умолчанию.
		$widgetData = $autoGrade ? $this->stepRenderer->buildWidgetData( $meta, $template, $settings->shuffle ) : array();
		$attempts   = $this->taskAttempts->listByStep( $studentPersonId, $groupLesson->progressId(), $step->key );
		$usedCount  = count( $attempts );
		$wrongCount = count( array_filter( $attempts, static fn( $a ) => false === $a->isCorrect ) );
		$hintHtml   = $this->stepRenderer->cleanHtml( (string) ( $meta['task_hint'] ?? '' ) );
		$revealHint = '' !== $hintHtml && ( $settings->hintAfterErrors === 0 || $wrongCount >= $settings->hintAfterErrors );

		$data = array(
			'auto_grade'     => $autoGrade,
			'template'       => $bundle['template'],
			'condition_html' => $bundle['condition_html'],
			'widget_data'    => $widgetData,
			'files'          => $bundle['files'],
			'hint_html'      => $hintHtml,
			'settings'       => $settings->toArray(),
			'attempts_used'  => $usedCount,
			'reveal_hint'    => $revealHint,
		);

		// Teacher-режим: эталон доступен всегда, но за кнопкой «Показать решение» —
		// преподаватель демонстрирует урок классу, ответ не должен светиться сразу.
		if ( $isTeacher ) {
			// Ref задачи нужен клиенту для dry-run проверки (PreviewCheckTask):
			// «Ответить» у преподавателя проверяет ответ, ничего не сохраняя.
			$data['ref'] = $taskId;

			$solution = $this->solutions->forTask( $taskId, $meta );
			if ( null !== $solution ) {
				$data['solution'] = $solution;
			}

			return $data;
		}

		// D20 (T14.8): шаг провален с исчерпанием попыток — эталон виден и после
		// перезагрузки страницы (в submit-ответе его отдаёт SubmitTaskAnswerCallbacks).
		$exhausted  = $settings->maxAttempts > 0 && $usedCount >= $settings->maxAttempts;
		$hasCorrect = array() !== array_filter( $attempts, static fn( $a ) => true === $a->isCorrect );
		if ( $autoGrade && $exhausted && ! $hasCorrect ) {
			$data['correct_answer'] = $this->correctAnswers->resolve( $taskId );

			$correctIds = $this->correctAnswers->choiceCorrectIds( $taskId );
			if ( array() !== $correctIds ) {
				$data['correct_answer_ids'] = $correctIds;
			}
		}

		return $data;
	}
}
