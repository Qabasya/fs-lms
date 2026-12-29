<?php

declare( strict_types=1 );

namespace Unit\Callbacks\Course;

use Inc\Callbacks\Course\LessonCallbacks;
use Inc\Managers\Course\LessonManager;
use Inc\Managers\Wp\PostManager;
use Inc\Managers\Wp\TermManager;
use Inc\Services\Course\LessonAuthoringService;
use Inc\Services\Course\LessonVisibilityService;
use Inc\Services\Task\TaskBundleService;
use PHPUnit\Framework\TestCase;

/**
 * Покрытие AJAX-коллбека переноса шага между уроками (T1.5.5).
 */
class LessonCallbacksTest extends TestCase {

	private LessonCallbacks $callbacks;
	private LessonManager   $lessons;

	protected function setUp(): void {
		parent::setUp();
		fs_test_reset_posts();
		fs_test_reset_ajax();
		$posts           = new PostManager();
		$this->lessons   = new LessonManager( $posts );
		$access = $this->getMockBuilder( \Inc\Services\Course\CourseMaterialAccessService::class )
			->setConstructorArgs( array( $posts, new \Inc\Managers\Course\CourseManager( $posts ),
				$this->createStub( \Inc\Services\Course\ContentUsageService::class ),
				$this->createStub( \Inc\Services\Course\CourseAuthorAccessService::class ) ) )
			->onlyMethods( array( 'canReadMaterial', 'canEditLesson', 'canLinkMaterial' ) )->getMock();
		$access->method( 'canReadMaterial' )->willReturn( true );
		$access->method( 'canLinkMaterial' )->willReturn( true );
		$access->method( 'canEditLesson' )->willReturn( true );
		$this->callbacks = new LessonCallbacks(
			new LessonAuthoringService(
				$posts,
				$this->lessons,
				new \Inc\Services\Template\TemplateRegistry(),
				new TaskBundleService( $posts, $this->createMock( TermManager::class ) ),
				new \Inc\Managers\Assessment\AssessmentManager( $posts ),
				$access
			),
			$this->lessons,
			$this->createMock( LessonVisibilityService::class ),
			$access,
		);
	}

	private function seedLesson( int $id, string $subject, array $stepKeys ): void {
		$steps = array_map(
			static fn ( string $k ): array => array( 'key' => $k, 'type' => 'text', 'payload' => array( 'title' => $k ) ),
			$stepKeys
		);
		fs_test_seed_post(
			array( 'ID' => $id, 'post_type' => $subject . '_lessons', 'post_title' => 'Урок ' . $id ),
			array( 'fs_lms_meta' => array( 'steps' => $steps ) )
		);
	}

	private function stepKeys( int $id ): array {
		return array_map( static fn ( $s ): string => $s->key, $this->lessons->get( $id )->steps );
	}

	public function test_create_task_draft_returns_id_and_creates_subject_task(): void {
		$_POST = array( 'subject_key' => 'inf', 'title' => 'Задача' );

		$r = fs_test_capture_json( fn() => $this->callbacks->ajaxCreateTaskDraft() );

		self::assertTrue( $r->success );
		self::assertGreaterThan( 0, $r->payload['id'] );
		self::assertSame( 'inf_tasks', get_post( $r->payload['id'] )->post_type );
	}

	public function test_create_assessment_draft_returns_id(): void {
		$_POST = array( 'subject_key' => 'inf', 'title' => 'КР' );

		$r = fs_test_capture_json( fn() => $this->callbacks->ajaxCreateAssessmentDraft() );

		self::assertTrue( $r->success );
		self::assertSame( 'inf_assessments', get_post( $r->payload['id'] )->post_type );
	}

	public function test_create_article_draft_returns_id(): void {
		$_POST = array( 'subject_key' => 'inf', 'title' => 'Материал' );

		$r = fs_test_capture_json( fn() => $this->callbacks->ajaxCreateArticleDraft() );

		self::assertTrue( $r->success );
		self::assertSame( 'inf_articles', get_post( $r->payload['id'] )->post_type );
	}

	public function test_create_task_draft_missing_subject_errors(): void {
		$_POST = array();

		self::assertFalse( fs_test_capture_json( fn() => $this->callbacks->ajaxCreateTaskDraft() )->success );
	}

	public function test_step_save_does_not_replace_a_concurrently_renamed_lesson(): void {
		$this->seedLesson( 5, 'inf', array( 's1' ) );
		$previous = $this->lessons->get( 5 );
		wp_update_post( array( 'ID' => 5, 'post_title' => 'Исправленное имя' ) );
		self::assertTrue( $this->lessons->saveSteps( 5, $previous, $previous->stepsRevision() ) );
		self::assertSame( 'Исправленное имя', $this->lessons->get( 5 )->topic );
	}

	public function test_step_compare_and_swap_rejects_a_write_between_read_and_update(): void {
		$this->seedLesson( 5, 'inf', array( 's1' ) );
		$posts = $this->getMockBuilder( PostManager::class )->onlyMethods( array( 'updateMetaChecked' ) )->getMock();
		$posts->expects( self::once() )->method( 'updateMetaChecked' )->willReturnCallback(
			static function ( int $id, string $key, mixed $next, mixed $previous ): bool {
				update_post_meta( $id, $key, array( 'steps' => array( array( 'key' => 'other', 'type' => 'text', 'payload' => array() ) ) ) );
				return update_metadata( 'post', $id, $key, $next, $previous );
			}
		);
		$manager = new LessonManager( $posts );
		$old = $manager->get( 5 );
		$replacement = \Inc\DTO\Course\LessonDTO::fromArray( array_replace( $old->toArray(), array( 'steps' => array() ) ) );
		try {
			$manager->saveSteps( 5, $replacement, $old->stepsRevision() );
			self::fail( 'Concurrent edit must not be overwritten.' );
		} catch ( \InvalidArgumentException $expected ) {
			self::assertSame( array( 'other' ), $this->stepKeys( 5 ) );
		}
	}

	public function test_save_lesson_steps_rejects_stale_revision(): void {
		$this->seedLesson( 5, 'inf', array( 's1' ) );
		$revision = $this->lessons->get( 5 )->stepsRevision();
		$_POST = array(
			'lesson_id' => '5',
			'subject_key' => 'inf',
			'expected_steps_revision' => $revision,
			'steps' => array( array( 'key' => 's2', 'type' => 'text', 'payload' => array( 'title' => 'New text' ) ) ),
		);
		$saved = fs_test_capture_json( fn() => $this->callbacks->ajaxSaveLessonSteps() );
		self::assertTrue( $saved->success );
		self::assertSame( $this->lessons->get( 5 )->stepsRevision(), $saved->payload['steps_revision'] );
		self::assertNotSame( $revision, $saved->payload['steps_revision'] );
		$_POST['steps'][0]['key'] = 's3';
		self::assertFalse( fs_test_capture_json( fn() => $this->callbacks->ajaxSaveLessonSteps() )->success );
		self::assertSame( array( 's2' ), $this->stepKeys( 5 ) );
	}

	public function test_save_lesson_steps_drops_legacy_needs_review_flag(): void {
		$this->seedLesson( 5, 'inf', array( 's1' ) );
		$_POST = array(
			'lesson_id'   => '5',
			'subject_key' => 'inf',
			'steps'       => array(
				array( 'key' => 's1', 'type' => 'text', 'payload' => array( 'title' => 'A', 'content' => 'B', 'needs_review' => '1' ) ),
				array( 'key' => 's2', 'type' => 'text', 'payload' => array( 'title' => 'C', 'content' => 'D' ) ),
			),
		);

		$r = fs_test_capture_json( fn() => $this->callbacks->ajaxSaveLessonSteps() );

		self::assertTrue( $r->success );
		$steps = $this->lessons->get( 5 )->steps;
		self::assertArrayNotHasKey( 'needs_review', $steps[0]->payload ); // метка «дубликат» снята: старые данные чистятся при сохранении
		self::assertArrayNotHasKey( 'needs_review', $steps[1]->payload );
	}

	public function test_save_lesson_steps_persists_work_type_of_work_step(): void {
		// Шаг-работа без ссылки помнит тип: по нему «Добавить новую» подставляет название.
		$this->seedLesson( 5, 'inf', array( 'old' ) );
		$_POST = array(
			'lesson_id'   => '5',
			'subject_key' => 'inf',
			'steps'       => array(
				array( 'key' => 's1', 'type' => 'work', 'work_type' => 'survey', 'payload' => array( 'ref' => '0' ) ),
				array( 'key' => 's2', 'type' => 'work', 'work_type' => 'bogus', 'payload' => array( 'ref' => '0' ) ),
				array( 'key' => 's3', 'type' => 'text', 'work_type' => 'survey', 'payload' => array( 'title' => 'C' ) ),
			),
		);

		$r = fs_test_capture_json( fn() => $this->callbacks->ajaxSaveLessonSteps() );

		self::assertTrue( $r->success );
		$steps = $this->lessons->get( 5 )->steps;
		self::assertSame( 'survey', $steps[0]->workType );
		self::assertSame( '', $steps[1]->workType );
		self::assertSame( '', $steps[2]->workType );
	}

	public function test_save_lesson_steps_persists_video_chapters_and_attachments(): void {
		// D21 (T14.12): главы и вложения видео-шага переживают sanitizeStep —
		// сортировка по времени, отброс пустых строк, только int-id вложений.
		$this->seedLesson( 5, 'inf', array( 's1' ) );
		$_POST = array(
			'lesson_id'   => '5',
			'subject_key' => 'inf',
			'steps'       => array(
				array(
					'key'     => 's1',
					'type'    => 'video',
					'payload' => array(
						'title'       => 'Видео',
						'url'         => 'https://s3.example.com/v.mp4',
						'chapters'    => array(
							array( 't' => '220', 'title' => 'Шаг и отсчёт' ),
							array( 't' => '0', 'title' => 'Зачем range()' ),
							array( 't' => '0', 'title' => '' ), // пустая строка — отброс
						),
						'attachments' => array( '7', 'мусор', '0', 9 ),
					),
				),
			),
		);

		$r = fs_test_capture_json( fn() => $this->callbacks->ajaxSaveLessonSteps() );

		self::assertTrue( $r->success );
		$payload = $this->lessons->get( 5 )->steps[0]->payload;
		self::assertSame(
			array(
				array( 't' => 0, 'title' => 'Зачем range()' ),
				array( 't' => 220, 'title' => 'Шаг и отсчёт' ),
			),
			$payload['chapters']
		);
		self::assertSame( array( 7, 9 ), $payload['attachments'] );
	}

	public function test_save_lesson_steps_drops_broadcast_step(): void {
		// Шаг «Трансляция» в уроке не хранится: ссылку держит группа, шаг строит плеер.
		$this->seedLesson( 5, 'inf', array( 's1' ) );
		$_POST = array(
			'lesson_id'   => '5',
			'subject_key' => 'inf',
			'steps'       => array(
				array(
					'key'     => 's1',
					'type'    => 'broadcast',
					'payload' => array(
						'title'      => 'Трансляция занятия',
						'stream_url' => 'https://stream.example.com/live',
					),
				),
			),
		);

		$r = fs_test_capture_json( fn() => $this->callbacks->ajaxSaveLessonSteps() );

		self::assertTrue( $r->success );
		self::assertSame( array(), $this->lessons->get( 5 )->steps );
	}

	public function test_save_lesson_steps_rejects_more_than_max(): void {
		$this->seedLesson( 5, 'inf', array( 's1' ) );
		$steps = array();
		for ( $i = 1; $i <= 21; $i++ ) {
			$steps[] = array( 'key' => 's' . $i, 'type' => 'text', 'payload' => array( 'title' => 'T' . $i ) );
		}
		$_POST = array( 'lesson_id' => '5', 'subject_key' => 'inf', 'steps' => $steps );

		$r = fs_test_capture_json( fn() => $this->callbacks->ajaxSaveLessonSteps() );

		self::assertFalse( $r->success );
		self::assertCount( 1, $this->lessons->get( 5 )->steps ); // урок не перезаписан
	}

	public function test_save_lesson_steps_accepts_exactly_max(): void {
		$this->seedLesson( 5, 'inf', array( 's1' ) );
		$steps = array();
		for ( $i = 1; $i <= 20; $i++ ) {
			$steps[] = array( 'key' => 's' . $i, 'type' => 'text', 'payload' => array( 'title' => 'T' . $i ) );
		}
		$_POST = array( 'lesson_id' => '5', 'subject_key' => 'inf', 'steps' => $steps );

		$r = fs_test_capture_json( fn() => $this->callbacks->ajaxSaveLessonSteps() );

		self::assertTrue( $r->success );
		self::assertSame( 20, $r->payload['count'] );
	}
}
