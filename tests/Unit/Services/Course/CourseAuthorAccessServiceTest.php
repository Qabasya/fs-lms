<?php

declare( strict_types=1 );

namespace Unit\Services\Course;

use Inc\Enums\Access\Capability;
use Inc\Enums\Access\UserRole;
use Inc\Enums\Course\CourseAuthorAccess;
use Inc\Enums\Wp\PostMetaName;
use Inc\Managers\Course\CourseManager;
use Inc\Managers\Course\LessonManager;
use Inc\Managers\Person\UserManager;
use Inc\Managers\Wp\PostManager;
use Inc\Repositories\WPDBRepositories\GroupsRepository;
use Inc\Services\Course\CourseAuthorAccessService;
use Inc\Services\Course\CourseBuilderService;
use Inc\Services\Course\ContentCloneService;
use Inc\Services\Course\ContentUsageService;
use Inc\Services\Course\CourseMaterialAccessService;
use Inc\Services\Course\OpenCourseValidator;
use Inc\Services\Course\SelfPacedContentGuard;
use Inc\Services\Course\SelfPacedCourseService;
use Inc\Repositories\OptionsRepositories\SubjectRepository;
use Inc\Repositories\OptionsRepositories\MetaBoxRepository;
use Inc\Services\Template\TemplateResolver;
use PHPUnit\Framework\TestCase;

class CourseAuthorAccessServiceTest extends TestCase {
	private CourseManager $courses;
	private CourseAuthorAccessService $access;
	private ?\Closure $beforeLock = null;

	protected function setUp(): void {
		parent::setUp();
		fs_test_reset_posts();
		foreach ( array( 11, 12, 13, 14 ) as $id ) {
			$user = new \WP_User();
			$user->ID = $id;
			$user->roles = array( UserRole::FSMethodist->value );
			$GLOBALS['_fs_test_userdata'][ $id ] = $user;
			$GLOBALS['_test_user_can'][ $id ][ Capability::AuthorLmsCourses->value ] = true;
		}
		$this->courses = new CourseManager( new PostManager() );
		$groups = $this->createMock( GroupsRepository::class );
		$groups->method( 'withCourseTransaction' )->willReturnCallback( function ( int $id, callable $fn ): mixed {
			if ( null !== $this->beforeLock ) {
				( $this->beforeLock )();
			}
			return $fn();
		} );
		$this->access = new CourseAuthorAccessService( $this->courses, new UserManager(), $groups );
		fs_test_seed_post( array( 'ID' => 80, 'post_type' => 'inf_courses', 'post_author' => 11, 'post_status' => 'draft' ),
			array( PostMetaName::Meta->value => array( 'modules' => array() ) ) );
	}

	protected function tearDown(): void {
		foreach ( array( 11, 12, 13, 14 ) as $id ) {
			unset( $GLOBALS['_fs_test_userdata'][ $id ], $GLOBALS['_test_user_can'][ $id ] );
		}
		parent::tearDown();
	}

	public function test_subject_scope_intersects_ownership_and_collaboration_and_revokes_immediately(): void {
		$previous = $GLOBALS['_test_options'] ?? array();
		try {
			$this->courses->saveCollaborators( 80, array( 12 => 'view' ) );
			$GLOBALS['_test_options']['fs_lms_staff_subject_access'] = '1';
			$GLOBALS['_test_options']['fs_lms_subjects_list'] = array( 'inf' => array( 'key' => 'inf', 'name' => 'Информатика' ) );
			self::assertNull( $this->access->forCourse( 80, 11 ) );
			update_user_meta( 11, 'fs_lms_staff_subjects', array( 'inf' ) );
			update_user_meta( 12, 'fs_lms_staff_subjects', array( 'inf' ) );
			update_user_meta( 13, 'fs_lms_staff_subjects', array( 'inf' ) );
			self::assertSame( CourseAuthorAccess::Owner, $this->access->forCourse( 80, 11 ) );
			self::assertSame( CourseAuthorAccess::View, $this->access->forCourse( 80, 12 ) );
			self::assertNull( $this->access->forCourse( 80, 13 ) );
			update_user_meta( 12, 'fs_lms_staff_subjects', array() );
			self::assertNull( $this->access->forCourse( 80, 12 ) );
		} finally {
			$GLOBALS['_test_options'] = $previous;
			foreach ( array( 11, 12, 13 ) as $id ) { unset( $GLOBALS['_test_user_meta'][ $id ] ); }
		}
	}

	public function test_explicit_grants_do_not_extend_to_unrelated_courses_or_roles(): void {
		self::assertSame( CourseAuthorAccess::Owner, $this->access->forCourse( 80, 11 ) );
		self::assertNull( $this->access->forCourse( 80, 14 ) );
		self::assertTrue( $this->access->change( 80, 11, 12, CourseAuthorAccess::View ) );
		self::assertFalse( $this->access->change( 80, 11, 12, CourseAuthorAccess::View ) );
		self::assertSame( CourseAuthorAccess::View, $this->access->forCourse( 80, 12 ) );
		self::assertFalse( $this->access->forCourse( 80, 12 )->canEdit() );
		fs_test_seed_post( array( 'ID' => 81, 'post_type' => 'inf_courses', 'post_author' => 11, 'post_status' => 'draft' ) );
		self::assertNull( $this->access->forCourse( 81, 12 ) );
		$GLOBALS['_fs_test_userdata'][12]->roles = array( UserRole::FSTeacher->value );
		self::assertNull( $this->access->forCourse( 80, 12 ) );
	}

	public function test_private_subject_is_checked_in_bank_search_and_native_direct_access(): void {
		$previous = $GLOBALS['_test_options'] ?? array();
		try {
			$GLOBALS['_test_options']['fs_lms_staff_subject_access'] = '1';
			$GLOBALS['_test_options']['fs_lms_subjects_list'] = array( 'inf' => array( 'key' => 'inf', 'name' => 'Информатика' ), 'math' => array( 'key' => 'math', 'name' => 'Математика' ) );
			update_user_meta( 11, 'fs_lms_staff_subjects', array( 'inf' ) );
			foreach ( array( 91 => 'inf', 92 => 'math', 93 => '' ) as $id => $subject ) {
				fs_test_seed_post( array( 'ID' => $id, 'post_type' => 'fs_lms_problems', 'post_author' => 11, 'post_status' => 'publish' ), array( PostMetaName::BankTaskSubject->value => $subject ) );
			}
			$posts = new PostManager();
			$usage = new ContentUsageService( $posts, $this->createStub( SubjectRepository::class ) );
			$material = new CourseMaterialAccessService( $posts, $this->courses, $usage, $this->access );
			$native = new \Inc\Services\Course\CourseNativeAccessService( $posts, $this->courses, $this->access, $material );
			self::assertTrue( $material->canReadMaterial( 91, 11 ) );
			self::assertFalse( $material->canReadMaterial( 92, 11 ) );
			self::assertFalse( $material->canEditMaterial( 92, 11 ) );
			self::assertFalse( $material->canReadMaterial( 93, 11 ) );
			self::assertSame( array( 91 ), array_column( $material->searchReadable( 'fs_lms_problems', array(), 11 ), 'ID' ) );
			self::assertSame( array( 'do_not_allow' ), $native->mapCapabilities( array( 'edit_posts' ), 'edit_post', 11, array( 92 ) ) );
			self::assertSame( array( 'do_not_allow' ), $native->mapCapabilities( array( 'read' ), 'read_post', 11, array( 92 ) ) );
			update_user_meta( 11, 'fs_lms_staff_subjects', array() );
			self::assertSame( array(), $material->searchReadable( 'fs_lms_problems', array(), 11 ) );
		} finally {
			$GLOBALS['_test_options'] = $previous;
			unset( $GLOBALS['_test_user_meta'][11] );
		}
	}

	public function test_editor_can_change_other_grants_but_cannot_change_own_or_owner(): void {
		$this->access->change( 80, 11, 12, CourseAuthorAccess::Edit );
		self::assertTrue( $this->access->change( 80, 12, 13, CourseAuthorAccess::View ) );
		foreach ( array( 11, 12 ) as $target ) {
			try {
				$this->access->change( 80, 12, $target, null );
				self::fail( 'Protected grant was modified.' );
			} catch ( \InvalidArgumentException ) {}
		}
		self::assertSame( array( 12 => 'edit', 13 => 'view' ), $this->courses->collaborators( 80 ) );
		$this->expectException( \InvalidArgumentException::class );
		$this->access->change( 80, 13, 14, CourseAuthorAccess::Edit );
	}

	public function test_permission_is_checked_after_lock_when_editor_has_been_revoked(): void {
		$this->access->change( 80, 11, 12, CourseAuthorAccess::Edit );
		$this->beforeLock = fn() => $this->courses->saveCollaborators( 80, array() );
		try {
			$this->access->change( 80, 12, 13, CourseAuthorAccess::View );
			self::fail( 'Revoked collaborator retained write access.' );
		} catch ( \InvalidArgumentException ) {
			self::assertSame( array(), $this->courses->collaborators( 80 ) );
		}
	}

	public function test_shared_lesson_can_be_read_but_requires_write_access_to_all_its_courses(): void {
		$posts = new PostManager();
		$module = array( 'id' => 'm1', 'title' => 'Модуль', 'lesson_ids' => array( 90 ) );
		fs_test_seed_post( array( 'ID' => 90, 'post_type' => 'inf_lessons', 'post_author' => 11, 'post_status' => 'draft' ) );
		fs_test_seed_post( array( 'ID' => 81, 'post_type' => 'inf_courses', 'post_author' => 13, 'post_status' => 'draft' ),
			array( PostMetaName::Meta->value => array( 'modules' => array( $module ) ) ) );
		update_post_meta( 80, PostMetaName::Meta->value, array( 'modules' => array( $module ) ) );
		$usage = new \Inc\Services\Course\ContentUsageService( $posts, $this->createStub( \Inc\Repositories\OptionsRepositories\SubjectRepository::class ) );
		$material = new \Inc\Services\Course\CourseMaterialAccessService( $posts, $this->courses, $usage, $this->access );
		self::assertTrue( $material->canReadLesson( 90, 11 ) );
		self::assertFalse( $material->canEditLesson( 90, 11 ) );
		self::assertFalse( $material->canReadLesson( 90, 14 ) );
		$this->access->change( 81, 13, 11, CourseAuthorAccess::Edit );
		self::assertTrue( $material->canEditLesson( 90, 11 ) );
		self::assertFalse( $material->canShareLesson( 90, 11 ) );
		$this->access->change( 81, 13, 11, null );
		self::assertFalse( $material->canEditLesson( 90, 11 ) );
	}

	public function test_coauthor_cannot_extend_original_work_reference_to_another_course(): void {
		$posts = new PostManager();
		fs_test_seed_post( array( 'ID' => 91, 'post_type' => 'inf_works', 'post_author' => 11, 'post_status' => 'draft' ), array( PostMetaName::Meta->value => array( 'item_ids' => array() ) ) );
		fs_test_seed_post( array( 'ID' => 90, 'post_type' => 'inf_lessons', 'post_author' => 11, 'post_status' => 'draft' ), array( PostMetaName::Meta->value => array( 'steps' => array(
			array( 'key' => 's1', 'type' => 'work', 'payload' => array( 'ref' => 91 ) ),
		) ) ) );
		fs_test_seed_post( array( 'ID' => 92, 'post_type' => 'inf_lessons', 'post_author' => 11, 'post_status' => 'draft' ) );
		fs_test_seed_post( array( 'ID' => 93, 'post_type' => 'inf_lessons', 'post_author' => 12, 'post_status' => 'draft' ) );
		update_post_meta( 80, PostMetaName::Meta->value, array( 'modules' => array( array( 'id' => 'm1', 'title' => 'Модуль', 'lesson_ids' => array( 90, 92 ) ) ) ) );
		$this->access->change( 80, 11, 12, CourseAuthorAccess::Edit );
		$usage = new \Inc\Services\Course\ContentUsageService( $posts, $this->createStub( \Inc\Repositories\OptionsRepositories\SubjectRepository::class ) );
		$material = new \Inc\Services\Course\CourseMaterialAccessService( $posts, $this->courses, $usage, $this->access );
		self::assertTrue( $material->canReadMaterial( 91, 12 ) );
		self::assertTrue( $material->canEditMaterial( 91, 12 ) );
		self::assertTrue( $material->canLinkMaterial( 91, 92, 12 ), 'Link inside the same course does not widen access.' );
		self::assertFalse( $material->canLinkMaterial( 91, 93, 12 ), 'A live reference in another course would survive revocation.' );
		self::assertTrue( $material->canLinkMaterial( 91, 93, 11 ), 'The owner may share the source.' );
		$this->access->change( 80, 11, 12, null );
		self::assertFalse( $material->canLinkMaterial( 91, 92, 12 ) );
	}

	public function test_native_course_permissions_allow_read_and_edit_but_only_owner_can_delete(): void {
		$posts = new PostManager();
		$usage = new \Inc\Services\Course\ContentUsageService( $posts, $this->createStub( \Inc\Repositories\OptionsRepositories\SubjectRepository::class ) );
		$material = new \Inc\Services\Course\CourseMaterialAccessService( $posts, $this->courses, $usage, $this->access );
		$native = new \Inc\Services\Course\CourseNativeAccessService( $posts, $this->courses, $this->access, $material );
		$caps = array( 'edit_fs_lms_contents' );
		$this->access->change( 80, 11, 12, CourseAuthorAccess::View );
		$this->access->change( 80, 11, 13, CourseAuthorAccess::Edit );
		self::assertSame( $caps, $native->mapCapabilities( $caps, 'read_post', 12, array( 80 ) ) );
		self::assertSame( array( 'do_not_allow' ), $native->mapCapabilities( $caps, 'edit_post', 12, array( 80 ) ) );
		self::assertSame( $caps, $native->mapCapabilities( $caps, 'edit_post', 13, array( 80 ) ) );
		self::assertSame( array( 'do_not_allow' ), $native->mapCapabilities( $caps, 'delete_post', 13, array( 80 ) ) );
		self::assertSame( array( 'do_not_allow' ), $native->mapCapabilities( $caps, 'read_post', 14, array( 80 ) ) );
		self::assertSame( $caps, $native->mapCapabilities( $caps, 'delete_post', 11, array( 80 ) ) );
		$GLOBALS['_fs_test_user_id'] = 13;
		try {
			self::assertSame( 11, $native->preserveOwner( array( 'post_author' => 13 ), array( 'ID' => 80 ) )['post_author'] );
		} finally {
			unset( $GLOBALS['_fs_test_user_id'] );
		}
	}

	public function test_private_media_follows_task_authoring_scope(): void {
		$posts = $this->getMockBuilder( PostManager::class )->onlyMethods( array( 'attachmentParentIds' ) )->getMock();
		$posts->method( 'attachmentParentIds' )->willReturn( array( 90, 91 ) );
		$usage = new \Inc\Services\Course\ContentUsageService( $posts, $this->createStub( \Inc\Repositories\OptionsRepositories\SubjectRepository::class ) );
		$material = new \Inc\Services\Course\CourseMaterialAccessService( $posts, $this->courses, $usage, $this->access );
		$native = new \Inc\Services\Course\CourseNativeAccessService( $posts, $this->courses, $this->access, $material );
		fs_test_seed_post( array( 'ID' => 90, 'post_type' => 'inf_tasks', 'post_author' => 11, 'post_status' => 'draft' ) );
		fs_test_seed_post( array( 'ID' => 91, 'post_type' => 'inf_tasks', 'post_author' => 11, 'post_status' => 'publish' ) );
		fs_test_seed_post( array( 'ID' => 92, 'post_type' => 'attachment', 'post_parent' => 90, 'post_author' => 11 ) );
		$caps = array( 'edit_posts' );
		self::assertSame( $caps, $native->mapCapabilities( $caps, 'delete_post', 11, array( 92 ) ) );
		self::assertSame( array( 'do_not_allow' ), $native->mapCapabilities( $caps, 'delete_post', 12, array( 92 ) ) );
		self::assertSame( array( 'do_not_allow' ), $native->mapCapabilities( $caps, 'read_post', 12, array( 92 ) ) );
		$GLOBALS['_fs_test_user_id'] = 12;
		try {
			self::assertSame( array( 90 ), $native->filterMediaList( array() )['post_parent__not_in'] );
			self::assertSame( array( 0 ), $native->filterMediaList( array( 'post_parent__in' => array( 90 ) ) )['post__in'] );
		} finally {
			unset( $GLOBALS['_fs_test_user_id'] );
		}
	}

	public function test_native_counts_only_include_courses_available_to_actor(): void {
		$posts = new PostManager();
		$usage = new \Inc\Services\Course\ContentUsageService( $posts, $this->createStub( \Inc\Repositories\OptionsRepositories\SubjectRepository::class ) );
		$material = new \Inc\Services\Course\CourseMaterialAccessService( $posts, $this->courses, $usage, $this->access );
		$native = new \Inc\Services\Course\CourseNativeAccessService( $posts, $this->courses, $this->access, $material );
		fs_test_seed_post( array( 'ID' => 81, 'post_type' => 'inf_courses', 'post_author' => 13, 'post_status' => 'publish' ) );
		fs_test_seed_post( array( 'ID' => 82, 'post_type' => 'inf_courses', 'post_author' => 12, 'post_status' => 'trash' ) );
		$this->access->change( 80, 11, 12, CourseAuthorAccess::View );
		$counts = $native->countsFor( (object) array( 'draft' => 1, 'publish' => 1, 'trash' => 1 ), 'inf_courses', 12 );
		self::assertSame( array( 'draft' => 1, 'publish' => 0, 'trash' => 1 ), (array) $counts );
	}

	public function test_task_bank_fills_pages_after_excluding_private_material(): void {
		$posts = new PostManager();
		$usage = new \Inc\Services\Course\ContentUsageService( $posts, $this->createStub( \Inc\Repositories\OptionsRepositories\SubjectRepository::class ) );
		$material = new \Inc\Services\Course\CourseMaterialAccessService( $posts, $this->courses, $usage, $this->access );
		for ( $id = 100; $id < 250; $id++ ) {
			fs_test_seed_post( array( 'ID' => $id, 'post_type' => 'inf_tasks', 'post_author' => 11, 'post_status' => $id < 200 ? 'draft' : 'publish' ) );
		}
		$first = $material->searchReadable( 'inf_tasks', array( 'limit' => 40 ), 12 );
		$second = $material->searchReadable( 'inf_tasks', array( 'limit' => 40, 'offset' => 40 ), 12 );
		self::assertSame( range( 200, 239 ), array_column( $first, 'ID' ) );
		self::assertSame( range( 240, 249 ), array_column( $second, 'ID' ) );
	}

	public function test_private_work_and_task_follow_course_access_even_with_separate_ids(): void {
		$posts = new PostManager();
		$subjects = $this->createStub( \Inc\Repositories\OptionsRepositories\SubjectRepository::class );
		$subjects->method( 'readAll' )->willReturn( array( (object) array( 'key' => 'inf' ) ) );
		$usage = new \Inc\Services\Course\ContentUsageService( $posts, $subjects );
		$material = new \Inc\Services\Course\CourseMaterialAccessService( $posts, $this->courses, $usage, $this->access );
		fs_test_seed_post( array( 'ID' => 90, 'post_type' => 'inf_lessons', 'post_author' => 11, 'post_status' => 'draft' ),
			array( PostMetaName::Meta->value => array( 'steps' => array( array( 'key' => 's1', 'type' => 'work', 'payload' => array( 'ref' => 91 ) ) ) ) ) );
		fs_test_seed_post( array( 'ID' => 91, 'post_type' => 'inf_works', 'post_author' => 11, 'post_status' => 'draft' ),
			array( PostMetaName::Meta->value => array( 'item_ids' => array( 92 ) ) ) );
		fs_test_seed_post( array( 'ID' => 92, 'post_type' => 'inf_tasks', 'post_author' => 11, 'post_status' => 'draft' ) );
		update_post_meta( 80, PostMetaName::Meta->value, array( 'modules' => array( array( 'id' => 'm', 'title' => 'M', 'lesson_ids' => array( 90 ) ) ) ) );
		$this->access->change( 80, 11, 12, CourseAuthorAccess::View );
		$this->access->change( 80, 11, 13, CourseAuthorAccess::Edit );
		foreach ( array( 90, 91, 92 ) as $id ) {
			self::assertFalse( $material->canReadMaterial( $id, 14 ) );
			self::assertTrue( $material->canReadMaterial( $id, 12 ) );
			self::assertFalse( $material->canEditMaterial( $id, 12 ) );
			self::assertTrue( $material->canEditMaterial( $id, 13 ) );
		}
		$this->access->change( 80, 11, 13, null );
		self::assertFalse( $material->canEditMaterial( 92, 13 ) );
	}

	public function test_builder_banks_and_import_check_current_course_grants_together(): void {
		$posts = new PostManager();
		$subjects = $this->createStub( SubjectRepository::class );
		$subjects->method( 'readAll' )->willReturn( array( (object) array( 'key' => 'inf' ) ) );
		$usage = new ContentUsageService( $posts, $subjects );
		$material = new CourseMaterialAccessService( $posts, $this->courses, $usage, $this->access );
		$clone = $this->createMock( ContentCloneService::class );
		$clone->expects( self::never() )->method( 'importLessons' );
		$groups = $this->createStub( GroupsRepository::class );
		$groups->method( 'withCourseTransaction' )->willReturnCallback( static fn( int $id, callable $fn ): mixed => $fn() );
		$builder = new CourseBuilderService( $this->courses, new LessonManager( $posts ), $posts, $clone, $groups, $this->createStub( OpenCourseValidator::class ), $usage, $this->createStub( SelfPacedCourseService::class ), $this->createStub( SelfPacedContentGuard::class ), $this->access, $material, new TemplateResolver( new MetaBoxRepository(), $posts ) );
		$meta = PostMetaName::Meta->value;
		fs_test_seed_post( array( 'ID' => 90, 'post_type' => 'inf_lessons', 'post_author' => 11, 'post_status' => 'draft' ), array( $meta => array( 'steps' => array( array( 'key' => 's1', 'type' => 'work', 'payload' => array( 'ref' => 91 ) ) ) ) ) );
		fs_test_seed_post( array( 'ID' => 91, 'post_type' => 'inf_works', 'post_author' => 11, 'post_status' => 'draft' ), array( $meta => array( 'item_ids' => array( 92 ) ) ) );
		fs_test_seed_post( array( 'ID' => 92, 'post_type' => 'inf_tasks', 'post_author' => 11, 'post_status' => 'draft' ) );
		update_post_meta( 80, $meta, array( 'modules' => array( array( 'id' => 'm', 'title' => 'M', 'lesson_ids' => array( 90 ) ) ) ) );
		fs_test_seed_post( array( 'ID' => 81, 'post_type' => 'inf_courses', 'post_author' => 14, 'post_status' => 'draft' ), array( $meta => array( 'modules' => array( array( 'id' => 'dest', 'title' => 'Destination', 'lesson_ids' => array() ) ) ) ) );
		$this->access->change( 80, 11, 12, CourseAuthorAccess::View );
		$this->access->change( 80, 11, 13, CourseAuthorAccess::Edit );
		$previous = $GLOBALS['_fs_test_user_id'] ?? 0;
		try {
			foreach ( array( 11 => 'owner', 12 => 'view', 13 => 'edit', 14 => null ) as $actor => $mode ) {
				$GLOBALS['_fs_test_user_id'] = $actor;
				self::assertSame( $mode, $builder->buildTree( 80 )['access_mode'] ?? null );
				foreach ( array( 'lesson' => 90, 'work' => 91, 'task' => 92 ) as $kind => $id ) {
					$result = $builder->bankCatalog( $kind, 'inf', '', '', 1, array() );
					self::assertSame( null === $mode ? array() : array( $id ), array_column( $result['rows'], 'id' ) );
					self::assertSame( null === $mode ? array() : array( 80 ), array_column( $result['filters']['course'], 'id' ) );
				}
				self::assertSame( null !== $mode, null !== $builder->previewLesson( 90 ) );
			}
			fs_test_seed_post( array( 'ID' => 93, 'post_type' => 'inf_lessons', 'post_author' => 14, 'post_status' => 'draft' ), array( $meta => array( 'steps' => array() ) ) );
			self::assertNotNull( $builder->previewLesson( 93 ) );
			self::assertNull( $builder->importLessonsFromSubject( 81, 'dest', array( 93, 90 ), 0, true ) );
			self::assertSame( array(), $this->courses->get( 81 )->modules[0]->lessonIds );
			$this->access->change( 80, 11, 12, null );
			$GLOBALS['_fs_test_user_id'] = 12;
			self::assertNull( $builder->buildTree( 80 ) );
			self::assertNull( $builder->previewLesson( 90 ) );
			self::assertSame( array(), $builder->bankCatalog( 'task', 'inf', '', '', 1, array() )['rows'] );
		} finally {
			$GLOBALS['_fs_test_user_id'] = $previous;
		}
	}

	public function test_admin_recovery_requires_ineligible_original_owner_and_preserves_program(): void {
		$GLOBALS['_test_user_can'][14][ Capability::Admin->value ] = true;
		$module = array( 'id' => 'm', 'title' => 'M', 'lesson_ids' => array( 90 ) );
		update_post_meta( 80, PostMetaName::Meta->value, array( 'modules' => array( $module ) ) );
		try {
			$this->access->recoverOwner( 80, 14, 12 );
			self::fail( 'Active owner cannot be replaced through recovery.' );
		} catch ( \InvalidArgumentException ) {}
		unset( $GLOBALS['_fs_test_userdata'][11] );
		$this->access->recoverOwner( 80, 14, 12 );
		self::assertSame( CourseAuthorAccess::Owner, $this->access->forCourse( 80, 12 ) );
		self::assertSame( array( 90 ), $this->courses->get( 80 )->lessonIds() );
	}

	public function test_grants_are_separate_from_course_structure_and_content_copy(): void {
		$this->access->change( 80, 11, 12, CourseAuthorAccess::Edit );
		$course = $this->courses->get( 80 );
		$this->courses->saveStructure( 80, $course );
		self::assertSame( array( 12 => 'edit' ), $this->courses->collaborators( 80 ) );
		$copy = $this->courses->create( 'inf', $course );
		self::assertSame( array(), $this->courses->collaborators( $copy ) );
	}
}
