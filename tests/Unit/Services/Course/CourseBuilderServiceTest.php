<?php

declare( strict_types=1 );

namespace Unit\Services\Course;

use Inc\Managers\Course\CourseManager;
use Inc\Managers\Course\LessonManager;
use Inc\Managers\Wp\PostManager;
use Inc\Repositories\OptionsRepositories\SubjectRepository;
use Inc\Repositories\WPDBRepositories\GroupsRepository;
use Inc\Services\Course\ContentCloneService;
use Inc\Services\Course\ContentUsageService;
use Inc\Services\Course\CourseBuilderService;
use Inc\Services\Course\OpenCourseValidator;
use Inc\Services\Template\TemplateResolver;
use PHPUnit\Framework\TestCase;

class CourseBuilderServiceTest extends TestCase {

	private CourseBuilderService $service;
	private CourseManager        $courses;
	private LessonManager        $lessons;
	private ContentCloneService  $cloneService;
	private ContentUsageService  $usage;
	private GroupsRepository $groups;
	private \Inc\Services\Course\SelfPacedContentGuard $guard;
	private ?\Closure $beforeStructureLock = null;
	private int $unreadableCourse = 0;

	protected function setUp(): void {
		parent::setUp();
		fs_test_reset_posts();
		$posts              = new PostManager();
		$this->courses      = new CourseManager( $posts );
		$this->lessons      = new LessonManager( $posts );
		$this->cloneService = $this->createMock( ContentCloneService::class );
		$this->groups = $this->createMock( GroupsRepository::class );
		$this->groups->method( 'withCourseTransaction' )->willReturnCallback( function ( int $id, callable $fn ): mixed {
			if ( $this->beforeStructureLock ) ( $this->beforeStructureLock )();
			$posts = $GLOBALS['_fs_test_posts'];
			$meta = $GLOBALS['_fs_test_meta'];
			try {
				return $fn();
			} catch ( \Throwable $error ) {
				$GLOBALS['_fs_test_posts'] = $posts;
				$GLOBALS['_fs_test_meta'] = $meta;
				throw $error;
			}
		} );
		$this->usage        = new ContentUsageService( $posts, $this->createMock( SubjectRepository::class ) );
		$this->guard        = $this->createMock( \Inc\Services\Course\SelfPacedContentGuard::class );
		$this->service      = new CourseBuilderService(
			$this->courses,
			$this->lessons,
			$posts,
			$this->cloneService,
			$this->groups,
			$this->createMock( OpenCourseValidator::class ),
			$this->usage,
			$this->selfPacedService(),
			$this->guard,
			$this->authorAccessStub(),
			$this->materialAccessStub(),
			new TemplateResolver( new \Inc\Repositories\OptionsRepositories\MetaBoxRepository(), $posts ),
		);
	}

	private function materialAccessStub(): \Inc\Services\Course\CourseMaterialAccessService {
		$access = $this->createStub( \Inc\Services\Course\CourseMaterialAccessService::class );
		$access->method( 'lessonAccess' )->willReturn( true );
		$access->method( 'canReadLesson' )->willReturn( true );
		$access->method( 'canEditLesson' )->willReturn( true );
		$access->method( 'canLinkMaterial' )->willReturn( true );
		return $access;
	}

	public function test_bank_catalog_filters_paths_before_pagination_and_excludes_unreadable_material(): void {
		$posts = new PostManager();
		$paths = array();
		for ( $id = 100; $id <= 151; $id++ ) {
			fs_test_seed_post( array( 'ID' => $id, 'post_type' => 'inf_works', 'post_title' => 'Работа ' . $id ), array( 'fs_lms_meta' => array( 'work_type' => 'practice' ) ) );
			$paths[ $id ] = array( array( 'course_id' => 1, 'course_title' => 'Первый', 'lesson_id' => 11, 'lesson_title' => 'Урок 11' ) );
		}
		$paths[150][] = array( 'course_id' => 2, 'course_title' => 'Второй', 'lesson_id' => 22, 'lesson_title' => 'Урок 22' );
		$paths[151] = array( array( 'course_id' => 3, 'course_title' => 'Чужой', 'lesson_id' => 33, 'lesson_title' => 'Чужой урок' ) );
		fs_test_seed_post( array( 'ID' => 152, 'post_type' => 'py_works', 'post_title' => 'Работа Python' ), array( 'fs_lms_meta' => array( 'work_type' => 'homework' ) ) );
		$paths[152] = array( array( 'course_id' => 4, 'course_title' => 'Python', 'lesson_id' => 44, 'lesson_title' => 'Урок 44' ) );
		$usage = $this->createStub( ContentUsageService::class );
		$usage->method( 'withBankConsumerSnapshot' )->willReturnCallback( static fn( callable $read ): array => $read() );
		$usage->method( 'bankPaths' )->willReturn( array( 'work' => $paths ) );
		$access = $this->createStub( \Inc\Services\Course\CourseMaterialAccessService::class );
		$access->method( 'canReadMaterial' )->willReturnCallback( static fn( int $id ): bool => 151 !== $id );
		$service = new CourseBuilderService( $this->courses, $this->lessons, $posts, $this->cloneService, $this->groups, $this->createMock( OpenCourseValidator::class ), $usage, $this->selfPacedService(), $this->guard, $this->authorAccessStub(), $access, new TemplateResolver( new \Inc\Repositories\OptionsRepositories\MetaBoxRepository(), $posts ) );
		$result = $service->bankCatalog( 'work', 'inf', '', '', 1, array( 'course' => 2, 'lesson' => 22 ), 'practice' );
		self::assertSame( array( 150 ), array_column( $result['rows'], 'id' ) );
		self::assertCount( 2, $result['rows'][0]['origins'] );
		self::assertSame( 'inf', $result['rows'][0]['subject_key'] );
		self::assertFalse( $result['has_more'] );
		self::assertNotContains( 3, array_column( $result['filters']['course'], 'id' ) );
		self::assertSame( array( 22 ), array_column( $result['filters']['lesson'], 'id' ) );
		self::assertSame( array(), $service->bankCatalog( 'work', 'inf', '', '', 1, array( 'course' => 2, 'lesson' => 11 ) )['rows'] );
		$all = $service->bankCatalog( 'work', '__all__', '', '', 1, array(), 'homework', array( 'inf', 'py' ) );
		self::assertSame( array( 152 ), array_column( $all['rows'], 'id' ) );
		self::assertSame( 'py', $all['rows'][0]['subject_key'] );
		self::assertSame( array( 4 ), array_column( $all['filters']['course'], 'id' ) );
		self::assertSame( array( 44 ), array_column( $all['filters']['lesson'], 'id' ) );
		self::assertContains( 'practice', array_column( $all['filters']['type'], 'id' ) );
		$page = $service->bankCatalog( 'work', '__all__', '', '', 1, array(), '', array( 'inf', 'py' ) );
		self::assertSame( array( 'inf' ), array_values( array_unique( array_column( $page['rows'], 'subject_key' ) ) ) );
	}

	public function test_task_bank_filters_by_effective_template_instead_of_old_post_meta(): void {
		$posts = new PostManager();
		$meta = \Inc\Enums\Wp\PostMetaName::TemplateType->value;
		fs_test_seed_post( array( 'ID' => 80, 'post_type' => 'inf_tasks', 'post_title' => 'A', 'post_status' => 'publish' ), array( $meta => 'standard_task' ) );
		fs_test_seed_post( array( 'ID' => 81, 'post_type' => 'inf_tasks', 'post_title' => 'B', 'post_status' => 'publish' ), array( '_fs_lms_template_type' => 'fill_task' ) );
		$usage = $this->createStub( ContentUsageService::class );
		$usage->method( 'withBankConsumerSnapshot' )->willReturnCallback( static fn( callable $read ): array => $read() );
		$usage->method( 'bankPaths' )->willReturn( array( 'task' => array() ) );
		$access = $this->createStub( \Inc\Services\Course\CourseMaterialAccessService::class );
		$access->method( 'canReadMaterial' )->willReturn( true );
		$metaboxes = $this->createStub( \Inc\Repositories\OptionsRepositories\MetaBoxRepository::class );
		$metaboxes->method( 'getAssignment' )->willReturnCallback( static fn( string $subject, string $number ) => 'inf' === $subject && 'inf_5' === $number ? new \Inc\DTO\Task\TaskTemplateAssignmentDTO( 'inf', 'inf_5', 'choice_task' ) : null );
		$service = new CourseBuilderService( $this->courses, $this->lessons, $posts, $this->cloneService, $this->groups, $this->createMock( OpenCourseValidator::class ), $usage, $this->selfPacedService(), $this->guard, $this->authorAccessStub(), $access, new TemplateResolver( $metaboxes, $posts ) );
		$previousTerms = $GLOBALS['_fs_test_post_terms'] ?? array();
		$GLOBALS['_fs_test_post_terms'] = array( 80 => array( 'inf_task_number' => array( (object) array( 'slug' => 'inf_5' ) ) ) );
		try {
			$result = $service->bankCatalog( 'task', 'inf', '', '', 1, array(), 'choice_task' );
			self::assertSame( array( 80 ), array_column( $result['rows'], 'id' ) );
			self::assertContains( 'choice_task', array_column( $result['filters']['type'], 'id' ) );
			self::assertSame( array( 81 ), array_column( $service->bankCatalog( 'task', 'inf', '', '', 1, array(), 'fill_task' )['rows'], 'id' ) );
		} finally {
			$GLOBALS['_fs_test_post_terms'] = $previousTerms;
		}
	}

	private function authorAccessStub(): \Inc\Services\Course\CourseAuthorAccessService {
		$access = $this->createStub( \Inc\Services\Course\CourseAuthorAccessService::class );
		$access->method( 'eligibleAuthor' )->willReturn( true );
		$access->method( 'mode' )->willReturn( \Inc\Enums\Course\CourseAuthorAccess::Owner );
		$access->method( 'forCourse' )->willReturnCallback( fn( int $id ) => $id === $this->unreadableCourse ? null : \Inc\Enums\Course\CourseAuthorAccess::Owner );
		return $access;
	}

	private function selfPacedService(): \Inc\Services\Course\SelfPacedCourseService {
		$service = $this->createMock( \Inc\Services\Course\SelfPacedCourseService::class );
		$service->method( 'save' )->willReturnCallback(
			static fn( int $id, ?bool $enabled, ?array $audience, int $actor, callable $save ): bool => $save()
		);
		return $service;
	}

	private function seedCourse( int $id, string $subject, array $modules ): void {
		fs_test_seed_post(
			array( 'ID' => $id, 'post_type' => $subject . '_courses', 'post_title' => 'Курс ' . $id ),
			array( 'fs_lms_meta' => array( 'modules' => $modules ) )
		);
	}

	private function seedLesson( int $id, string $subject, array $steps, string $status = 'draft', string $title = '' ): void {
		fs_test_seed_post(
			array( 'ID' => $id, 'post_type' => $subject . '_lessons', 'post_title' => '' !== $title ? $title : ( 'Урок ' . $id ), 'post_status' => $status ),
			array( 'fs_lms_meta' => array( 'steps' => $steps ) )
		);
	}

	public function test_online_draft_copies_only_selected_lessons_in_source_order(): void {
		$this->seedCourse( 1, 'inf', array(
			array( 'id' => 'm1', 'title' => 'Первый', 'lesson_ids' => array( 10, 11 ) ),
			array( 'id' => 'm2', 'title' => 'Второй', 'lesson_ids' => array( 12 ) ),
		) );
		$this->seedLesson( 110, 'inf', array() );
		$this->seedLesson( 112, 'inf', array() );
		$this->cloneService->expects( self::once() )->method( 'importLessons' )->with( array( 10, 12 ), 'inf' )->willReturn( array( 'lessons' => array( 10 => 110, 12 => 112 ) ) );
		$id = $this->service->createOnlineDraft( 1, array( 12, 10 ), 'Онлайн', 'request-key-123456' );
		self::assertSame( 1, $this->courses->onlineSource( $id ) );
		self::assertSame( array( 110, 112 ), $this->courses->get( $id )->lessonIds() );
		self::assertSame( array( 10, 11, 12 ), $this->courses->get( 1 )->lessonIds() );
		self::assertSame( 'draft', $this->courses->get( $id )->status );
		self::assertSame( $id, $this->service->createOnlineDraft( 1, array( 10, 12 ), 'Онлайн', 'request-key-123456' ) );
		$this->guard->expects( self::once() )->method( 'onlineProblems' )->willReturn( array( 'Пустой урок' ) );
		self::assertStringContainsString( 'Пустой урок', $this->service->buildTree( $id )['open_warning'] );
	}

	public function test_online_draft_retry_rechecks_current_access_to_existing_copy(): void {
		$this->seedCourse( 1, 'inf', array( array( 'id' => 'm1', 'title' => 'Первый', 'lesson_ids' => array( 10 ) ) ) );
		$this->seedLesson( 110, 'inf', array() );
		$this->cloneService->expects( self::once() )->method( 'importLessons' )->willReturn( array( 'lessons' => array( 10 => 110 ) ) );
		$id = $this->service->createOnlineDraft( 1, array( 10 ), 'Онлайн', 'request-key-123456' );
		$this->unreadableCourse = $id;
		$this->expectException( \InvalidArgumentException::class );
		$this->expectExceptionMessage( 'Созданная онлайн-программа недоступна.' );
		$this->service->createOnlineDraft( 1, array( 10 ), 'Онлайн', 'request-key-123456' );
	}

	public function test_sections_survive_legacy_structure_save_and_can_be_removed(): void {
		$module = array( 'id' => 'm1', 'title' => 'M', 'lesson_ids' => array() );
		$sections = array( array( 'id' => 'sec1', 'title' => 'Раздел' ) );
		$this->seedCourse( 1, 'inf', array( $module ) );
		$this->service->saveStructure( 1, array( $module + array( 'section_id' => 'sec1' ) ), $sections );
		$before = $this->service->structureRevision( 1 );
		self::assertTrue( $this->service->saveStructure( 1, array( $module ) ) );
		self::assertSame( $before, $this->service->structureRevision( 1 ) );
		$tree = $this->service->buildTree( 1 );
		self::assertSame( $sections, $tree['sections'] );
		self::assertSame( 'sec1', $tree['modules'][0]['section_id'] );
		self::assertTrue( $this->service->saveStructure( 1, array( $module ), array(), $before ) );
		self::assertSame( '', $this->courses->get( 1 )->modules[0]->sectionId );
		self::assertNotSame( $before, $this->service->structureRevision( 1 ) );
	}

	public function test_detached_draft_is_attached_only_once(): void {
		$this->seedCourse( 1, 'inf', array( array( 'id' => 'm1', 'title' => 'M', 'lesson_ids' => array() ) ) );
		$GLOBALS['_fs_test_user_id'] = 42;
		try {
			$draft = $this->service->createDetachedLesson( 'inf', 'New lesson' );
			self::assertNotNull( $draft );
			self::assertSame( array(), $this->courses->get( 1 )->lessonIds() );
			self::assertSame( 'draft', $this->lessons->get( $draft['id'] )->status );
			$this->service->attachDraftLesson( 1, 'm1', $draft['id'], 42 );
			$this->service->attachDraftLesson( 1, 'm1', $draft['id'], 42 );
			self::assertSame( array( $draft['id'] ), $this->courses->get( 1 )->lessonIds() );
			$this->expectException( \InvalidArgumentException::class );
			$this->service->attachDraftLesson( 1, 'm1', $draft['id'], 99 );
		} finally {
			unset( $GLOBALS['_fs_test_user_id'] );
		}
	}

	public function test_stale_structure_revision_is_rejected(): void {
		$module = array( 'id' => 'm1', 'title' => 'M', 'lesson_ids' => array() );
		$this->seedCourse( 1, 'inf', array( $module ) );
		$revision = $this->service->structureRevision( 1 );
		$this->service->saveStructure( 1, array(), array(), $revision );
		$this->expectException( \InvalidArgumentException::class );
		$this->service->saveStructure( 1, array( $module ), array(), $revision );
	}

	public function test_structure_rechecks_version_inside_lock_after_another_writer(): void {
		$module = array( 'id' => 'm1', 'title' => 'M', 'lesson_ids' => array() );
		$this->seedCourse( 1, 'inf', array( $module ) );
		$revision = $this->service->structureRevision( 1 );
		$this->beforeStructureLock = static function () use ( $module ): void {
			update_post_meta( 1, 'fs_lms_meta', array( 'modules' => array( array_replace( $module, array( 'title' => 'Другой редактор' ) ) ) ) );
		};
		try {
			$this->service->saveStructure( 1, array(), array(), $revision );
			self::fail( 'Concurrent edit must not be overwritten.' );
		} catch ( \InvalidArgumentException $expected ) {
			self::assertSame( 'Другой редактор', $this->courses->get( 1 )->modules[0]->title );
		}
	}

	public function test_structure_save_preserves_concurrent_title_and_returns_its_own_revision(): void {
		$this->seedCourse( 1, 'inf', array() );
		$this->beforeStructureLock = static fn() => wp_update_post( array( 'ID' => 1, 'post_title' => 'Новое название' ) );
		$revision = null;
		self::assertTrue( $this->service->saveStructure( 1, array( array( 'id' => 'm1', 'title' => 'M', 'lesson_ids' => array() ) ), null, $this->service->structureRevision( 1 ), $revision ) );
		self::assertSame( 'Новое название', $this->courses->get( 1 )->title );
		self::assertSame( $this->service->structureRevision( 1 ), $revision );
	}

	public function test_lesson_catalog_excludes_forks_and_reports_readiness_and_course_usage(): void {
		$this->seedLesson( 10, 'inf', array( array( 'key' => 's1', 'type' => 'text', 'payload' => array( 'content' => 'Theory' ) ) ), 'publish' );
		$this->seedLesson( 11, 'inf', array(), 'draft' );
		$this->seedLesson( 12, 'inf', array(), 'publish' );
		update_post_meta( 12, \Inc\Enums\Wp\PostMetaName::ForkedForGroup->value, 42 );
		$this->seedLesson( 13, 'math', array(), 'publish' );
		$this->seedLesson( 14, 'inf', array( array( 'key' => 's1', 'type' => 'work', 'payload' => array( 'ref' => 0 ) ) ), 'private' );
		$this->seedCourse( 1, 'inf', array( array( 'id' => 'm1', 'title' => 'M', 'lesson_ids' => array( 10, 10 ) ) ) );
		$data = $this->service->lessonCatalog( 'inf' );
		$rows = array_column( $data['rows'], null, 'id' );
		self::assertEqualsCanonicalizing( array( 10, 11, 14 ), array_keys( $rows ) );
		self::assertTrue( $rows[10]['ready'] );
		self::assertCount( 1, $rows[10]['courses'] );
		self::assertSame( 1, $rows[10]['courses'][0]['id'] );
		self::assertFalse( $rows[11]['ready'] );
		self::assertSame( array(), $rows[11]['courses'] );
		self::assertFalse( $rows[14]['ready'] );
		self::assertNotEmpty( $rows[14]['readiness_error'] );
		self::assertSame( array( 10 ), array_column( $this->service->lessonCatalog( 'inf', '', 'publish' )['rows'], 'id' ) );
		self::assertFalse( $data['has_more'] );
	}

	public function test_lesson_catalog_paginates(): void {
		for ( $id = 100; $id < 153; $id++ ) {
			$this->seedLesson( $id, 'inf', array() );
		}
		$first = $this->service->lessonCatalog( 'inf' );
		$second = $this->service->lessonCatalog( 'inf', '', '', 2 );
		self::assertCount( 50, $first['rows'] );
		self::assertTrue( $first['has_more'] );
		self::assertCount( 3, $second['rows'] );
		self::assertFalse( $second['has_more'] );
		self::assertSame( array(), array_intersect( array_column( $first['rows'], 'id' ), array_column( $second['rows'], 'id' ) ) );
	}

	public function test_catalog_keeps_private_courses_accessible_to_authoring(): void {
		fs_test_seed_post( array( 'ID' => 1, 'post_type' => 'inf_courses', 'post_status' => 'private', 'post_title' => 'Private' ) );
		fs_test_seed_post( array( 'ID' => 2, 'post_type' => 'inf_courses', 'post_status' => 'trash', 'post_title' => 'Trash' ) );
		self::assertSame( array( 1 ), array_column( $this->service->catalog( array( 'inf' ) ), 'id' ) );
	}

	public function test_build_tree_marks_work_and_assessment_steps_shared_with_another_lesson(): void {
		$this->seedLesson( 10, 'inf', array(
			array( 'key' => 's1', 'type' => 'work', 'payload' => array( 'ref' => 99 ) ),
			array( 'key' => 's2', 'type' => 'work', 'payload' => array( 'ref' => 98 ) ),
			array( 'key' => 's3', 'type' => 'assessment', 'payload' => array( 'ref' => 97 ) ),
			array( 'key' => 's4', 'type' => 'task', 'payload' => array( 'ref' => 96 ) ),
		), 'publish' );
		// Второй урок (другого курса) использует работу 99 и контрольную 97; работа 98 — только в первом.
		$this->seedLesson( 11, 'inf', array(
			array( 'key' => 's1', 'type' => 'work', 'payload' => array( 'ref' => 99 ) ),
			array( 'key' => 's2', 'type' => 'assessment', 'payload' => array( 'ref' => 97 ) ),
			array( 'key' => 's3', 'type' => 'task', 'payload' => array( 'ref' => 96 ) ),
		), 'publish' );
		$this->seedCourse( 1, 'inf', array( array( 'id' => 'm1', 'title' => 'M', 'lesson_ids' => array( 10 ) ) ) );

		$steps = $this->service->buildTree( 1 )['modules'][0]['lessons'][0]['steps'];

		self::assertTrue( $steps[0]['shared'] );                    // работа есть и в уроке 11
		self::assertArrayNotHasKey( 'shared', $steps[1] );          // работа 98 — только здесь
		self::assertTrue( $steps[2]['shared'] );                    // контрольная — так же, как работа
		self::assertCount( 3, $steps ); // Устаревший отдельный шаг задачи пропускается.
	}

	public function test_build_tree_does_not_mark_work_repeated_inside_one_lesson(): void {
		$this->seedLesson( 10, 'inf', array(
			array( 'key' => 's1', 'type' => 'work', 'payload' => array( 'ref' => 99 ) ),
			array( 'key' => 's2', 'type' => 'work', 'payload' => array( 'ref' => 99 ) ),
		), 'publish' );
		$this->seedCourse( 1, 'inf', array( array( 'id' => 'm1', 'title' => 'M', 'lesson_ids' => array( 10 ) ) ) );

		$steps = $this->service->buildTree( 1 )['modules'][0]['lessons'][0]['steps'];

		self::assertArrayNotHasKey( 'shared', $steps[0] );
		self::assertArrayNotHasKey( 'shared', $steps[1] );
	}

	public function test_build_tree_resolves_modules_lessons_and_step_titles(): void {
		$this->seedLesson( 10, 'inf', array(
			array( 'key' => 's1', 'type' => 'text', 'payload' => array( 'title' => 'Привет' ) ),
			array( 'key' => 's2', 'type' => 'work', 'payload' => array( 'ref' => 99 ) ),
		), 'publish' );
		fs_test_seed_post( array( 'ID' => 99, 'post_type' => 'inf_works', 'post_title' => 'ДЗ-1' ) );
		$this->seedCourse( 1, 'inf', array( array( 'id' => 'm1', 'title' => 'Введение', 'lesson_ids' => array( 10 ) ) ) );

		$tree = $this->service->buildTree( 1 );

		self::assertNotNull( $tree );
		self::assertSame( 'inf', $tree['subject_key'] );
		self::assertCount( 1, $tree['modules'] );
		self::assertSame( 'Введение', $tree['modules'][0]['title'] );

		$lesson = $tree['modules'][0]['lessons'][0];
		self::assertSame( 10, $lesson['id'] );
		self::assertTrue( $lesson['published'] );
		self::assertSame( 'Привет', $lesson['steps'][0]['title'] );  // inline → payload.title
		self::assertSame( 'ДЗ-1', $lesson['steps'][1]['title'] );    // ref → resolved work title
	}

	/** @return array{0: CourseBuilderService, 1: \PHPUnit\Framework\MockObject\MockObject} сервис и PostManager со шпионом setThumbnail */
	private function serviceWithThumbnailSpy(): array {
		$posts = $this->getMockBuilder( PostManager::class )->onlyMethods( array( 'setThumbnail' ) )->getMock();
		$this->usage = new ContentUsageService( $posts, $this->createMock( SubjectRepository::class ) );

		$service = new CourseBuilderService(
			new CourseManager( $posts ),
			new LessonManager( $posts ),
			$posts,
			$this->cloneService,
			$this->createMock( GroupsRepository::class ),
			$this->createMock( OpenCourseValidator::class ),
			$this->usage,
			$this->selfPacedService(),
			$this->createMock( \Inc\Services\Course\SelfPacedContentGuard::class ),
			$this->authorAccessStub(),
			$this->materialAccessStub(),
			new TemplateResolver( new \Inc\Repositories\OptionsRepositories\MetaBoxRepository(), $posts ),
		);

		return array( $service, $posts );
	}

	public function test_access_only_save_does_not_write_status_read_before_the_lock(): void {
		$this->seedCourse( 1, 'inf', array() );
		$posts = $this->getMockBuilder( PostManager::class )->onlyMethods( array( 'updateStatus' ) )->getMock();
		$posts->expects( self::never() )->method( 'updateStatus' );
		$service = new CourseBuilderService( new CourseManager( $posts ), new LessonManager( $posts ), $posts,
			$this->cloneService, $this->createMock( GroupsRepository::class ), $this->createMock( OpenCourseValidator::class ),
			$this->usage, $this->selfPacedService(), $this->createMock( \Inc\Services\Course\SelfPacedContentGuard::class ), $this->authorAccessStub(), $this->materialAccessStub(), new TemplateResolver( new \Inc\Repositories\OptionsRepositories\MetaBoxRepository(), $posts ) );
		self::assertTrue( $service->updateCourseMeta( 1, null, null, selfPacedEnabled: false, audienceSubjectKeys: array() ) );
	}

	public function test_update_course_meta_sets_avatar_when_id_given(): void {
		$this->seedCourse( 1, 'inf', array() );
		[ $service, $posts ] = $this->serviceWithThumbnailSpy();
		$posts->expects( $this->once() )->method( 'setThumbnail' )->with( 1, 55 )->willReturn( true );

		self::assertTrue( $service->updateCourseMeta( 1, 'Курс', 'draft', 0, 55 ) );
	}

	public function test_update_course_meta_removes_avatar_on_zero(): void {
		$this->seedCourse( 1, 'inf', array() );
		[ $service, $posts ] = $this->serviceWithThumbnailSpy();
		$posts->expects( $this->once() )->method( 'setThumbnail' )->with( 1, 0 )->willReturn( true );

		self::assertTrue( $service->updateCourseMeta( 1, 'Курс', 'draft', 0, 0 ) );
	}

	public function test_update_course_meta_keeps_avatar_when_not_sent(): void {
		$this->seedCourse( 1, 'inf', array() );
		[ $service, $posts ] = $this->serviceWithThumbnailSpy();
		$posts->expects( $this->never() )->method( 'setThumbnail' );

		self::assertTrue( $service->updateCourseMeta( 1, 'Курс', 'draft' ) );
	}

	public function test_build_tree_null_for_missing_course(): void {
		self::assertNull( $this->service->buildTree( 777 ) );
	}

	public function test_save_structure_persists_titles_order_and_drops_foreign_lessons(): void {
		$this->seedCourse( 1, 'inf', array() );
		$this->seedLesson( 10, 'inf', array() );
		$this->seedLesson( 20, 'math', array() ); // чужой предмет → отбрасывается

		$ok = $this->service->saveStructure( 1, array(
			array( 'id' => 'm1', 'title' => 'Модуль 1', 'lesson_ids' => array( 10, 20 ), 'supplementary' => true ),
		) );

		self::assertTrue( $ok );
		$course = $this->courses->get( 1 );
		self::assertCount( 1, $course->modules );
		self::assertSame( 'Модуль 1', $course->modules[0]->title );
		self::assertTrue( $this->service->buildTree( 1 )['modules'][0]['supplementary'] );
		self::assertSame( array( 10 ), $course->modules[0]->lessonIds );
	}

	public function test_create_lesson_in_module_adds_default_lecture_and_links(): void {
		$this->seedCourse( 1, 'inf', array( array( 'id' => 'm1', 'title' => 'M', 'lesson_ids' => array() ) ) );

		$node = $this->service->createLessonInModule( 1, 'm1', 'Урок X' );

		self::assertNotNull( $node );
		self::assertSame( 'Урок X', $node['title'] );
		self::assertCount( 1, $node['steps'] );
		self::assertSame( 'text', $node['steps'][0]['type'] );

		$course = $this->courses->get( 1 );
		self::assertSame( array( $node['id'] ), $course->modules[0]->lessonIds );
	}

	public function test_create_lesson_in_module_inserts_after_given_lesson(): void {
		$this->seedCourse( 1, 'inf', array( array( 'id' => 'm1', 'title' => 'M', 'lesson_ids' => array( 10, 20 ) ) ) );

		$node = $this->service->createLessonInModule( 1, 'm1', 'Урок X', 10 );

		self::assertNotNull( $node );
		self::assertSame( array( 10, $node['id'], 20 ), $this->courses->get( 1 )->modules[0]->lessonIds );
	}

	public function test_create_lesson_in_module_appends_when_anchor_is_foreign(): void {
		$this->seedCourse( 1, 'inf', array( array( 'id' => 'm1', 'title' => 'M', 'lesson_ids' => array( 10, 20 ) ) ) );

		$node = $this->service->createLessonInModule( 1, 'm1', 'Урок X', 999 );

		self::assertNotNull( $node );
		self::assertSame( array( 10, 20, $node['id'] ), $this->courses->get( 1 )->modules[0]->lessonIds );
	}

	public function test_create_lesson_does_not_leave_draft_on_structure_conflict(): void {
		$module = array( 'id' => 'm1', 'title' => 'M', 'lesson_ids' => array() );
		$this->seedCourse( 1, 'inf', array( $module ) );
		$revision = $this->service->structureRevision( 1 );
		$this->beforeStructureLock = static fn() => update_post_meta( 1, 'fs_lms_meta', array( 'modules' => array() ) );
		try {
			$this->service->createLessonInModule( 1, 'm1', 'New', 0, $revision );
			self::fail( 'Stale create must fail.' );
		} catch ( \InvalidArgumentException $expected ) {
			self::assertSame( array( 1 ), array_keys( $GLOBALS['_fs_test_posts'] ) );
			self::assertSame( array(), $this->courses->get( 1 )->modules );
		}
	}

	public function test_create_lesson_rolls_back_draft_when_structure_is_rejected(): void {
		$this->seedCourse( 1, 'inf', array( array( 'id' => 'm1', 'title' => 'M', 'lesson_ids' => array() ) ) );
		$this->guard->method( 'assertCourse' )->willThrowException( new \InvalidArgumentException( 'Rejected' ) );
		try {
			$this->service->createLessonInModule( 1, 'm1', 'New' );
			self::fail( 'Rejected structure must fail.' );
		} catch ( \InvalidArgumentException $expected ) {
			self::assertSame( array( 1 ), array_keys( $GLOBALS['_fs_test_posts'] ) );
			self::assertSame( array(), $this->courses->get( 1 )->modules[0]->lessonIds );
		}
	}

	public function test_update_lesson_meta_changes_title_and_status(): void {
		$this->seedLesson( 10, 'inf', array(), 'draft', 'Старое' );

		self::assertTrue( $this->service->updateLessonMeta( 10, 'Новое', true ) );

		$lesson = $this->lessons->get( 10 );
		self::assertSame( 'Новое', $lesson->topic );
		self::assertSame( 'publish', $lesson->status );
	}

	public function test_update_lesson_meta_rejects_non_lesson(): void {
		fs_test_seed_post( array( 'ID' => 50, 'post_type' => 'inf_works' ) );
		self::assertFalse( $this->service->updateLessonMeta( 50, 'X', false ) );
	}

	public function test_create_course_returns_retrievable_draft(): void {
		$id = $this->service->createCourse( 'inf', 'Мой курс' );

		self::assertGreaterThan( 0, $id );
		$course = $this->courses->get( $id );
		self::assertNotNull( $course );
		self::assertSame( 'Мой курс', $course->title );
		self::assertSame( 'inf', $course->subjectKey );
	}

	// ── importLessonsFromSubject ────────────────────────────────────────────

	public function test_import_lessons_inserts_copies_after_anchor_in_order(): void {
		$this->seedLesson( 10, 'oge', array(), 'publish', 'Урок 10' );
		$this->seedLesson( 11, 'oge', array(), 'publish', 'Урок 11' );
		$this->seedLesson( 50, 'py', array(), 'publish', 'Цикл for' );
		$this->seedLesson( 51, 'py', array(), 'publish', 'Условия' );
		// Копии, которые «создаёт» замоканный cloneService.
		$this->seedLesson( 60, 'oge', array(), 'draft', 'Цикл for' );
		$this->seedLesson( 61, 'oge', array(), 'draft', 'Условия' );
		$this->seedCourse( 1, 'oge', array( array( 'id' => 'm1', 'title' => 'M', 'lesson_ids' => array( 10, 11 ) ) ) );
		$this->cloneService->method( 'importedCopies' )->willReturn( array() );
		$this->cloneService->expects( self::once() )->method( 'importLessons' )->with( array( 50, 51 ), 'oge' )
			->willReturn( array( 'lessons' => array( 50 => 60, 51 => 61 ), 'works' => 2, 'assessments' => 1 ) );

		$result = $this->service->importLessonsFromSubject( 1, 'm1', array( 50, 51 ), 10, false );

		self::assertSame( 'imported', $result['status'] );
		self::assertSame( array( 60, 61 ), array_column( $result['nodes'], 'id' ) );
		self::assertSame( 2, $result['works'] );
		self::assertSame( 1, $result['assessments'] );
		self::assertSame( array( 10, 60, 61, 11 ), $this->courses->get( 1 )->modules[0]->lessonIds );
	}

	/** Повторный импорт без подтверждения ничего не создаёт и называет уже импортированные уроки. */
	public function test_import_lessons_reports_duplicates_and_waits_for_confirmation(): void {
		$this->seedLesson( 50, 'py', array(), 'publish', 'Цикл for' );
		$this->seedCourse( 1, 'oge', array( array( 'id' => 'm1', 'title' => 'M', 'lesson_ids' => array() ) ) );
		$this->cloneService->method( 'importedCopies' )->willReturn( array( 50 => array( 'id' => 60, 'title' => 'Цикл for' ) ) );
		$this->cloneService->expects( self::never() )->method( 'importLessons' );

		$result = $this->service->importLessonsFromSubject( 1, 'm1', array( 50 ), 0, false );

		self::assertSame( 'duplicates', $result['status'] );
		self::assertSame( array( array( 'id' => 50, 'title' => 'Цикл for' ) ), $result['duplicates'] );
		self::assertSame( array(), $this->courses->get( 1 )->modules[0]->lessonIds );
	}

	public function test_import_lessons_with_force_imports_despite_duplicates(): void {
		$this->seedLesson( 50, 'py', array(), 'publish', 'Цикл for' );
		$this->seedLesson( 62, 'oge', array(), 'draft', 'Цикл for' );
		$this->seedCourse( 1, 'oge', array( array( 'id' => 'm1', 'title' => 'M', 'lesson_ids' => array() ) ) );
		$this->cloneService->method( 'importedCopies' )->willReturn( array( 50 => array( 'id' => 60, 'title' => 'Цикл for' ) ) );
		$this->cloneService->method( 'importLessons' )->willReturn( array( 'lessons' => array( 50 => 62 ), 'works' => 0, 'assessments' => 0 ) );

		$result = $this->service->importLessonsFromSubject( 1, 'm1', array( 50 ), 0, true );

		self::assertSame( 'imported', $result['status'] );
		self::assertSame( array( 62 ), $this->courses->get( 1 )->modules[0]->lessonIds );
	}

	/** В импорт попадают только настоящие уроки: чужие посты и групповые форки отбрасываются. */
	public function test_import_lessons_rejects_selection_with_non_lessons_and_group_forks(): void {
		$this->seedLesson( 50, 'py', array(), 'publish', 'Цикл for' );
		fs_test_seed_post( array( 'ID' => 70, 'post_type' => 'py_works', 'post_title' => 'Не урок' ) );
		fs_test_seed_post(
			array( 'ID' => 71, 'post_type' => 'py_lessons', 'post_title' => 'Форк группы' ),
			array( 'fs_lms_meta' => array( 'steps' => array() ), \Inc\Enums\Wp\PostMetaName::ForkedForGroup->value => 5 )
		);
		$this->seedCourse( 1, 'oge', array( array( 'id' => 'm1', 'title' => 'M', 'lesson_ids' => array() ) ) );
		$this->cloneService->method( 'importedCopies' )->willReturn( array() );
		$this->seedLesson( 60, 'oge', array() );
		$this->cloneService->expects( self::never() )->method( 'importLessons' );

		self::assertNull( $this->service->importLessonsFromSubject( 1, 'm1', array( 50, 70, 71, 999 ), 0, false ) );
		self::assertSame( array(), $this->courses->get( 1 )->modules[0]->lessonIds );
	}

	public function test_import_rechecks_revision_before_creating_copies(): void {
		$this->seedLesson( 50, 'py', array() );
		$module = array( 'id' => 'm1', 'title' => 'M', 'lesson_ids' => array() );
		$this->seedCourse( 1, 'oge', array( $module ) );
		$revision = $this->service->structureRevision( 1 );
		$this->beforeStructureLock = static function () use ( $module ): void {
			update_post_meta( 1, 'fs_lms_meta', array( 'modules' => array( array_replace( $module, array( 'title' => 'Changed' ) ) ) ) );
		};
		$this->cloneService->expects( self::never() )->method( 'importLessons' );
		try {
			$this->service->importLessonsFromSubject( 1, 'm1', array( 50 ), 0, true, $revision );
			self::fail( 'Stale import must fail.' );
		} catch ( \InvalidArgumentException $expected ) {
			self::assertSame( 'Changed', $this->courses->get( 1 )->modules[0]->title );
		}
	}

	public function test_partial_import_rolls_back_copies_and_structure(): void {
		$this->seedLesson( 50, 'py', array() );
		$this->seedLesson( 51, 'py', array() );
		$this->seedCourse( 1, 'oge', array( array( 'id' => 'm1', 'title' => 'M', 'lesson_ids' => array() ) ) );
		$this->cloneService->method( 'importLessons' )->willReturnCallback( function ( array $ids, string $subject, array &$createdIds, array &$fileOps ): array {
			$this->seedLesson( 60, 'oge', array() );
			fs_test_seed_post( array( 'ID' => 61, 'post_type' => 'oge_works' ) );
			$createdIds = array( 60, 61 );
			$fileOps = array( array( 'to' => 'copied-file' ) );
			return array( 'lessons' => array( 50 => 60 ), 'works' => 1, 'assessments' => 0 );
		} );
		$this->cloneService->expects( self::once() )->method( 'rollbackImportedFiles' )->with( array( array( 'to' => 'copied-file' ) ) );
		try {
			$this->service->importLessonsFromSubject( 1, 'm1', array( 50, 51 ), 0, true );
			self::fail( 'Partial import must fail.' );
		} catch ( \InvalidArgumentException $expected ) {
			self::assertNull( get_post( 60 ) );
			self::assertNull( get_post( 61 ) );
			self::assertSame( array(), $this->courses->get( 1 )->modules[0]->lessonIds );
		}
	}

	public function test_import_lessons_null_for_missing_course_or_nothing_to_import(): void {
		self::assertNull( $this->service->importLessonsFromSubject( 999, 'm1', array( 50 ), 0, false ) );

		$this->seedCourse( 1, 'oge', array( array( 'id' => 'm1', 'title' => 'M', 'lesson_ids' => array() ) ) );
		self::assertNull( $this->service->importLessonsFromSubject( 1, 'm1', array( 999 ), 0, false ) );
	}

	public function test_import_does_not_create_copies_for_missing_destination_module(): void {
		$this->seedLesson( 50, 'py', array(), 'publish', 'Source' );
		$this->seedCourse( 1, 'oge', array( array( 'id' => 'm1', 'title' => 'M', 'lesson_ids' => array() ) ) );
		$this->cloneService->expects( self::never() )->method( 'importLessons' );
		self::assertNull( $this->service->importLessonsFromSubject( 1, 'missing', array( 50 ), 0, true ) );
		self::assertSame( array(), $this->courses->get( 1 )->modules[0]->lessonIds );
	}

	public function test_import_preview_only_returns_readable_summary_for_library_lesson(): void {
		$this->seedLesson( 50, 'py', array( array( 'key' => 's1', 'type' => 'text', 'payload' => array( 'title' => 'Theory', 'content' => '<p>Text &amp; examples</p>' ) ) ), 'publish', 'Source' );
		$preview = $this->service->previewLesson( 50 );
		self::assertSame( 50, $preview['id'] );
		self::assertTrue( $preview['published'] );
		self::assertSame( 'Text & examples', $preview['steps'][0]['excerpt'] );
		self::assertArrayNotHasKey( 'payload', $preview['steps'][0] );
		update_post_meta( 50, \Inc\Enums\Wp\PostMetaName::ForkedForGroup->value, 4 );
		self::assertNull( $this->service->previewLesson( 50 ) );
		self::assertNull( $this->service->previewLesson( 999 ) );
	}
}
