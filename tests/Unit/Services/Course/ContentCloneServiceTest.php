<?php

declare( strict_types=1 );

namespace Unit\Services\Course;

use FakeWpdb;
use Inc\Enums\Wp\PostMetaName;
use Inc\Managers\Assessment\AssessmentManager;
use Inc\Managers\Course\CourseManager;
use Inc\Managers\Course\LessonManager;
use Inc\Managers\Wp\PostManager;
use Inc\Managers\Course\WorkManager;
use Inc\Repositories\WPDBRepositories\GroupLessonRepository;
use Inc\Services\Course\ContentCloneService;
use PHPUnit\Framework\TestCase;

class ContentCloneServiceTest extends TestCase {

	private PostManager           $posts;
	private LessonManager         $lessons;
	private WorkManager           $works;
	private CourseManager         $courses;
	private AssessmentManager     $assessments;
	private FakeWpdb              $wpdb;
	private GroupLessonRepository $groupLessons;
	private ContentCloneService   $service;
	private \Inc\Managers\Wp\MediaManager $media;
	private $groups;
	private $materialAccess;
	private $authorAccess;
	private \Inc\Services\Template\TemplateResolver $templates;
	private \Inc\Repositories\OptionsRepositories\MetaBoxRepository $metaboxes;
	private ?\Inc\Enums\Course\CourseAuthorAccess $courseMode = \Inc\Enums\Course\CourseAuthorAccess::Owner;
	private bool $shareLesson = true;

	protected function setUp(): void {
		parent::setUp();
		fs_test_reset_posts();

		$this->posts        = new PostManager();
		$this->lessons      = new LessonManager( $this->posts );
		$this->works        = new WorkManager( $this->posts );
		$this->courses      = new CourseManager( $this->posts );
		$this->assessments  = new AssessmentManager( $this->posts );
		$this->wpdb         = new FakeWpdb();
		$this->groupLessons = new GroupLessonRepository( $this->wpdb );

		$this->media = $this->createMock( \Inc\Managers\Wp\MediaManager::class );
		$this->groups = $this->createStub( \Inc\Repositories\WPDBRepositories\GroupsRepository::class );
		$this->groups->method( 'withCourseTransaction' )->willReturnCallback( static fn( int $id, callable $operation ) => $operation() );
		$this->materialAccess = $this->createMock( \Inc\Services\Course\CourseMaterialAccessService::class );
		$this->materialAccess->method( 'canReadMaterial' )->willReturn( true );
		$this->materialAccess->method( 'canReadLesson' )->willReturn( true );
		$this->materialAccess->method( 'canShareLesson' )->willReturnCallback( fn() => $this->shareLesson );
		$this->authorAccess = $this->createMock( \Inc\Services\Course\CourseAuthorAccessService::class );
		$this->authorAccess->method( 'mode' )->willReturnCallback( fn() => $this->courseMode );
		$this->metaboxes = $this->createStub( \Inc\Repositories\OptionsRepositories\MetaBoxRepository::class );
		$this->templates = new \Inc\Services\Template\TemplateResolver( $this->metaboxes, $this->posts );
		$this->service = new ContentCloneService(
			$this->posts,
			$this->lessons,
			$this->works,
			$this->courses,
			$this->assessments,
			$this->groupLessons,
			new \Inc\Repositories\OptionsRepositories\SubjectRepository(),
			$this->createStub( \Inc\Managers\Wp\TermManager::class ),
			new \Inc\Services\Task\TaskFileCopyService( new \Inc\Services\Task\TaskBulkFileService(), $this->media ),
			$this->groups,
			$this->materialAccess,
			$this->authorAccess,
			$this->templates,
		);
	}

	// ── cloneLesson ─────────────────────────────────────────────────────────

	public function test_clone_lesson_returns_zero_for_missing(): void {
		$result = $this->service->cloneLesson( 999 );
		self::assertSame( 0, $result );
	}

	public function test_clone_lesson_creates_new_post_with_copy_suffix(): void {
		fs_test_seed_post(
			array( 'ID' => 1, 'post_type' => 'inf_lessons', 'post_title' => 'Введение', 'post_status' => 'publish' ),
			array( PostMetaName::Meta->value => array( 'steps' => array() ) )
		);

		$newId = $this->service->cloneLesson( 1 );

		self::assertGreaterThan( 0, $newId );
		self::assertNotSame( 1, $newId );

		$cloned = $this->lessons->get( $newId );
		self::assertNotNull( $cloned );
		self::assertSame( 'Введение (копия)', $cloned->topic );
		self::assertSame( 'draft', $cloned->status );
	}

	public function test_clone_lesson_copies_steps(): void {
		$steps = array(
			array( 'key' => 's1', 'type' => 'text', 'payload' => array( 'content' => 'Hello' ) ),
			array( 'key' => 's2', 'type' => 'video', 'payload' => array( 'url' => 'https://example.com' ) ),
		);
		fs_test_seed_post(
			array( 'ID' => 2, 'post_type' => 'inf_lessons', 'post_title' => 'Урок', 'post_status' => 'publish' ),
			array( PostMetaName::Meta->value => array( 'steps' => $steps ) )
		);

		$newId  = $this->service->cloneLesson( 2 );
		$cloned = $this->lessons->get( $newId );

		self::assertCount( 2, $cloned->steps );
		self::assertSame( 's1', $cloned->steps[0]->key );
		self::assertSame( 's2', $cloned->steps[1]->key );
	}

	public function test_clone_lesson_drops_legacy_broadcast_step(): void {
		fs_test_seed_post(
			array( 'ID' => 4, 'post_type' => 'inf_lessons', 'post_title' => 'Урок', 'post_status' => 'publish' ),
			array( PostMetaName::Meta->value => array( 'steps' => array(
				array( 'key' => 's1', 'type' => 'broadcast', 'payload' => array( 'stream_url' => 'https://t.me/x' ) ),
				array( 'key' => 's2', 'type' => 'text', 'payload' => array( 'content' => 'Текст' ) ),
			) ) )
		);

		$cloned = $this->lessons->get( $this->service->cloneLesson( 4 ) );

		// Остаток шага «Трансляция» (теперь его строит плеер) в копию не попадает.
		self::assertCount( 1, $cloned->steps );
		self::assertArrayNotHasKey( 'needs_review', $cloned->steps[0]->payload );
	}

	// ── cloneWork ───────────────────────────────────────────────────────────

	public function test_clone_work_returns_zero_for_missing(): void {
		self::assertSame( 0, $this->service->cloneWork( 999 ) );
	}

	public function test_clone_work_creates_copy_with_same_items(): void {
		fs_test_seed_post(
			array( 'ID' => 10, 'post_type' => 'inf_works', 'post_title' => 'ДЗ', 'post_status' => 'publish', 'post_content' => 'Инструкция' ),
			array( PostMetaName::Meta->value => array( 'work_type' => 'homework', 'item_ids' => array( 5, 6 ), 'task_points' => array( 5 => 2, 6 => 3 ) ) )
		);

		$newId = $this->service->cloneWork( 10 );

		self::assertGreaterThan( 0, $newId );
		$cloned = $this->works->get( $newId );
		self::assertNotNull( $cloned );
		self::assertSame( 'ДЗ (копия)', $cloned->title );
		self::assertSame( array( 5, 6 ), $cloned->itemIds );
		self::assertSame( 'draft', $cloned->status );
	}

	public function test_bank_clone_into_active_subject_keeps_items_and_source(): void {
		$option = \Inc\Enums\Settings\OptionName::Subjects->value;
		$previous = get_option( $option, array() );
		update_option( $option, array( 'math' => array( 'key' => 'math', 'name' => 'Math' ),
			'old' => array( 'key' => 'old', 'name' => 'Old', 'archived' => true ) ) );
		try {
			fs_test_seed_post( array( 'ID' => 10, 'post_type' => 'inf_works', 'post_title' => 'Work', 'post_status' => 'publish' ),
				array( PostMetaName::Meta->value => array( 'work_type' => 'practice', 'item_ids' => array( 5 ) ) ) );
			self::assertSame( 0, $this->service->cloneWorkForSubject( 10, 'missing' ) );
			self::assertSame( 0, $this->service->cloneWorkForSubject( 10, 'old' ) );
			$id = $this->service->cloneWorkForSubject( 10, 'math' );
			self::assertGreaterThan( 0, $id );
			self::assertSame( 'math', $this->works->get( $id )->subjectKey );
			self::assertSame( array( 5 ), $this->works->get( $id )->itemIds );
			self::assertSame( 'inf', $this->works->get( 10 )->subjectKey );
		} finally {
			update_option( $option, $previous );
		}
	}

	/** Префикс названий задач работы («1.12. ДЗ») живёт в мете работы вне WorkDTO — копия его не теряет. */
	public function test_clone_work_keeps_task_number_prefix(): void {
		fs_test_seed_post(
			array( 'ID' => 12, 'post_type' => 'inf_works', 'post_title' => 'ДЗ', 'post_status' => 'publish' ),
			array( PostMetaName::Meta->value => array( 'work_type' => 'homework', 'item_ids' => array( 5 ), 'task_number_prefix' => '1.12. ДЗ' ) )
		);

		$newId = $this->service->cloneWork( 12 );

		self::assertSame( '1.12. ДЗ', $GLOBALS['_fs_test_meta'][ $newId ][ PostMetaName::Meta->value ]['task_number_prefix'] );
	}

	public function test_clone_work_preserves_configured_task_scores_and_prefix(): void {
		fs_test_seed_post(
			array( 'ID' => 17, 'post_type' => 'inf_works', 'post_title' => 'Баллы', 'post_status' => 'publish' ),
			array( PostMetaName::Meta->value => array( 'work_type' => 'homework', 'item_ids' => array( 10, 20 ), 'task_points' => array( 10 => 2.0, 20 => 3 ), 'task_number_prefix' => 'Т1' ) )
		);
		$newId = $this->service->cloneWork( 17 );
		self::assertSame( array( 10 => 2, 20 => 3 ), $this->works->get( $newId )->taskPoints );
		self::assertSame( 'Т1', $GLOBALS['_fs_test_meta'][ $newId ][ PostMetaName::Meta->value ]['task_number_prefix'] );
	}

	// ── cloneAssessment ─────────────────────────────────────────────────────

	public function test_clone_assessment_returns_zero_for_missing(): void {
		self::assertSame( 0, $this->service->cloneAssessment( 999 ) );
	}

	public function test_clone_assessment_copies_settings(): void {
		fs_test_seed_post(
			array( 'ID' => 20, 'post_type' => 'inf_assessments', 'post_title' => 'Контрольная', 'post_status' => 'publish' ),
			array( PostMetaName::Meta->value => array(
				'task_ids'           => array( 7, 8, 9 ),
				'time_limit_minutes' => 60,
				'max_attempts'       => 3,
				'pass_score'         => 70.0,
				'shuffle'            => true,
				'score_map'          => array( 1 => 10, 2 => 20 ),
				'task_numbers'       => array( 7 => '1', 8 => '3', 9 => '4' ),
				'task_slots'         => array( 7, 0, 8, 9 ),
				'intro_html'         => '<p>Инструкция</p>',
				'hide_intro'         => true,
				'scoring_policy'     => 'highest',
			) )
		);

		$newId = $this->service->cloneAssessment( 20 );

		self::assertGreaterThan( 0, $newId );
		$meta = $GLOBALS['_fs_test_meta'][ $newId ][ PostMetaName::Meta->value ];
		self::assertSame( array( 7, 8, 9 ), $meta['task_ids'] );
		self::assertSame( 60, $meta['time_limit_minutes'] );
		self::assertSame( 'highest', $meta['scoring_policy'] );
		self::assertSame( array( 1 => 10, 2 => 20 ), $meta['score_map'] );
		self::assertSame( array( 7 => '1', 8 => '3', 9 => '4' ), $meta['task_numbers'] );
		self::assertSame( array( 7, 0, 8, 9 ), $meta['task_slots'] );
		self::assertSame( '<p>Инструкция</p>', $meta['intro_html'] );
		self::assertTrue( $meta['hide_intro'] );
	}

	// ── importLessons: копия урока в другой предмет ─────────────────────────

	/** Урок py с работой, контрольной и заданием — всё, на что урок может ссылаться. */
	private function seedPythonLesson( int $lessonId = 100, int $workId = 101, int $assessmentId = 102 ): void {
		foreach ( range( 5, 9 ) as $id ) {
			fs_test_seed_post( array( 'ID' => $id, 'post_type' => 'py_tasks', 'post_title' => 'Задание ' . $id, 'post_status' => 'publish' ), array(
				PostMetaName::TemplateType->value => 'standard_task',
				PostMetaName::Meta->value => array( 'task_condition' => 'Условие ' . $id, 'task_answer' => (string) $id ),
			) );
		}

		fs_test_seed_post(
			array( 'ID' => $workId, 'post_type' => 'py_works', 'post_title' => 'Цикл for. ДЗ', 'post_status' => 'publish', 'post_content' => 'Инструкция' ),
			array( PostMetaName::Meta->value => array( 'work_type' => 'homework', 'item_ids' => array( 5, 6 ), 'task_points' => array( 5 => 2, 6 => 3 ) ) )
		);
		fs_test_seed_post(
			array( 'ID' => $assessmentId, 'post_type' => 'py_assessments', 'post_title' => 'Контрольная по циклам', 'post_status' => 'publish' ),
			array( PostMetaName::Meta->value => array( 'task_ids' => array( 7, 8 ), 'time_limit_minutes' => 45, 'task_points' => array( 7 => 4, 8 => 5 ), 'task_numbers' => array( 7 => '2', 8 => '4' ), 'task_slots' => array( 0, 7, 0, 8 ) ) )
		);
		fs_test_seed_post(
			array( 'ID' => $lessonId, 'post_type' => 'py_lessons', 'post_title' => 'Цикл for', 'post_status' => 'publish' ),
			array( PostMetaName::Meta->value => array( 'steps' => array(
				array( 'key' => 's1', 'type' => 'text', 'payload' => array( 'content' => 'Теория' ) ),
				array( 'key' => 's2', 'type' => 'task', 'payload' => array( 'ref' => 9 ) ),
				array( 'key' => 's3', 'type' => 'work', 'payload' => array( 'ref' => $workId ) ),
				array( 'key' => 's4', 'type' => 'assessment', 'payload' => array( 'ref' => $assessmentId ) ),
			) ) )
		);
	}

	public function test_legacy_work_duplicate_is_independent_from_source_tasks(): void {
		$this->seedPythonLesson();
		$copy = $this->works->get( $this->service->duplicateBankMaterial( 'work', 101 ) );
		self::assertSame( 'Цикл for. ДЗ (копия)', $copy->title );
		self::assertEmpty( array_intersect( array( 5, 6 ), $copy->itemIds ) );
		self::assertSame( array_combine( $copy->itemIds, array( 2, 3 ) ), $copy->taskPoints );
		self::assertSame( array( 5, 6 ), $this->works->get( 101 )->itemIds );
		self::assertSame( '5', $this->posts->taskMeta( $copy->itemIds[0] )['task_answer'] );
		$this->posts->updateMeta( $copy->itemIds[0], PostMetaName::Meta->value, array( 'task_answer' => 'changed' ) );
		self::assertSame( '5', $this->posts->taskMeta( 5 )['task_answer'] );
	}

	public function test_legacy_assessment_duplicate_preserves_slots_with_new_ids(): void {
		$this->seedPythonLesson();
		$id = $this->service->duplicateBankMaterial( 'assessment', 102 );
		$copy = $this->assessments->get( $id );
		self::assertEmpty( array_intersect( array( 7, 8 ), $copy->taskIds ) );
		self::assertSame( array( 0, $copy->taskIds[0], 0, $copy->taskIds[1] ), $this->assessments->slotLayout( $id ) );
		self::assertSame( array( 7, 8 ), $this->assessments->get( 102 )->taskIds );
	}

	public function test_legacy_lesson_duplicate_reuses_independent_import(): void {
		$this->seedPythonLesson();
		$copy = $this->lessons->get( $this->service->duplicateBankMaterial( 'lesson', 100 ) );
		self::assertSame( 'Цикл for (копия)', $copy->topic );
		$refs = array_column( array_map( static fn( $step ) => $step->payload, $copy->steps ), 'ref' );
		self::assertEmpty( array_intersect( array( 101, 102 ), $refs ) );
		self::assertCount( 2, $refs );
	}

	private function seedCopyCourse(): void {
		$this->seedPythonLesson();
		fs_test_seed_post( array( 'ID' => 110, 'post_type' => 'py_courses', 'post_author' => 11, 'post_title' => 'Эталон', 'post_status' => 'publish' ), array(
			PostMetaName::Meta->value => array( 'modules' => array( array( 'id' => 'm1', 'title' => 'Модуль', 'lesson_ids' => array( 100 ) ) ) ),
		) );
	}

	public function test_reader_copies_course_without_any_shared_work_or_task(): void {
		$this->seedCopyCourse();
		$this->courseMode = \Inc\Enums\Course\CourseAuthorAccess::View;
		$copy = $this->courses->get( $this->service->duplicateBankMaterial( 'course', 110 ) );
		self::assertSame( 'Эталон (копия)', $copy->title );
		self::assertNotSame( 100, $copy->lessonIds()[0] );
		$lesson = $this->lessons->get( $copy->lessonIds()[0] );
		$refs = array_column( array_map( static fn( $step ) => $step->payload, $lesson->steps ), 'ref' );
		self::assertEmpty( array_intersect( array( 101, 102 ), $refs ) );
		self::assertEmpty( array_intersect( array( 5, 6 ), $this->works->get( $refs[0] )->itemIds ) );
		self::assertSame( array( 100 ), $this->courses->get( 110 )->lessonIds() );
	}

	public function test_read_only_course_cannot_be_copied_with_shared_references(): void {
		$this->seedCopyCourse();
		$this->courseMode = \Inc\Enums\Course\CourseAuthorAccess::View;
		$this->expectException( \InvalidArgumentException::class );
		$this->service->duplicateBankMaterial( 'course', 110, '', 'shallow' );
	}

	public function test_owner_cannot_shallow_copy_foreign_shared_lesson(): void {
		$this->seedCopyCourse();
		$this->shareLesson = false;
		$this->materialAccess->expects( self::once() )->method( 'canShareLesson' )->with( 100 );
		$this->expectException( \InvalidArgumentException::class );
		$this->service->duplicateBankMaterial( 'course', 110, '', 'shallow' );
	}

	public function test_group_fork_cannot_be_copied_into_bank_by_direct_id(): void {
		$this->seedPythonLesson();
		update_post_meta( 100, PostMetaName::ForkedForGroup->value, 42 );
		$this->expectException( \InvalidArgumentException::class );
		$this->service->duplicateBankMaterial( 'lesson', 100 );
	}

	public function test_import_lesson_creates_draft_copy_in_target_subject(): void {
		$this->seedPythonLesson();

		$result = $this->service->importLessons( array( 100 ), 'oge' );

		$newId = $result['lessons'][100];
		self::assertGreaterThan( 0, $newId );
		self::assertSame( 'oge_lessons', get_post( $newId )->post_type );
		$copy = $this->lessons->get( $newId );
		self::assertSame( 'oge', $copy->subjectKey );
		self::assertSame( 'Цикл for', $copy->topic ); // название сохраняется: это импорт, а не дубликат
		self::assertSame( 'draft', $copy->status );
		self::assertArrayNotHasKey( 'needs_review', $copy->steps[0]->payload ); // метки «дубликат» больше нет
		self::assertSame( 100, (int) $GLOBALS['_fs_test_meta'][ $newId ][ PostMetaName::ImportedFrom->value ] );
	}

	/** Работа копируется: правка копии не должна задевать исходный курс. */
	public function test_import_lesson_copies_work_into_target_subject(): void {
		$this->seedPythonLesson();

		$result = $this->service->importLessons( array( 100 ), 'oge' );

		$copy    = $this->lessons->get( $result['lessons'][100] );
		$workRef = (int) $copy->steps[1]->payload['ref'];
		self::assertNotSame( 101, $workRef );
		self::assertSame( 'oge_works', get_post( $workRef )->post_type );
		$workCopy = $this->works->get( $workRef );
		self::assertSame( 'Цикл for. ДЗ', $workCopy->title );
		self::assertCount( 2, $workCopy->itemIds );
		self::assertEmpty( array_intersect( array( 5, 6 ), $workCopy->itemIds ) );
		foreach ( $workCopy->itemIds as $i => $taskId ) {
			$sourceId = $i + 5;
			self::assertSame( 'fs_lms_problems', get_post( $taskId )->post_type );
			self::assertSame( 'draft', get_post( $taskId )->post_status );
			self::assertSame( $sourceId, (int) $this->posts->getMeta( $taskId, PostMetaName::ForkedFrom->value ) );
			self::assertSame( $this->posts->taskMeta( $sourceId ), $this->posts->taskMeta( $taskId ) );
		}
		self::assertEquals( array_combine( $workCopy->itemIds, array( 2, 3 ) ), $workCopy->taskPoints );
		$this->posts->updateMeta( $workCopy->itemIds[0], PostMetaName::Meta->value, array( 'task_answer' => 'new answer' ) );
		self::assertSame( '5', $this->posts->taskMeta( 5 )['task_answer'] );
		self::assertSame( 1, $result['works'] );

		// Исходные работа и урок не тронуты.
		self::assertSame( 'py_works', get_post( 101 )->post_type );
		self::assertSame( 101, (int) $this->lessons->get( 100 )->steps[1]->payload['ref'] );
	}

	public function test_import_preserves_effective_template_without_source_taxonomy(): void {
		$this->seedPythonLesson();
		$this->metaboxes->method( 'getAssignment' )->willReturnCallback(
			static fn( string $subject, string $number ) => 'py' === $subject && 'py_5' === $number
				? new \Inc\DTO\Task\TaskTemplateAssignmentDTO( 'py', 'py_5', 'choice_task' ) : null
		);
		$previousTerms = $GLOBALS['_fs_test_post_terms'] ?? array();
		$GLOBALS['_fs_test_post_terms'] = array( 5 => array( 'py_task_number' => array( (object) array( 'slug' => 'py_5' ) ) ) );
		try {
			// A global assignment takes priority over an old per-post standard template.
			self::assertSame( 'choice_task', $this->templates->resolveId( get_post( 5 ) ) );
			// Legacy-only template must survive too.
			$this->posts->updateMeta( 6, PostMetaName::TemplateType->value, '' );
			$this->posts->updateMeta( 6, '_fs_lms_template_type', 'fill_task' );
			$result = $this->service->importLessons( array( 100 ), 'oge' );
			$lesson = $this->lessons->get( $result['lessons'][100] );
			$work = $this->works->get( (int) $lesson->steps[1]->payload['ref'] );
			foreach ( array( 'choice_task', 'fill_task' ) as $index => $expected ) {
				$copyId = $work->itemIds[$index];
				self::assertSame( $expected, $this->posts->getMeta( $copyId, PostMetaName::TemplateType->value ) );
				self::assertSame( $expected, $this->templates->resolveId( get_post( $copyId ) ) );
			}
		} finally {
			$GLOBALS['_fs_test_post_terms'] = $previousTerms;
		}
	}

	public function test_import_copies_local_files_and_attachments_with_independent_storage(): void {
		$this->seedPythonLesson();
		$root = sys_get_temp_dir() . '/fs-lms-course-copy-' . uniqid();
		mkdir( $root );
		$original = $root . '/data.txt';
		file_put_contents( $original, 'Original data' );
		$previousUploads = $GLOBALS['_fs_test_upload_dir'] ?? null;
		$GLOBALS['_fs_test_upload_dir'] = array( 'basedir' => $root, 'baseurl' => 'https://site.example/wp-content/uploads' );
		$url = 'https://site.example/wp-content/uploads/data.txt';
		$meta = $this->posts->taskMeta( 5 ) + array( 'file' => $url, 'rename_files' => false, 'task_materials' => array( 'attachment_ids' => array( 501 ) ) );
		$this->posts->updateMeta( 5, PostMetaName::Meta->value, $meta );
		$this->media->method( 'describe' )->with( 501 )->willReturn( array( 'url' => $url, 'name' => 'data.txt', 'mime' => 'text/plain' ) );
		$this->media->expects( self::once() )->method( 'createAttachmentForFile' )->willReturnCallback( static function ( string $path, int $taskId ): int {
			self::assertSame( 'Original data', file_get_contents( $path ) );
			self::assertSame( 'data.txt', basename( $path ) );
			return 502;
		} );
		$createdIds = array();
		$fileOps = array();
		try {
			$result = $this->service->importLessons( array( 100 ), 'oge', $createdIds, $fileOps );
			$copy = $this->lessons->get( $result['lessons'][100] );
			$work = $this->works->get( (int) $copy->steps[1]->payload['ref'] );
			$taskMeta = $this->posts->taskMeta( $work->itemIds[0] );
			self::assertSame( array( 502 ), $taskMeta['task_materials']['attachment_ids'] );
			self::assertContains( 502, $createdIds );
			self::assertFalse( $taskMeta['rename_files'] );
			self::assertNotSame( $url, $taskMeta['file'] );
			self::assertCount( 2, $fileOps );
			foreach ( $fileOps as $op ) {
				self::assertSame( 'data.txt', basename( $op['to'] ) );
				self::assertSame( 'Original data', file_get_contents( $op['to'] ) );
				file_put_contents( $op['to'], 'Changed copy' );
			}
			self::assertSame( $meta, $this->posts->taskMeta( 5 ) );
			self::assertSame( 'Original data', file_get_contents( $original ) );
			$this->service->rollbackImportedFiles( $fileOps );
			foreach ( $fileOps as $op ) {
				self::assertFileDoesNotExist( $op['to'] );
			}
			self::assertSame( 'Original data', file_get_contents( $original ) );
		} finally {
			foreach ( new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $root, \FilesystemIterator::SKIP_DOTS ), \RecursiveIteratorIterator::CHILD_FIRST ) as $entry ) {
				$entry->isDir() ? rmdir( $entry->getPathname() ) : unlink( $entry->getPathname() );
			}
			rmdir( $root );
			if ( null === $previousUploads ) {
				unset( $GLOBALS['_fs_test_upload_dir'] );
			} else {
				$GLOBALS['_fs_test_upload_dir'] = $previousUploads;
			}
		}
	}

	public function test_import_lesson_copies_assessment_and_remaps_tasks_slots_and_scores(): void {
		$this->seedPythonLesson();

		$createdIds = array();
		$result = $this->service->importLessons( array( 100 ), 'oge', $createdIds );

		$copy = $this->lessons->get( $result['lessons'][100] );
		$asm  = (int) $copy->steps[2]->payload['ref'];
		self::assertNotSame( 102, $asm );
		self::assertSame( 'oge_assessments', get_post( $asm )->post_type );
		$assessmentMeta = $GLOBALS['_fs_test_meta'][ $asm ][ PostMetaName::Meta->value ];
		$tasks = $assessmentMeta['task_ids'];
		self::assertCount( 2, $tasks );
		self::assertEmpty( array_intersect( array( 7, 8 ), $tasks ) );
		self::assertEquals( array_combine( $tasks, array( 4, 5 ) ), $assessmentMeta['task_points'] );
		self::assertSame( array_combine( $tasks, array( '2', '4' ) ), $assessmentMeta['task_numbers'] );
		self::assertSame( array( 0, $tasks[0], 0, $tasks[1] ), $assessmentMeta['task_slots'] );
		self::assertSame( 1, $result['assessments'] );
		$workRef = (int) $copy->steps[1]->payload['ref'];
		self::assertEqualsCanonicalizing( array_merge( array( $copy->id, $workRef, $asm ), $tasks, $this->works->get( $workRef )->itemIds ), $createdIds );
		self::assertCount( 3, $copy->steps ); // Устаревший отдельный шаг задачи пропускается.
	}

	/** Одна работа в двух импортируемых уроках копируется один раз — уроки продолжают делить её. */
	public function test_import_copies_a_bundle_as_one_private_graph_even_when_work_uses_children(): void {
		$this->seedPythonLesson();
		fs_test_seed_post( array( 'ID' => 12, 'post_type' => 'py_tasks', 'post_status' => 'publish' ), array(
			PostMetaName::TemplateType->value => 'three_in_one',
			PostMetaName::Meta->value => array( 'task_19_answer' => '5', 'task_20_answer' => '6' ),
			PostMetaName::TaskBundleChildIds->value => array( 5, 6 ),
		) );
		foreach ( array( 5, 6 ) as $id ) {
			update_post_meta( $id, PostMetaName::TaskBundleParentId->value, 12 );
		}
		$result = $this->service->importLessons( array( 100 ), 'oge' );
		$lesson = $this->lessons->get( $result['lessons'][100] );
		$children = $this->works->get( (int) $lesson->steps[1]->payload['ref'] )->itemIds;
		$parent = (int) $this->posts->getMeta( $children[0], PostMetaName::TaskBundleParentId->value );
		self::assertNotSame( 12, $parent );
		self::assertSame( $parent, (int) $this->posts->getMeta( $children[1], PostMetaName::TaskBundleParentId->value ) );
		self::assertSame( $children, $this->posts->getMeta( $parent, PostMetaName::TaskBundleChildIds->value ) );
		self::assertSame( array( 5, 6 ), $this->posts->getMeta( 12, PostMetaName::TaskBundleChildIds->value ) );
	}

	public function test_import_lessons_copies_shared_work_once(): void {
		$this->seedPythonLesson( 100, 101, 102 );
		fs_test_seed_post(
			array( 'ID' => 103, 'post_type' => 'py_lessons', 'post_title' => 'Повторение', 'post_status' => 'publish' ),
			array( PostMetaName::Meta->value => array( 'steps' => array(
				array( 'key' => 's1', 'type' => 'work', 'payload' => array( 'ref' => 101 ) ),
			) ) )
		);

		$result = $this->service->importLessons( array( 100, 103 ), 'oge' );

		$first  = $this->lessons->get( $result['lessons'][100] )->steps[1]->payload['ref'];
		$second = $this->lessons->get( $result['lessons'][103] )->steps[0]->payload['ref'];
		self::assertSame( $first, $second );
		self::assertSame( 1, $result['works'] );
	}

	public function test_import_lessons_skips_missing_lessons(): void {
		$this->seedPythonLesson();

		$result = $this->service->importLessons( array( 100, 999 ), 'oge' );

		self::assertArrayHasKey( 100, $result['lessons'] );
		self::assertArrayNotHasKey( 999, $result['lessons'] );
	}

	public function test_import_skips_lesson_if_referenced_work_cannot_be_copied(): void {
		fs_test_seed_post(
			array( 'ID' => 100, 'post_type' => 'py_lessons', 'post_title' => 'Source', 'post_status' => 'publish' ),
			array( PostMetaName::Meta->value => array( 'steps' => array(
				array( 'key' => 's1', 'type' => 'work', 'payload' => array( 'ref' => 999 ) ),
			) ) )
		);
		$result = $this->service->importLessons( array( 100 ), 'oge' );
		self::assertSame( array(), $result['lessons'] );
		self::assertSame( 999, $this->lessons->get( 100 )->steps[0]->payload['ref'] );
	}

	public function test_imported_copies_finds_earlier_imports_in_target_subject(): void {
		$this->seedPythonLesson();
		$first = $this->service->importLessons( array( 100 ), 'oge' )['lessons'][100];

		$found = $this->service->importedCopies( array( 100, 555 ), 'oge' );

		self::assertSame( array( 100 ), array_keys( $found ) );
		self::assertSame( $first, $found[100]['id'] );
		self::assertSame( 'Цикл for', $found[100]['title'] );
		self::assertSame( array(), $this->service->importedCopies( array( 100 ), 'rus' ) ); // другой предмет — не дубль
	}

	// ── cloneCourse ─────────────────────────────────────────────────────────

	public function test_clone_course_returns_zero_for_missing(): void {
		self::assertSame( 0, $this->service->cloneCourse( 999 ) );
	}

	public function test_clone_course_shallow_reuses_lesson_refs(): void {
		fs_test_seed_post(
			array( 'ID' => 100, 'post_type' => 'inf_courses', 'post_title' => 'Курс', 'post_status' => 'publish' ),
			array( PostMetaName::Meta->value => array( 'modules' => array(
				array( 'id' => 'm1', 'title' => 'Модуль 1', 'lesson_ids' => array( 1, 2 ) ),
			) ) )
		);

		$newId = $this->service->cloneCourse( 100, 'shallow' );

		self::assertGreaterThan( 0, $newId );
		$cloned = $this->courses->get( $newId );
		self::assertSame( 'Курс (копия)', $cloned->title );
		self::assertCount( 1, $cloned->modules );
		self::assertSame( array( 1, 2 ), $cloned->modules[0]->lessonIds );
	}

	public function test_clone_course_deep_forks_lessons(): void {
		// Seed lessons that will be cloned.
		foreach ( array( 1, 2 ) as $id ) {
			fs_test_seed_post(
				array( 'ID' => $id, 'post_type' => 'inf_lessons', 'post_title' => "Урок $id", 'post_status' => 'publish' ),
				array( PostMetaName::Meta->value => array( 'steps' => array() ) )
			);
		}
		fs_test_seed_post(
			array( 'ID' => 100, 'post_type' => 'inf_courses', 'post_title' => 'Курс', 'post_status' => 'publish' ),
			array( PostMetaName::Meta->value => array( 'modules' => array(
				array( 'id' => 'm1', 'title' => 'Модуль 1', 'lesson_ids' => array( 1, 2 ) ),
			) ) )
		);

		$newId  = $this->service->cloneCourse( 100, 'deep' );
		$cloned = $this->courses->get( $newId );

		self::assertCount( 1, $cloned->modules );
		$newLessonIds = $cloned->modules[0]->lessonIds;
		self::assertCount( 2, $newLessonIds );
		// Deep clone creates new IDs — they must differ from originals.
		self::assertNotContains( 1, $newLessonIds );
		self::assertNotContains( 2, $newLessonIds );
	}

	public function test_clone_course_keeps_module_description_in_both_modes(): void {
		fs_test_seed_post(
			array( 'ID' => 1, 'post_type' => 'inf_lessons', 'post_title' => 'Урок 1', 'post_status' => 'publish' ),
			array( PostMetaName::Meta->value => array( 'steps' => array() ) )
		);
		fs_test_seed_post(
			array( 'ID' => 100, 'post_type' => 'inf_courses', 'post_title' => 'Курс', 'post_status' => 'publish' ),
			array( PostMetaName::Meta->value => array( 'modules' => array(
				array( 'id' => 'm1', 'title' => 'Модуль 1', 'lesson_ids' => array( 1 ), 'description' => 'О чём модуль' ),
			) ) )
		);

		foreach ( array( 'shallow', 'deep' ) as $mode ) {
			$cloned = $this->courses->get( $this->service->cloneCourse( 100, $mode ) );

			self::assertSame( 'О чём модуль', $cloned->modules[0]->description, $mode );
		}
	}

	// ── forkLessonForGroup ──────────────────────────────────────────────────

	private function queueGroupLessonRow( int $id, int $groupId, int $lessonId ): void {
		$this->wpdb->queueRow( array(
			'id'                => $id,
			'group_id'          => $groupId,
			'lesson_id'         => $lessonId,
			'position'          => 1,
			'work_ids_snapshot' => null,
			'extra_work_ids'    => '[]',
			'scheduled_at'      => null,
			'teacher_user_id'   => null,
			'visibility'        => 'open',
			'opened_at'         => null,
			'homework_due_at'   => null,
			'allow_late'        => 1,
			'recording_url'     => null,
			'created_by_user_id' => null,
			'updated_by_user_id' => null,
		) );
	}

	public function test_fork_lesson_for_group_returns_zero_for_wrong_group(): void {
		$this->queueGroupLessonRow( 5, groupId: 10, lessonId: 1 );

		$result = $this->service->forkLessonForGroup( groupId: 99, groupLessonId: 5 );

		self::assertSame( 0, $result );
	}

	public function test_fork_lesson_for_group_creates_fork_with_meta(): void {
		fs_test_seed_post(
			array( 'ID' => 1, 'post_type' => 'inf_lessons', 'post_title' => 'Урок', 'post_status' => 'publish' ),
			array( PostMetaName::Meta->value => array( 'steps' => array() ) )
		);
		$this->queueGroupLessonRow( id: 5, groupId: 10, lessonId: 1 );

		$forkId = $this->service->forkLessonForGroup( groupId: 10, groupLessonId: 5 );

		self::assertGreaterThan( 0, $forkId );
		self::assertNotSame( 1, $forkId );

		// forked_from meta set on fork.
		$forkedFrom = (int) ( $GLOBALS['_fs_test_meta'][ $forkId ][ PostMetaName::ForkedFrom->value ] ?? 0 );
		self::assertSame( 1, $forkedFrom );

		// forked_for_group meta set on fork.
		$forkedFor = (int) ( $GLOBALS['_fs_test_meta'][ $forkId ][ PostMetaName::ForkedForGroup->value ] ?? 0 );
		self::assertSame( 10, $forkedFor );

		// group_lessons.lesson_id updated to fork.
		$update = $this->wpdb->updates[0] ?? null;
		self::assertNotNull( $update );
		self::assertSame( array( 'lesson_id' => $forkId ), $update['data'] );
		self::assertSame( array( 'id' => 5 ), $update['where'] );
	}

	public function test_fork_lesson_for_group_is_idempotent(): void {
		// Lesson already forked for this group.
		fs_test_seed_post(
			array( 'ID' => 1, 'post_type' => 'inf_lessons', 'post_title' => 'Форк', 'post_status' => 'publish' ),
			array(
				PostMetaName::Meta->value         => array( 'steps' => array() ),
				PostMetaName::ForkedForGroup->value => 10,
			)
		);
		// group_lessons already points to the fork (lesson_id = 1).
		$this->queueGroupLessonRow( id: 5, groupId: 10, lessonId: 1 );

		$result = $this->service->forkLessonForGroup( groupId: 10, groupLessonId: 5 );

		// Returns existing lesson ID without creating a new post.
		self::assertSame( 1, $result );
		self::assertEmpty( $this->wpdb->updates );
	}

	public function test_fork_lesson_for_group_returns_zero_when_lesson_missing(): void {
		// group_lesson exists but lesson post is gone.
		$this->queueGroupLessonRow( id: 5, groupId: 10, lessonId: 999 );

		$result = $this->service->forkLessonForGroup( groupId: 10, groupLessonId: 5 );

		self::assertSame( 0, $result );
	}

	/** Мастер (id=1) + форк группы 10 (id=2, ForkedFrom=1) — типовая пара для гигиены форков. */
	private function seedMasterAndFork(): void {
		fs_test_seed_post(
			array( 'ID' => 1, 'post_type' => 'inf_lessons', 'post_title' => 'Мастер', 'post_status' => 'publish' ),
			array( PostMetaName::Meta->value => array( 'steps' => array() ) )
		);
		fs_test_seed_post(
			array( 'ID' => 2, 'post_type' => 'inf_lessons', 'post_title' => 'Форк', 'post_status' => 'publish' ),
			array(
				PostMetaName::Meta->value           => array( 'steps' => array() ),
				PostMetaName::ForkedFrom->value     => 1,
				PostMetaName::ForkedForGroup->value => 10,
			)
		);
	}

	// ── deleteForksForGroup ─────────────────────────────────────────────────

	public function test_delete_forks_for_group_deletes_only_this_groups_forks(): void {
		// Мастер (id=1, не форк), форк группы 10 (id=2), форк ЧУЖОЙ группы 20 (id=3).
		$this->seedMasterAndFork();
		fs_test_seed_post(
			array( 'ID' => 3, 'post_type' => 'inf_lessons', 'post_title' => 'Чужой форк', 'post_status' => 'publish' ),
			array(
				PostMetaName::Meta->value           => array( 'steps' => array() ),
				PostMetaName::ForkedFrom->value     => 1,
				PostMetaName::ForkedForGroup->value => 20,
			)
		);
		// listByGroup(10) отдаёт строки: мастер-занятие и форк-занятие. Строка с чужим
		// форком (id=3) в группе 10 невозможна by design — не сидируем.
		$this->wpdb->queueResults( array(
			array( 'id' => 5, 'group_id' => 10, 'lesson_id' => 1, 'position' => 1, 'extra_work_ids' => '[]', 'visibility' => 'open', 'allow_late' => 1 ),
			array( 'id' => 6, 'group_id' => 10, 'lesson_id' => 2, 'position' => 2, 'extra_work_ids' => '[]', 'visibility' => 'open', 'allow_late' => 1 ),
		) );

		self::assertSame( 1, $this->service->deleteForksForGroup( 10 ) );

		self::assertNotNull( $this->lessons->get( 1 ) ); // мастер жив
		self::assertNull( $this->lessons->get( 2 ) );    // форк группы удалён
		self::assertNotNull( $this->lessons->get( 3 ) ); // чужой форк не тронут
	}

	public function test_clone_course_does_not_reuse_service_group_or_enable_access(): void {
		$courseId = $this->courses->create( 'inf', new \Inc\DTO\Course\CourseDTO(
			0, 'inf', 'Самостоятельный', '', array(), 1, 'publish', true, array( 'deleted' ), 123,
		) );
		$clone = $this->courses->get( $this->service->cloneCourse( $courseId ) );
		self::assertNotNull( $clone );
		self::assertFalse( $clone->selfPacedEnabled );
		self::assertSame( 0, $clone->serviceGroupId );
		self::assertSame( array(), $clone->audienceSubjectKeys );
	}
}
