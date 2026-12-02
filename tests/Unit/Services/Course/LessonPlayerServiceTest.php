<?php

declare( strict_types=1 );

namespace Unit\Services\Course;

use Inc\DTO\Course\GroupLessonDTO;
use Inc\DTO\Course\LessonDTO;
use Inc\DTO\Course\StepDTO;
use Inc\Enums\Course\GateState;
use Inc\Enums\Course\ProgressStatus;
use Inc\Enums\Course\StepType;
use Inc\Managers\Assessment\AssessmentManager;
use Inc\Managers\Course\LessonManager;
use Inc\Managers\Course\WorkManager;
use Inc\Managers\Wp\PostManager;
use Inc\Repositories\WPDBRepositories\GroupsRepository;
use Inc\Repositories\WPDBRepositories\TaskAttemptRepository;
use Inc\Services\Course\CourseNavService;
use Inc\Services\Course\EffectiveStepSettingsResolver;
use Inc\Services\Course\LessonGateResolver;
use Inc\Services\Course\LessonPlayerService;
use Inc\Services\Course\LessonProgressService;
use Inc\Services\Course\StepContentRenderer;
use Inc\Services\Course\SubmissionService;
use Inc\Services\Task\CorrectAnswerResolver;
use Inc\Services\Task\TaskCheckerRegistry;
use Inc\Services\Task\TaskMetaService;
use Inc\Services\Task\TaskSolutionService;
use Inc\Services\Template\TemplateResolver;
use PHPUnit\Framework\TestCase;
use Inc\Managers\Wp\MediaManager;

class LessonPlayerServiceTest extends TestCase {

	private \Inc\Services\Enrollment\SelfPacedAccessPolicy $selfPacedAccess;
	private bool $paused = false;

	private LessonManager                 $lessons;
	private LessonGateResolver            $gate;
	private LessonProgressService         $progress;
	private PostManager                   $posts;
	private TaskAttemptRepository         $taskAttempts;
	private EffectiveStepSettingsResolver $settingsResolver;
	private TemplateResolver              $templateResolver;
	private TaskCheckerRegistry           $checkerRegistry;
	private CorrectAnswerResolver         $correctAnswers;
	private WorkManager                   $works;
	private SubmissionService             $submissionService;
	private AssessmentManager             $assessments;
	private StepContentRenderer           $stepRenderer;
	private GroupsRepository              $groups;
	private LessonPlayerService           $service;

	protected function setUp(): void {
		parent::setUp();
		$this->selfPacedAccess = $this->createMock( \Inc\Services\Enrollment\SelfPacedAccessPolicy::class );
		$this->selfPacedAccess->method( 'canContinue' )->willReturn( true );
		$this->selfPacedAccess->method( 'canAccessGroup' )->willReturnCallback( fn() => ! $this->paused );
		$this->selfPacedAccess->method( 'canParentAccessGroup' )->willReturn( true );
		$this->lessons          = $this->createMock( LessonManager::class );
		$this->gate             = $this->createMock( LessonGateResolver::class );
		$this->progress         = $this->createMock( LessonProgressService::class );
		$this->posts            = $this->createMock( PostManager::class );
		$this->taskAttempts     = $this->createMock( TaskAttemptRepository::class );
		$this->settingsResolver = $this->createMock( EffectiveStepSettingsResolver::class );
		$this->templateResolver = $this->createMock( TemplateResolver::class );
		$this->checkerRegistry  = $this->createMock( TaskCheckerRegistry::class );
		$this->correctAnswers   = $this->createMock( CorrectAnswerResolver::class );
		$this->works            = $this->createMock( WorkManager::class );
		$this->submissionService = $this->createMock( SubmissionService::class );
		$this->assessments      = $this->createMock( AssessmentManager::class );
		$this->groups           = $this->createMock( GroupsRepository::class );

		// Рендер контента шага вынесен в StepContentRenderer — собираем реальный
		// из тех же моков (posts/templateResolver/checkerRegistry/assessments),
		// чтобы buildView реально прогонял рендер, а стабы в тестах работали.
		$this->stepRenderer = new StepContentRenderer(
			$this->posts,
			$this->templateResolver,
			$this->checkerRegistry,
			$this->assessments,
			new TaskMetaService(),
			$this->createMock( MediaManager::class ),
		);

		$this->service = new LessonPlayerService(
			$this->lessons,
			$this->gate,
			$this->progress,
			$this->taskAttempts,
			$this->settingsResolver,
			$this->correctAnswers,
			// Эталон собирает отдельный сервис (общий с предпросмотром курса) —
			// берём реальный поверх того же мока правильных ответов.
			new TaskSolutionService( $this->correctAnswers ),
			$this->works,
			$this->submissionService,
			$this->stepRenderer,
			$this->createMock( CourseNavService::class ),
			$this->createMock( \Inc\Services\Course\WorkTaskCheckService::class ),
			$this->groups,
			new \Inc\Services\Course\WorkSolutionReveal( new \Inc\Services\Task\TaskSolutionService( $this->createMock( \Inc\Services\Task\CorrectAnswerResolver::class ) ), new \Inc\Managers\Wp\PostManager() ),
			$this->selfPacedAccess,
			$this->createStub( \Inc\Services\Course\ContinuationWorkProgressService::class ),
		);
	}

	public function test_paused_independent_course_does_not_render_files_or_issue_signed_urls(): void {
		$this->paused = true;
		$this->lessons->expects( self::never() )->method( 'get' );
		$this->progress->expects( self::never() )->method( 'getStepStatuses' );
		self::assertNull( $this->service->buildView( 42, $this->makeGroupLesson() ) );
	}

	private function makeGroupLesson( int $id = 1, int $lessonId = 10, ?string $recordingUrl = null, ?string $recordingLink = null, string $status = 'scheduled' ): GroupLessonDTO {
		return new GroupLessonDTO(
			id               : $id,
			groupId          : 5,
			lessonId         : $lessonId,
			position         : 1,
			workIdsSnapshot  : null,
			extraWorkIds     : array(),
			scheduledAt      : null,
			endsAt           : null,
			isPinned         : false,
			teacherUserId    : null,
			visibility       : 'open',
			openedAt         : null,
			homeworkDueAt    : null,
			allowLate        : true,
			recordingUrl     : $recordingUrl,
			createdByUserId  : null,
			updatedByUserId  : null,
			status           : $status,
			recordingLink    : $recordingLink,
		);
	}

	private function makeLesson( int $id, array $steps ): LessonDTO {
		return new LessonDTO(
			id        : $id,
			subjectKey: 'inf',
			topic     : 'Урок',
			steps     : $steps,
			authorId  : 1,
			status    : 'publish',
		);
	}

	private function makeVideoStep( string $key, array $payload = array() ): StepDTO {
		return new StepDTO( $key, StepType::Video, $payload );
	}

	private function stubGateAndProgress( StepDTO ...$steps ): void {
		$this->gate->method( 'resolveStep' )->willReturn( GateState::Available );
		$this->progress->method( 'getStepStatuses' )->willReturn( array() );
	}

	// ── buildView ────────────────────────────────────────────────────────────

	public function test_build_view_returns_null_when_lesson_missing(): void {
		$this->lessons->method( 'get' )->willReturn( null );

		$result = $this->service->buildView( 1, $this->makeGroupLesson() );

		self::assertNull( $result );
	}

	public function test_build_view_returns_view_structure(): void {
		$step   = $this->makeVideoStep( 's1', array( 'url' => 'https://example.com/video' ) );
		$lesson = $this->makeLesson( 10, array( $step ) );
		$this->lessons->method( 'get' )->willReturn( $lesson );
		$this->stubGateAndProgress( $step );

		$view = $this->service->buildView( 1, $this->makeGroupLesson( lessonId: 10 ) );

		self::assertNotNull( $view );
		self::assertSame( 10, $view['lesson_id'] );
		self::assertCount( 1, $view['steps'] );
	}

	// ── buildRouteView (Р2.7) ────────────────────────────────────────────────

	public function test_build_route_view_teacher_wraps_with_shell_unlocked(): void {
		$step   = $this->makeVideoStep( 's1', array( 'url' => 'https://example.com/v' ) );
		$lesson = $this->makeLesson( 10, array( $step ) );
		$this->lessons->method( 'get' )->willReturn( $lesson );

		$data = $this->service->buildRouteView( 0, $this->makeGroupLesson( lessonId: 10 ), true );

		self::assertNotNull( $data );
		self::assertSame( 10, $data['view']['lesson_id'] );
		self::assertArrayHasKey( 'shell', $data['view'] );
		self::assertFalse( $data['locked'] );      // teacher — блокировки по времени нет
		self::assertNull( $data['locked_seconds'] );
		self::assertFalse( $data['locked_soon'] );
	}

	public function test_build_route_view_null_when_lesson_missing(): void {
		$this->lessons->method( 'get' )->willReturn( null );

		self::assertNull( $this->service->buildRouteView( 1, $this->makeGroupLesson(), false ) );
	}

	// ── виртуальный шаг «Трансляция» / «Запись занятия» ────────────────────────

	/**
	 * Шаги плеера для занятия группы; у группы задана (или нет) ссылка на трансляцию.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private function liveSteps( GroupLessonDTO $groupLesson, ?string $broadcastUrl = null, bool $teacher = false ): array {
		$step   = $this->makeVideoStep( 's1', array( 'url' => 'https://youtube.com/watch?v=abc' ) );
		$lesson = $this->makeLesson( 10, array( $step ) );
		$this->lessons->method( 'get' )->willReturn( $lesson );
		$this->stubGateAndProgress( $step );
		$this->groups->method( 'findById' )->willReturn( (object) array( 'broadcast_url' => $broadcastUrl ) );

		$view = $teacher ? $this->service->buildTeacherView( $groupLesson ) : $this->service->buildView( 1, $groupLesson );

		return $view['steps'];
	}

	public function test_live_step_during_lesson_shows_group_stream_first(): void {
		$steps = $this->liveSteps( $this->makeGroupLesson( lessonId: 10 ), 'https://stream.example.com/live' );

		self::assertCount( 2, $steps );
		self::assertSame( LessonPlayerService::LIVE_STEP_KEY, $steps[0]['key'] );
		self::assertSame( 'broadcast', $steps[0]['type'] );
		self::assertSame( 'Трансляция', $steps[0]['title'] );
		self::assertTrue( $steps[0]['virtual'] );
		self::assertSame( 'live', $steps[0]['render']['phase'] );
		self::assertSame( 'https://stream.example.com/live', $steps[0]['render']['stream_url'] );
		self::assertSame( 's1', $steps[1]['key'] );
	}

	public function test_live_step_hidden_from_student_without_group_link(): void {
		$steps = $this->liveSteps( $this->makeGroupLesson( lessonId: 10 ), null );

		self::assertCount( 1, $steps );
		self::assertSame( 's1', $steps[0]['key'] );
	}

	public function test_live_step_always_present_for_teacher(): void {
		$steps = $this->liveSteps( $this->makeGroupLesson( lessonId: 10 ), null, true );

		self::assertCount( 2, $steps );
		self::assertSame( LessonPlayerService::LIVE_STEP_KEY, $steps[0]['key'] );
		self::assertSame( '', $steps[0]['render']['stream_url'] );
	}

	public function test_live_step_after_lesson_plays_recording_file(): void {
		$steps = $this->liveSteps(
			$this->makeGroupLesson( lessonId: 10, recordingUrl: 'https://s3.example.com/rec.mp4', recordingLink: 'https://disk.example.com/rec' ),
			'https://stream.example.com/live'
		);

		self::assertSame( 'Запись занятия', $steps[0]['title'] );
		self::assertSame( 'after', $steps[0]['render']['phase'] );
		self::assertSame( 'https://s3.example.com/rec.mp4', $steps[0]['render']['video_url'] );
		// Внешняя ссылка остаётся запасным вариантом на случай сбоя хранилища.
		self::assertSame( 'https://disk.example.com/rec', $steps[0]['render']['record_link'] );
		// Трансляция группы после занятия уже не нужна.
		self::assertSame( '', $steps[0]['render']['stream_url'] );
	}

	public function test_live_step_after_lesson_with_link_only_is_not_embedded(): void {
		$steps = $this->liveSteps( $this->makeGroupLesson( lessonId: 10, recordingLink: 'https://disk.example.com/rec' ) );

		self::assertSame( 'after', $steps[0]['render']['phase'] );
		self::assertSame( '', $steps[0]['render']['video_url'] );
		self::assertSame( 'https://disk.example.com/rec', $steps[0]['render']['record_link'] );
	}

	public function test_held_lesson_without_recording_hides_step_from_student(): void {
		self::assertCount( 1, $this->liveSteps( $this->makeGroupLesson( lessonId: 10, status: 'held' ) ) );
	}

	public function test_held_lesson_without_recording_keeps_step_for_teacher(): void {
		$steps = $this->liveSteps( $this->makeGroupLesson( lessonId: 10, status: 'held' ), null, true );

		self::assertSame( 'Запись занятия', $steps[0]['title'] );
		self::assertSame( '', $steps[0]['render']['video_url'] );
		self::assertSame( '', $steps[0]['render']['record_link'] );
	}

	public function test_non_http_recording_pointer_is_not_shown_to_student(): void {
		// Модуль VideoLibrary выключен: фильтр fs_lms_recording_url — passthrough,
		// указатель s3://… дошёл до рендера — guard не отдаёт его в плеер, и шага у ученика нет.
		$steps = $this->liveSteps( $this->makeGroupLesson( lessonId: 10, recordingUrl: 's3://bucket/videos/kege-1/rec.webm' ) );

		self::assertCount( 1, $steps );
	}

	// ── видео-шаг (Этап 1): больше не подменяется записью занятия ───────────

	public function test_video_ignores_recording_url(): void {
		$step   = $this->makeVideoStep( 's1', array( 'url' => 'https://youtube.com/watch?v=abc' ) );
		$lesson = $this->makeLesson( 10, array( $step ) );
		$this->lessons->method( 'get' )->willReturn( $lesson );
		$this->stubGateAndProgress( $step );

		$groupLesson = $this->makeGroupLesson( lessonId: 10, recordingUrl: 'https://s3.example.com/rec.mp4' );
		$view        = $this->service->buildView( 1, $groupLesson );

		// [0] — виртуальный шаг «Запись занятия», [1] — сам видео-шаг урока: его url запись не подменяет.
		$render = $view['steps'][1]['render'];
		self::assertSame( 'https://youtube.com/watch?v=abc', $render['url'] );
		self::assertArrayNotHasKey( 'recording_slot', $render );
	}

	// ── D21 (T14.12): режим плеера, главы, вложения ─────────────────────────

	public function test_video_mode_native_for_direct_file(): void {
		$step   = $this->makeVideoStep( 's1', array( 'url' => 'https://s3.example.com/lesson/video.mp4' ) );
		$lesson = $this->makeLesson( 10, array( $step ) );
		$this->lessons->method( 'get' )->willReturn( $lesson );
		$this->stubGateAndProgress( $step );

		$render = $this->service->buildView( 1, $this->makeGroupLesson( lessonId: 10 ) )['steps'][0]['render'];

		self::assertSame( 'native', $render['mode'] );
	}

	public function test_video_mode_embed_for_platform_url(): void {
		$step   = $this->makeVideoStep( 's1', array( 'url' => 'https://vk.com/video-1_2' ) );
		$lesson = $this->makeLesson( 10, array( $step ) );
		$this->lessons->method( 'get' )->willReturn( $lesson );
		$this->stubGateAndProgress( $step );

		$render = $this->service->buildView( 1, $this->makeGroupLesson( lessonId: 10 ) )['steps'][0]['render'];

		self::assertSame( 'embed', $render['mode'] );
	}

	public function test_video_render_includes_chapters_and_attachments(): void {
		$GLOBALS['_fs_test_attachment_urls'] = array( 7 => 'http://example.com/uploads/konspekt.pdf' );

		$step = $this->makeVideoStep( 's1', array(
			'url'         => 'https://s3.example.com/v.mp4',
			'chapters'    => array( array( 't' => 72, 'title' => 'range(stop)' ) ),
			'attachments' => array( 7, 999 ), // 999 — без URL, отбрасывается
		) );
		$lesson = $this->makeLesson( 10, array( $step ) );
		$this->lessons->method( 'get' )->willReturn( $lesson );
		$this->stubGateAndProgress( $step );

		$render = $this->service->buildView( 1, $this->makeGroupLesson( lessonId: 10 ) )['steps'][0]['render'];

		self::assertSame( array( array( 't' => 72, 'title' => 'range(stop)' ) ), $render['chapters'] );
		self::assertCount( 1, $render['attachments'] );
		self::assertSame( 7, $render['attachments'][0]['id'] );
		self::assertSame( 'konspekt.pdf', $render['attachments'][0]['title'] );
		self::assertSame( 'PDF', $render['attachments'][0]['ext'] );

		unset( $GLOBALS['_fs_test_attachment_urls'] );
	}

	public function test_video_render_includes_provider_field(): void {
		$step   = $this->makeVideoStep( 's1', array(
			'url'      => 'https://vimeo.com/123',
			'provider' => 'vimeo',
		) );
		$lesson = $this->makeLesson( 10, array( $step ) );
		$this->lessons->method( 'get' )->willReturn( $lesson );
		$this->stubGateAndProgress( $step );

		$view   = $this->service->buildView( 1, $this->makeGroupLesson( lessonId: 10 ) );
		$render = $view['steps'][0]['render'];

		self::assertSame( 'vimeo', $render['provider'] );
	}

	// ── Контрольная-шаг (T14.14): мета карточки + ссылка на attempt-флоу ────

	public function test_assessment_render_returns_meta_and_url(): void {
		$step   = new StepDTO( 'a1', StepType::Assessment, array( 'ref' => 88 ) );
		$lesson = $this->makeLesson( 10, array( $step ) );
		$this->lessons->method( 'get' )->willReturn( $lesson );
		$this->stubGateAndProgress( $step );

		fs_test_seed_post( array( 'ID' => 88, 'post_type' => 'inf_assessments', 'post_title' => 'КР по циклам' ), array() );
		$this->assessments->method( 'get' )->with( 88 )->willReturn( new \Inc\DTO\Assessment\AssessmentDTO(
			id             : 88,
			subjectKey     : 'inf',
			title          : 'КР по циклам',
			taskIds        : array( 1, 2, 3 ),
			timeLimit      : 45,
			attemptsAllowed: 2,
			passScore      : 0.0,
			scoringPolicy  : \Inc\Enums\Assessment\ScoringPolicy::Highest,
			status         : 'publish',
			kind           : \Inc\Enums\Assessment\AssessmentKind::Control,
			taskPoints     : array(),
			scoreMap       : array(),
		) );

		$render = $this->service->buildView( 1, $this->makeGroupLesson( lessonId: 10 ) )['steps'][0]['render'];

		self::assertSame( 'КР по циклам', $render['title'] );
		self::assertSame( 45, $render['time_limit_min'] );
		self::assertSame( 2, $render['max_attempts'] );
		self::assertSame( 3, $render['task_count'] );
		self::assertNotSame( '', $render['url'] );
	}

	public function test_assessment_render_hides_unpublished(): void {
		$step   = new StepDTO( 'a1', StepType::Assessment, array( 'ref' => 88 ) );
		$lesson = $this->makeLesson( 10, array( $step ) );
		$this->lessons->method( 'get' )->willReturn( $lesson );
		$this->stubGateAndProgress( $step );
		$this->assessments->method( 'get' )->willReturn( null );

		$render = $this->service->buildView( 1, $this->makeGroupLesson( lessonId: 10 ) )['steps'][0]['render'];

		self::assertSame( '', $render['url'] );
	}

	// ── Work-шаг (D19, T14.9): задачи работы + мета + текущая сдача ─────────

	/**
	 * Контекст work-шага: работа 55 с задачами 71, 72 (choice с эталоном в мете).
	 */
	private function arrangeWorkStep( array $points = array() ): GroupLessonDTO {
		$step   = new StepDTO( 'w1', StepType::Work, array( 'ref' => 55 ) );
		$lesson = $this->makeLesson( 10, array( $step ) );
		$this->lessons->method( 'get' )->willReturn( $lesson );
		$this->stubGateAndProgress( $step );

		$this->works->method( 'get' )->with( 55 )->willReturn( new \Inc\DTO\Course\WorkDTO(
			id          : 55,
			subjectKey  : 'inf',
			title       : 'Работа №2 «Циклы»',
			taskPoints  : $points,
			workType    : \Inc\Enums\Course\WorkType::Practice,
			itemIds     : array( 71, 72 ),
			instructions: 'Решите все задачи.',
			authorId    : 1,
			status      : 'publish',
		) );

		$this->posts->method( 'get' )->willReturnCallback(
			static fn( int $id ) => new \WP_Post( array( 'ID' => $id, 'post_title' => "Задача {$id}" ) )
		);
		$this->posts->method( 'getMeta' )->willReturn( array(
			'task_condition' => 'Сколько итераций?',
			'task_options'   => array(
				'multiple' => false,
				'options'  => array(
					array( 'id' => 'o1', 'text' => 'Три', 'correct' => false ),
					array( 'id' => 'o2', 'text' => 'Пять', 'correct' => true ),
				),
			),
		) );
		$this->templateResolver->method( 'resolveEnum' )->willReturn( \Inc\Enums\Subject\TaskTemplate::Choice );
		$this->checkerRegistry->method( 'has' )->willReturn( true );

		return $this->makeGroupLesson( lessonId: 10 );
	}

	public function test_work_render_returns_tasks_without_answers(): void {
		$groupLesson = $this->arrangeWorkStep();
		$this->submissionService->method( 'getSubmissionsForView' )->willReturn( array() );

		$render = $this->service->buildView( 1, $groupLesson )['steps'][0]['render'];

		self::assertTrue( $render['work_found'] );
		self::assertSame( 'Работа №2 «Циклы»', $render['title'] );
		self::assertSame( 2, $render['task_count'] );
		self::assertSame( 2, $render['total_points'] );
		self::assertNull( $render['submission'] );
		self::assertCount( 2, $render['tasks'] );

		$task = $render['tasks'][0];
		self::assertSame( 71, $task['task_id'] );
		self::assertSame( 'choice', $task['widget_data']['type'] );
		// Эталонные ответы не покидают сервер: у опций только id и text.
		foreach ( $task['widget_data']['options'] as $option ) {
			self::assertSame( array( 'id', 'text' ), array_keys( $option ) );
		}
	}

	public function test_work_render_includes_current_submission(): void {
		$groupLesson = $this->arrangeWorkStep();

		$aggregate = $this->submissionRow( 1, null, '{"71":{"verdict":"correct","score":1,"maxScore":1}}', 'submitted', 1.0, 2.0 );
		$perTask   = $this->submissionRow( 2, 71, '["o2"]', 'submitted', 1.0, 1.0 );
		$this->submissionService->method( 'getSubmissionsForView' )->with( 1, 1 )
			->willReturn( array( $aggregate, $perTask ) );

		$render = $this->service->buildView( 1, $groupLesson )['steps'][0]['render'];

		self::assertNotNull( $render['submission'] );
		self::assertSame( 'submitted', $render['submission']['status'] );
		self::assertSame( 1.0, $render['submission']['score'] );
		self::assertArrayHasKey( '71', $render['submission']['verdicts'] );
		self::assertArrayHasKey( 71, $render['task_results'] );
		self::assertSame( '["o2"]', $render['task_results'][71]['answer'] );
	}

	public function test_repeated_work_opens_with_earlier_answers_and_full_work_maximum(): void {
		$groupLesson = $this->arrangeWorkStep();
		$aggregate = $this->submissionRow( 1, null, '{"71":{"verdict":"correct","score":1,"maxScore":1}}', 'graded', 1.0, 1.0 );
		$answer = $this->submissionRow( 2, 71, '["o2"]', 'graded', 1.0, 1.0 );
		$this->submissionService->method( 'continuedWorkFacts' )->with( 1, 1, 55 )->willReturn( array(
			'source_id' => 4,
			'latest' => $aggregate,
			'verdicts' => json_decode( $aggregate->answerText, true ),
			'tasks' => array( 71 => $answer ),
			'submitted_at' => $aggregate->submittedAt,
		) );
		$this->submissionService->method( 'lockedTaskIds' )->willReturn( array( 71 ) );

		$render = $this->service->buildView( 1, $groupLesson )['steps'][0]['render'];

		self::assertTrue( $render['continued_work'] );
		self::assertTrue( $render['resume_work'] );
		self::assertSame( 1, $render['submission']['score'] );
		self::assertSame( 2, $render['submission']['max_score'] );
		self::assertSame( array( 71 ), $render['locked_task_ids'] );
		self::assertSame( '["o2"]', $render['task_results'][71]['answer'] );
		self::assertArrayNotHasKey( 72, $render['task_results'] );
	}


	public function test_work_render_shows_configured_task_points_without_revealing_correct_answers(): void {
		$groupLesson = $this->arrangeWorkStep( array( 71 => 2, 72 => 5 ) );
		$this->submissionService->method( 'getSubmissionsForView' )->willReturn( array() );
		$render = $this->service->buildView( 1, $groupLesson )['steps'][0]['render'];
		self::assertSame( 7, $render['total_points'] );
		self::assertSame( array( 2, 5 ), array_column( $render['tasks'], 'max_score' ) );
		foreach ( $render['tasks'] as $task ) {
			self::assertArrayNotHasKey( 'solution', $task );
			foreach ( $task['widget_data']['options'] as $option ) {
				self::assertSame( array( 'id', 'text' ), array_keys( $option ) );
			}
		}
	}

	public function test_work_render_uses_submitted_maximum_snapshot_when_editor_points_changed(): void {
		$groupLesson = $this->arrangeWorkStep( array( 71 => 50, 72 => 5 ) );
		$aggregate = $this->submissionRow( 1, null, '{"71":{"verdict":"correct","score":2,"maxScore":2}}', 'graded', 2.0, 7.0 );
		$perTask = $this->submissionRow( 2, 71, '["o2"]', 'graded', 2.0, 2.0 );
		$this->submissionService->method( 'getSubmissionsForView' )->willReturn( array( $aggregate, $perTask ) );
		$render = $this->service->buildView( 1, $groupLesson )['steps'][0]['render'];
		self::assertSame( 7, $render['total_points'] );
		self::assertSame( 2.0, $render['tasks'][0]['max_score'] );
		self::assertSame( 5, $render['tasks'][1]['max_score'] );
		self::assertSame( 2.0, $render['submission']['score'] );
		self::assertSame( 7.0, $render['submission']['max_score'] );
	}

	public function test_work_render_handles_missing_work(): void {
		$step   = new StepDTO( 'w1', StepType::Work, array( 'ref' => 999 ) );
		$lesson = $this->makeLesson( 10, array( $step ) );
		$this->lessons->method( 'get' )->willReturn( $lesson );
		$this->stubGateAndProgress( $step );
		$this->works->method( 'get' )->willReturn( null );

		$render = $this->service->buildView( 1, $this->makeGroupLesson( lessonId: 10 ) )['steps'][0]['render'];

		self::assertFalse( $render['work_found'] );
	}

	private function submissionRow( int $id, ?int $taskId, string $answerText, string $status, float $score, float $maxScore ): \Inc\DTO\Course\SubmissionDTO {
		return new \Inc\DTO\Course\SubmissionDTO(
			id             : $id,
			studentPersonId: 1,
			groupLessonId  : 1,
			workId         : 55,
			workType       : \Inc\Enums\Course\WorkType::Practice,
			taskId         : $taskId,
			answerText     : $answerText,
			attachmentId   : null,
			dueAt          : null,
			status         : \Inc\Enums\Course\SubmissionStatus::from( $status ),
			score          : $score,
			maxScore       : $maxScore,
			feedback       : null,
			gradedByUserId : null,
			submittedAt    : '2026-07-01 10:00:00',
			gradedAt       : null,
			createdAt      : '2026-07-01 10:00:00',
			updatedAt      : '2026-07-01 10:00:00',
		);
	}

	// ── D20 (T14.8): эталон в render-данных task-шага после исчерпания ──────

	/**
	 * Контекст task-шага: задача 77 (choice, авто-проверка), лимит 2 попытки.
	 *
	 * @param \Inc\DTO\Task\TaskAttemptDTO[] $attempts
	 */
	private function arrangeTaskStep( array $attempts ): GroupLessonDTO {
		$step   = new StepDTO( 's1', StepType::Task, array( 'ref' => 77 ) );
		$lesson = $this->makeLesson( 10, array( $step ) );
		$this->lessons->method( 'get' )->willReturn( $lesson );
		$this->stubGateAndProgress( $step );

		$this->posts->method( 'get' )->with( 77 )->willReturn( new \WP_Post( array( 'ID' => 77 ) ) );
		$this->posts->method( 'getMeta' )->willReturn( array() );
		$this->templateResolver->method( 'resolveEnum' )->willReturn( \Inc\Enums\Subject\TaskTemplate::Choice );
		$this->checkerRegistry->method( 'has' )->willReturn( true );
		$this->settingsResolver->method( 'resolve' )
			->willReturn( new \Inc\DTO\Course\StepSettingsDTO( maxAttempts: 2 ) );
		$this->taskAttempts->method( 'listByStep' )->willReturn( $attempts );

		return $this->makeGroupLesson( lessonId: 10 );
	}

	private function attempt( int $number, bool $correct ): \Inc\DTO\Task\TaskAttemptDTO {
		return \Inc\DTO\Task\TaskAttemptDTO::fromArray( array(
			'id'                => $number,
			'student_person_id' => 1,
			'group_lesson_id'   => 1,
			'step_key'          => 's1',
			'task_id'           => 77,
			'attempt_number'    => $number,
			'is_correct'        => $correct ? 1 : 0,
			'created_at'        => '2026-01-01 00:00:00',
		) );
	}

	public function test_task_render_includes_correct_answer_when_exhausted_and_failed(): void {
		$groupLesson = $this->arrangeTaskStep( array( $this->attempt( 1, false ), $this->attempt( 2, false ) ) );
		$this->correctAnswers->method( 'resolve' )->with( 77 )->willReturn( 'Вариант Б' );
		$this->correctAnswers->method( 'choiceCorrectIds' )->with( 77 )->willReturn( array( 'o2' ) );

		$render = $this->service->buildView( 1, $groupLesson )['steps'][0]['render'];

		self::assertSame( 'Вариант Б', $render['correct_answer'] );
		self::assertSame( array( 'o2' ), $render['correct_answer_ids'] );
	}

	public function test_task_render_hides_correct_answer_while_attempts_remain(): void {
		$groupLesson = $this->arrangeTaskStep( array( $this->attempt( 1, false ) ) );
		$this->correctAnswers->expects( $this->never() )->method( 'resolve' );

		$render = $this->service->buildView( 1, $groupLesson )['steps'][0]['render'];

		self::assertArrayNotHasKey( 'correct_answer', $render );
	}

	public function test_task_render_hides_correct_answer_when_solved(): void {
		// Попытки формально исчерпаны, но среди них есть верная — шаг completed, эталон не нужен.
		$groupLesson = $this->arrangeTaskStep( array( $this->attempt( 1, false ), $this->attempt( 2, true ) ) );
		$this->correctAnswers->expects( $this->never() )->method( 'resolve' );

		$render = $this->service->buildView( 1, $groupLesson )['steps'][0]['render'];

		self::assertArrayNotHasKey( 'correct_answer', $render );
	}

	// ── Teacher-режим (Этап 2, ★): без ученика — гейт открыт, прогресс не читается ──

	public function test_build_teacher_view_returns_null_when_lesson_missing(): void {
		$this->lessons->method( 'get' )->willReturn( null );

		self::assertNull( $this->service->buildTeacherView( $this->makeGroupLesson() ) );
	}

	public function test_build_teacher_view_opens_gate_and_skips_progress_reads(): void {
		$step   = $this->makeVideoStep( 's1', array( 'url' => 'https://example.com/video' ) );
		$lesson = $this->makeLesson( 10, array( $step ) );
		$this->lessons->method( 'get' )->willReturn( $lesson );

		// Teacher-режим не читает и не пишет прогресс/гейт ученика.
		$this->gate->expects( $this->never() )->method( 'resolveStep' );
		$this->progress->expects( $this->never() )->method( 'getStepStatuses' );
		$this->progress->expects( $this->never() )->method( 'markViewed' );
		$this->progress->expects( $this->never() )->method( 'markCompleted' );

		$view = $this->service->buildTeacherView( $this->makeGroupLesson( lessonId: 10 ) );

		self::assertNotNull( $view );
		self::assertSame( 10, $view['lesson_id'] );
		self::assertSame( 'available', $view['steps'][0]['gate'] );
		self::assertSame( 'available', $view['steps'][0]['status'] );
	}

	public function test_build_teacher_view_task_step_has_no_attempts_for_person_zero(): void {
		// arrangeTaskStep стабит taskAttempts->listByStep(...) пустым списком для
		// любого вызова — для studentPersonId=0 реальных попыток и не существует.
		$groupLesson = $this->arrangeTaskStep( array() );
		$this->correctAnswers->method( 'resolve' )->willReturn( null );

		$render = $this->service->buildTeacherView( $groupLesson )['steps'][1]['render']; // [0] — виртуальный шаг «Трансляция»

		self::assertSame( 0, $render['attempts_used'] );
		// Ученический канал эталона (D20) в teacher-режиме не используется —
		// эталон приходит отдельным ключом `solution` (см. ниже).
		self::assertArrayNotHasKey( 'correct_answer', $render );
	}

	// ── «Показать решение» (З1): эталон в teacher-режиме ────────────────────

	public function test_teacher_view_task_step_includes_solution(): void {
		$groupLesson = $this->arrangeTaskStep( array() );
		$this->correctAnswers->method( 'resolve' )->with( 77 )->willReturn( 'Вариант Б' );

		$render = $this->service->buildTeacherView( $groupLesson )['steps'][1]['render']; // [0] — виртуальный шаг «Трансляция»

		self::assertSame( 'Вариант Б', $render['solution']['answer'] );
		self::assertSame( '', $render['solution']['html'] );
	}

	public function test_teacher_view_task_solution_absent_when_manual_template_has_no_answer(): void {
		// Ручной шаблон (код/файл/развёрнутый): эталона нет и поля «Решение» тоже.
		$groupLesson = $this->arrangeTaskStep( array() );
		$this->correctAnswers->method( 'resolve' )->willReturn( null );

		$render = $this->service->buildTeacherView( $groupLesson )['steps'][1]['render']; // [0] — виртуальный шаг «Трансляция»

		self::assertArrayNotHasKey( 'solution', $render );
	}

	public function test_student_view_task_step_never_includes_solution(): void {
		$groupLesson = $this->arrangeTaskStep( array( $this->attempt( 1, false ), $this->attempt( 2, false ) ) );
		$this->correctAnswers->method( 'resolve' )->willReturn( 'Вариант Б' );
		$this->correctAnswers->method( 'choiceCorrectIds' )->willReturn( array( 'o2' ) );

		$render = $this->service->buildView( 1, $groupLesson )['steps'][0]['render'];

		// Ученику эталон приходит только штатным каналом D20 — ключа `solution` нет.
		self::assertArrayNotHasKey( 'solution', $render );
		self::assertSame( 'Вариант Б', $render['correct_answer'] );
	}

	public function test_teacher_view_work_step_includes_solution_per_task(): void {
		$groupLesson = $this->arrangeWorkStep();
		$this->correctAnswers->method( 'resolve' )->willReturn( 'Пять' );

		$render = $this->service->buildTeacherView( $groupLesson )['steps'][1]['render']; // [0] — виртуальный шаг «Трансляция»

		self::assertSame( 'Пять', $render['tasks'][0]['solution']['answer'] );
		// Мета задачи из ответа не утекает — только собранный эталон.
		self::assertArrayNotHasKey( 'meta', $render['tasks'][0] );
	}

	public function test_student_view_work_step_never_includes_solution(): void {
		$groupLesson = $this->arrangeWorkStep();
		$this->submissionService->method( 'getSubmissionsForView' )->willReturn( array() );
		$this->correctAnswers->method( 'resolve' )->willReturn( 'Пять' );

		$render = $this->service->buildView( 1, $groupLesson )['steps'][0]['render'];

		self::assertArrayNotHasKey( 'solution', $render['tasks'][0] );
	}
}
