<?php

declare( strict_types=1 );

namespace Unit\Callbacks\Course;

use Inc\Callbacks\Course\CourseBuilderCallbacks;
use Inc\Enums\Access\UserRole;
use Inc\Managers\Course\CourseManager;
use Inc\Managers\Course\LessonManager;
use Inc\Managers\Wp\PostManager;
use Inc\Repositories\WPDBRepositories\GroupsRepository;
use Inc\Services\Course\ContentCloneService;
use Inc\Services\Course\ContentUsageService;
use Inc\Repositories\OptionsRepositories\SubjectRepository;
use Inc\Services\Course\CourseAssignmentService;
use Inc\Services\Course\CourseBuilderService;
use Inc\Services\Course\CoursePublishValidator;
use Inc\Services\Course\OpenCourseValidator;
use PHPUnit\Framework\TestCase;

/**
 * Покрытие AJAX-коллбеков конструктора курса. Проверяет, что вход реально читается
 * (регрессия на key-based Sanitizer), делегирование сервису и форму JSON-ответа.
 */
class CourseBuilderCallbacksTest extends TestCase {

	private CourseBuilderCallbacks $callbacks;
	private CourseManager          $courses;
	private LessonManager          $lessons;
	private ContentCloneService    $cloneService;
	private ContentUsageService    $usage;

	protected function setUp(): void {
		parent::setUp();
		fs_test_reset_posts();
		fs_test_reset_ajax();
		$posts              = new PostManager();
		$this->courses      = new CourseManager( $posts );
		$this->lessons      = new LessonManager( $posts );
		$this->cloneService = $this->createMock( ContentCloneService::class );
		$groups = $this->createMock( GroupsRepository::class );
		$groups->method( 'withCourseTransaction' )->willReturnCallback( static fn( int $id, callable $fn ): mixed => $fn() );
		$this->usage        = new ContentUsageService( $posts, $this->createMock( SubjectRepository::class ) );
		$subjects = $this->createStub( SubjectRepository::class );
		$subjects->method( 'readActive' )->willReturn( array( (object) array( 'key' => 'inf' ) ) );
		$this->callbacks    = new CourseBuilderCallbacks(
			new CourseBuilderService(
				$this->courses,
				$this->lessons,
				$posts,
				$this->cloneService,
				$groups,
				$this->createMock( OpenCourseValidator::class ),
				$this->usage,
			$this->selfPacedService(),
			$this->createMock( \Inc\Services\Course\SelfPacedContentGuard::class ),
				$this->authorAccessStub(),
				$this->materialAccessStub(),
				new \Inc\Services\Template\TemplateResolver( new \Inc\Repositories\OptionsRepositories\MetaBoxRepository(), $posts ),
			),
			new CoursePublishValidator( $this->courses, $this->lessons ),
			$this->createMock( CourseAssignmentService::class ), subjects: $subjects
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

	private function authorAccessStub(): \Inc\Services\Course\CourseAuthorAccessService {
		$access = $this->createStub( \Inc\Services\Course\CourseAuthorAccessService::class );
		$access->method( 'eligibleAuthor' )->willReturn( true );
		$access->method( 'mode' )->willReturn( \Inc\Enums\Course\CourseAuthorAccess::Owner );
		$access->method( 'forCourse' )->willReturn( \Inc\Enums\Course\CourseAuthorAccess::Owner );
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

	private function seedLesson( int $id, string $subject, string $status = 'draft', string $title = '' ): void {
		fs_test_seed_post(
			array( 'ID' => $id, 'post_type' => $subject . '_lessons', 'post_title' => '' !== $title ? $title : ( 'Урок ' . $id ), 'post_status' => $status ),
			array( 'fs_lms_meta' => array( 'steps' => array() ) )
		);
	}

	public function test_zone_catalogs_accept_methodist_and_wordpress_administrator_only_with_authoring_right(): void {
		$builder = $this->createMock( CourseBuilderService::class );
		$builder->expects( self::exactly( 2 ) )->method( 'lessonCatalog' )->with( 'inf', 'Python', 'draft', 2 )->willReturn( array( 'rows' => array(), 'has_more' => false ) );
		$builder->expects( self::exactly( 2 ) )->method( 'catalog' )->with( array( 'inf' ) )->willReturn( array() );
		$subjects = $this->createMock( SubjectRepository::class );
		$subjects->method( 'readActive' )->willReturn( array( (object) array( 'key' => 'inf' ) ) );
		$callbacks = new CourseBuilderCallbacks( $builder, $this->createMock( CoursePublishValidator::class ), $this->createMock( CourseAssignmentService::class ), subjects: $subjects );
		$user = new \WP_User();
		$GLOBALS['_fs_test_user_id'] = 920;
		$GLOBALS['_fs_test_userdata'][920] = $user;
		try {
			$_POST = array( 'subject_key' => 'inf', 'search' => 'Python', 'status' => 'draft', 'page' => '2' );
			foreach ( array( UserRole::FSTeacher->value, UserRole::FSOffice->value ) as $role ) {
				$user->roles = array( $role );
				self::assertFalse( fs_test_capture_json( fn() => $callbacks->ajaxGetBuilderCourses() )->success );
				self::assertFalse( fs_test_capture_json( fn() => $callbacks->ajaxGetBuilderLessons() )->success );
			}
			foreach ( array( UserRole::FSMethodist->value, 'administrator' ) as $role ) {
				$user->roles = array( $role );
				$GLOBALS['_fs_test_can'] = false;
				self::assertFalse( fs_test_capture_json( fn() => $callbacks->ajaxGetBuilderCourses() )->success );
				self::assertFalse( fs_test_capture_json( fn() => $callbacks->ajaxGetBuilderLessons() )->success );
				$GLOBALS['_fs_test_can'] = true;
				$GLOBALS['_fs_test_nonce_ok'] = false;
				self::assertFalse( fs_test_capture_json( fn() => $callbacks->ajaxGetBuilderCourses() )->success );
				self::assertFalse( fs_test_capture_json( fn() => $callbacks->ajaxGetBuilderLessons() )->success );
				$GLOBALS['_fs_test_nonce_ok'] = true;
				self::assertTrue( fs_test_capture_json( fn() => $callbacks->ajaxGetBuilderCourses() )->success );
				$_POST['subject_key'] = 'archived';
				self::assertFalse( fs_test_capture_json( fn() => $callbacks->ajaxGetBuilderLessons() )->success );
				$_POST['subject_key'] = 'inf';
				self::assertTrue( fs_test_capture_json( fn() => $callbacks->ajaxGetBuilderLessons() )->success );
			}
		} finally {
			unset( $GLOBALS['_fs_test_userdata'][920] );
			fs_test_reset_ajax();
		}
	}

	public function test_access_only_json_patch_preserves_omitted_title_and_status(): void {
		$builder = $this->createMock( CourseBuilderService::class );
		$builder->expects( self::once() )->method( 'updateCourseMeta' )
			->with( 15, null, null, 0, null, true, array( 'inf', 'math' ) )->willReturn( true );
		$callbacks = new CourseBuilderCallbacks( $builder,
			$this->createMock( CoursePublishValidator::class ), $this->createMock( CourseAssignmentService::class ) );
		$_POST = array( 'course_id' => '15', 'self_paced_enabled' => '1', 'audience_subject_keys' => '["inf","math"]' );
		$result = fs_test_capture_json( fn() => $callbacks->ajaxSaveCourseMeta() );
		self::assertTrue( $result->success );
	}

	public function test_empty_json_audience_is_an_explicit_empty_patch(): void {
		$builder = $this->createMock( CourseBuilderService::class );
		$builder->expects( self::once() )->method( 'updateCourseMeta' )
			->with( 15, null, null, 0, null, null, array() )->willReturn( true );
		$callbacks = new CourseBuilderCallbacks( $builder,
			$this->createMock( CoursePublishValidator::class ), $this->createMock( CourseAssignmentService::class ) );
		$_POST = array( 'course_id' => '15', 'audience_subject_keys' => '[]' );
		$result = fs_test_capture_json( fn() => $callbacks->ajaxSaveCourseMeta() );
		self::assertTrue( $result->success );
	}

	public function test_create_course_rejects_unknown_archived_and_all_subject_keys_before_creation(): void {
		$builder = $this->createMock( CourseBuilderService::class );
		$builder->expects( self::never() )->method( 'createCourse' );
		$subjects = $this->createStub( SubjectRepository::class );
		$subjects->method( 'readActive' )->willReturn( array( (object) array( 'key' => 'inf' ) ) );
		$callbacks = new CourseBuilderCallbacks( $builder, $this->createMock( CoursePublishValidator::class ), $this->createMock( CourseAssignmentService::class ), subjects: $subjects );
		foreach ( array( 'archived', 'unknown', '__all__' ) as $key ) {
			$_POST = array( 'subject_key' => $key, 'title' => 'Курс' );
			self::assertFalse( fs_test_capture_json( fn() => $callbacks->ajaxCreateCourseDraft() )->success );
		}
	}

	public function test_create_course_draft_returns_id(): void {
		$_POST = array( 'subject_key' => 'inf', 'title' => 'Новый курс' );

		$r = fs_test_capture_json( fn() => $this->callbacks->ajaxCreateCourseDraft() );

		self::assertTrue( $r->success );
		self::assertGreaterThan( 0, $r->payload['id'] );
		self::assertNotNull( $this->courses->get( $r->payload['id'] ) );
	}

	public function test_get_course_builder_returns_tree(): void {
		$this->seedLesson( 10, 'inf' );
		$this->seedCourse( 1, 'inf', array( array( 'id' => 'm1', 'title' => 'Введение', 'lesson_ids' => array( 10 ) ) ) );
		$_POST = array( 'course_id' => '1' );

		$r = fs_test_capture_json( fn() => $this->callbacks->ajaxGetCourseBuilder() );

		self::assertTrue( $r->success );
		self::assertSame( 'inf', $r->payload['subject_key'] );
		self::assertCount( 1, $r->payload['modules'] );
		self::assertSame( 10, $r->payload['modules'][0]['lessons'][0]['id'] );
	}

	public function test_get_course_builder_missing_course_errors(): void {
		$_POST = array( 'course_id' => '999' );

		$r = fs_test_capture_json( fn() => $this->callbacks->ajaxGetCourseBuilder() );

		self::assertFalse( $r->success );
	}

	public function test_get_course_builder_missing_param_errors(): void {
		// Регрессия-гард: без course_id requireInt должен отдать error
		// (если бы Sanitizer вызывался значением, вход бы не читался вовсе).
		$_POST = array();

		$r = fs_test_capture_json( fn() => $this->callbacks->ajaxGetCourseBuilder() );

		self::assertFalse( $r->success );
	}

	public function test_save_course_structure_persists(): void {
		$this->seedCourse( 1, 'inf', array() );
		$this->seedLesson( 10, 'inf' );
		$_POST = array(
			'course_id' => '1',
			'modules'   => array(
				array( 'id' => 'm1', 'title' => 'Модуль 1', 'lesson_ids' => array( '10' ) ),
			),
		);

		$r = fs_test_capture_json( fn() => $this->callbacks->ajaxSaveCourseStructure() );

		self::assertTrue( $r->success );
		$course = $this->courses->get( 1 );
		self::assertSame( 'Модуль 1', $course->modules[0]->title );
		self::assertSame( array( 10 ), $course->modules[0]->lessonIds );
	}

	public function test_create_lesson_in_module_returns_node_and_links(): void {
		$this->seedCourse( 1, 'inf', array( array( 'id' => 'm1', 'title' => 'M', 'lesson_ids' => array() ) ) );
		$_POST = array( 'course_id' => '1', 'module_id' => 'm1', 'title' => 'Урок X' );

		$r = fs_test_capture_json( fn() => $this->callbacks->ajaxCreateLessonInModule() );

		self::assertTrue( $r->success );
		self::assertSame( 'Урок X', $r->payload['title'] );
		self::assertCount( 1, $r->payload['steps'] );
		self::assertSame( array( $r->payload['id'] ), $this->courses->get( 1 )->modules[0]->lessonIds );
	}

	public function test_update_lesson_meta_changes_title_and_status(): void {
		$this->seedLesson( 10, 'inf', 'draft', 'Старое' );
		update_post_meta( 10, 'fs_lms_meta', array( 'steps' => array( array( 'key' => 's1', 'type' => 'text', 'payload' => array( 'content' => 'Лекция' ) ) ) ) );
		$_POST = array( 'lesson_id' => '10', 'title' => 'Новое', 'published' => '1' );

		$r = fs_test_capture_json( fn() => $this->callbacks->ajaxUpdateLessonMeta() );

		self::assertTrue( $r->success );
		$lesson = $this->lessons->get( 10 );
		self::assertSame( 'Новое', $lesson->topic );
		self::assertSame( 'publish', $lesson->status );
	}

	public function test_import_lessons_from_subject_returns_nodes_and_links_copies(): void {
		$this->seedLesson( 10, 'oge', 'publish', 'Урок 10' );
		$this->seedLesson( 50, 'py', 'publish', 'Цикл for' );
		$this->seedLesson( 60, 'oge', 'draft', 'Цикл for' ); // копия от замоканного cloneService
		$this->seedCourse( 1, 'oge', array( array( 'id' => 'm1', 'title' => 'M', 'lesson_ids' => array( 10 ) ) ) );
		$this->cloneService->method( 'importedCopies' )->willReturn( array() );
		$this->cloneService->method( 'importLessons' )->with( array( 50 ), 'oge' )
			->willReturn( array( 'lessons' => array( 50 => 60 ), 'works' => 1, 'assessments' => 0 ) );
		$_POST = array( 'course_id' => '1', 'module_id' => 'm1', 'lesson_ids' => array( '50' ), 'after_lesson_id' => '10' );

		$r = fs_test_capture_json( fn() => $this->callbacks->ajaxImportLessonsFromSubject() );

		self::assertTrue( $r->success );
		self::assertSame( 'imported', $r->payload['status'] );
		self::assertSame( 60, $r->payload['nodes'][0]['id'] );
		self::assertSame( array( 10, 60 ), $this->courses->get( 1 )->modules[0]->lessonIds );
	}

	public function test_import_lessons_from_subject_asks_confirmation_for_duplicates(): void {
		$this->seedLesson( 50, 'py', 'publish', 'Цикл for' );
		$this->seedCourse( 1, 'oge', array( array( 'id' => 'm1', 'title' => 'M', 'lesson_ids' => array() ) ) );
		$this->cloneService->method( 'importedCopies' )->willReturn( array( 50 => array( 'id' => 60, 'title' => 'Цикл for' ) ) );
		$this->cloneService->expects( self::never() )->method( 'importLessons' );
		$_POST = array( 'course_id' => '1', 'module_id' => 'm1', 'lesson_ids' => array( '50' ) );

		$r = fs_test_capture_json( fn() => $this->callbacks->ajaxImportLessonsFromSubject() );

		self::assertTrue( $r->success );
		self::assertSame( 'duplicates', $r->payload['status'] );
		self::assertSame( 50, $r->payload['duplicates'][0]['id'] );
	}

	public function test_import_lessons_from_subject_errors_when_nothing_to_import(): void {
		$this->seedCourse( 1, 'oge', array( array( 'id' => 'm1', 'title' => 'M', 'lesson_ids' => array() ) ) );
		$_POST = array( 'course_id' => '1', 'module_id' => 'm1', 'lesson_ids' => array( '999' ) );

		self::assertFalse( fs_test_capture_json( fn() => $this->callbacks->ajaxImportLessonsFromSubject() )->success );
	}

	public function test_lesson_import_preview_requires_author_permission_and_existing_lesson(): void {
		$this->seedLesson( 50, 'py', 'publish', 'Source' );
		$_POST = array( 'lesson_id' => '50' );
		$result = fs_test_capture_json( fn() => $this->callbacks->ajaxGetBuilderLessonPreview() );
		self::assertTrue( $result->success );
		self::assertSame( 50, $result->payload['id'] );
		$_POST = array( 'lesson_id' => '999' );
		self::assertFalse( fs_test_capture_json( fn() => $this->callbacks->ajaxGetBuilderLessonPreview() )->success );
		$GLOBALS['_fs_test_can'] = false;
		$_POST = array( 'lesson_id' => '50' );
		self::assertFalse( fs_test_capture_json( fn() => $this->callbacks->ajaxGetBuilderLessonPreview() )->success );
	}

	public function test_denies_without_capability(): void {
		$GLOBALS['_fs_test_can'] = false;
		$_POST = array( 'subject_key' => 'inf', 'title' => 'X' );

		$r = fs_test_capture_json( fn() => $this->callbacks->ajaxCreateCourseDraft() );

		self::assertFalse( $r->success );
	}

	// ── #11: запрет публикации курса с пустым шагом ──────────────────────────

	/** Урок с заданным набором шагов, статус draft. */
	private function seedLessonWithSteps( int $id, string $subject, array $steps, string $title ): void {
		fs_test_seed_post(
			array( 'ID' => $id, 'post_type' => $subject . '_lessons', 'post_title' => $title, 'post_status' => 'draft' ),
			array( 'fs_lms_meta' => array( 'steps' => $steps ) )
		);
	}

	/** Курс со статусом draft (чтобы «не опубликован после блокировки» был осмысленным). */
	private function seedDraftCourse( int $id, string $subject, array $modules ): void {
		fs_test_seed_post(
			array( 'ID' => $id, 'post_type' => $subject . '_courses', 'post_title' => 'Курс ' . $id, 'post_status' => 'draft' ),
			array( 'fs_lms_meta' => array( 'modules' => $modules ) )
		);
	}

	public function test_publish_lesson_with_empty_step_is_blocked(): void {
		$this->seedLessonWithSteps( 10, 'inf', array( array( 'key' => 's1', 'type' => 'text', 'payload' => array( 'content' => '' ) ) ), 'Пустой урок' );
		$_POST = array( 'lesson_id' => '10', 'title' => 'New title', 'published' => '1' );
		$result = fs_test_capture_json( fn() => $this->callbacks->ajaxUpdateLessonMeta() );
		self::assertFalse( $result->success );
		self::assertNotSame( 'publish', get_post( 10 )->post_status );
	}

	public function test_publish_course_with_empty_text_step_is_blocked(): void {
		$this->seedLessonWithSteps( 10, 'inf', array(
			array( 'key' => 's1', 'type' => 'text', 'payload' => array( 'content' => '' ) ),
		), 'Урок А' );
		$this->seedDraftCourse( 1, 'inf', array( array( 'id' => 'm1', 'title' => 'M', 'lesson_ids' => array( 10 ) ) ) );
		$_POST = array( 'course_id' => '1', 'title' => 'Курс', 'status' => 'publish' );

		$r = fs_test_capture_json( fn() => $this->callbacks->ajaxSaveCourseMeta() );

		self::assertFalse( $r->success );
		self::assertStringContainsString( 'Урок А', json_encode( $r->payload, JSON_UNESCAPED_UNICODE ) );
		self::assertNotSame( 'publish', get_post( 1 )->post_status ); // курс НЕ опубликован
	}

	public function test_publish_course_with_ref_step_missing_is_blocked(): void {
		$this->seedLessonWithSteps( 10, 'inf', array(
			array( 'key' => 's1', 'type' => 'work', 'payload' => array( 'ref' => 0 ) ),
		), 'Урок Б' );
		$this->seedDraftCourse( 1, 'inf', array( array( 'id' => 'm1', 'title' => 'M', 'lesson_ids' => array( 10 ) ) ) );
		$_POST = array( 'course_id' => '1', 'title' => 'Курс', 'status' => 'publish' );

		$r = fs_test_capture_json( fn() => $this->callbacks->ajaxSaveCourseMeta() );

		self::assertFalse( $r->success );
		self::assertStringContainsString( 'Урок Б', json_encode( $r->payload, JSON_UNESCAPED_UNICODE ) );
	}

	public function test_publish_course_with_filled_steps_succeeds(): void {
		$this->seedLessonWithSteps( 10, 'inf', array(
			array( 'key' => 's1', 'type' => 'text', 'payload' => array( 'content' => 'Привет' ) ),
			array( 'key' => 's2', 'type' => 'work', 'payload' => array( 'ref' => 55 ) ),
		), 'Урок В' );
		$this->seedDraftCourse( 1, 'inf', array( array( 'id' => 'm1', 'title' => 'M', 'lesson_ids' => array( 10 ) ) ) );
		$_POST = array( 'course_id' => '1', 'title' => 'Курс', 'status' => 'publish' );

		$r = fs_test_capture_json( fn() => $this->callbacks->ajaxSaveCourseMeta() );

		self::assertTrue( $r->success );
		self::assertSame( 'publish', get_post( 1 )->post_status );
	}

	public function test_save_draft_with_empty_step_is_not_blocked(): void {
		// Сохранение черновика пустые шаги не проверяет — блокировка только при публикации.
		$this->seedLessonWithSteps( 10, 'inf', array(
			array( 'key' => 's1', 'type' => 'text', 'payload' => array( 'content' => '' ) ),
		), 'Урок Г' );
		$this->seedDraftCourse( 1, 'inf', array( array( 'id' => 'm1', 'title' => 'M', 'lesson_ids' => array( 10 ) ) ) );
		$_POST = array( 'course_id' => '1', 'title' => 'Курс', 'status' => 'draft' );

		$r = fs_test_capture_json( fn() => $this->callbacks->ajaxSaveCourseMeta() );

		self::assertTrue( $r->success );
	}
}
