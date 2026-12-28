<?php

declare( strict_types=1 );

namespace Unit\Services\Course;

use Inc\Managers\Wp\PostManager;
use Inc\Repositories\OptionsRepositories\SubjectRepository;
use Inc\Services\Course\CourseAuthoringService;
use PHPUnit\Framework\TestCase;

class CourseAuthoringServiceTest extends TestCase {

	private CourseAuthoringService $service;

	protected function setUp(): void {
		parent::setUp();
		fs_test_reset_posts();
		$GLOBALS['_test_options'] = array();
		$posts = new PostManager();
		$subjects = new SubjectRepository();
		$access = $this->createStub( \Inc\Services\Course\CourseMaterialAccessService::class );
		$access->method( 'lessonAccess' )->willReturn( true );
		$this->service = new CourseAuthoringService( $posts, $subjects, $access, new \Inc\Services\Course\ContentUsageService( $posts, $subjects ) );
	}

	public function test_lesson_candidates_are_scoped_to_subject(): void {
		fs_test_seed_post( array( 'ID' => 1, 'post_type' => 'inf_lessons', 'post_title' => 'Урок 1' ) );
		fs_test_seed_post( array( 'ID' => 2, 'post_type' => 'rus_lessons', 'post_title' => 'Чужой' ) );

		$ids = array_column( $this->service->getLessonCandidates( 'inf', 'subject' ), 'id' );

		self::assertSame( array( 1 ), $ids );
	}

	public function test_all_subjects_candidates_span_every_subject(): void {
		$GLOBALS['_test_options']['fs_lms_subjects_list'] = array(
			'inf' => array( 'key' => 'inf', 'name' => 'Информатика' ),
			'rus' => array( 'key' => 'rus', 'name' => 'Русский' ),
		);
		fs_test_seed_post( array( 'ID' => 1, 'post_type' => 'inf_lessons', 'post_title' => 'Python #1' ) );
		fs_test_seed_post( array( 'ID' => 2, 'post_type' => 'rus_lessons', 'post_title' => 'Сочинение' ) );

		$rows = $this->service->getLessonCandidatesAllSubjects( '' );

		self::assertSame( array( 1, 2 ), array_column( $rows, 'id' ) );
		self::assertSame( array( 'Информатика', 'Русский' ), array_column( $rows, 'subject_name' ) );
	}

	public function test_validate_lesson_ids_drops_foreign(): void {
		fs_test_seed_post( array( 'ID' => 1, 'post_type' => 'inf_lessons' ) );
		fs_test_seed_post( array( 'ID' => 2, 'post_type' => 'inf_courses' ) );

		self::assertSame( array( 1 ), $this->service->validateLessonIds( 'inf', array( 1, 2 ) ) );
	}
}
