<?php

declare( strict_types=1 );

namespace Unit\Cli;

use Inc\Cli\CourseAccessAuditCommand;
use Inc\DTO\Course\CourseDTO;
use Inc\DTO\Course\ModuleDTO;
use Inc\Managers\Assessment\AssessmentManager;
use Inc\Managers\Course\CourseManager;
use Inc\Managers\Course\LessonManager;
use Inc\Managers\Course\WorkManager;
use Inc\Managers\Wp\PostManager;
use Inc\Repositories\OptionsRepositories\SubjectRepository;
use Inc\Repositories\WPDBRepositories\GroupsRepository;
use Inc\Services\Course\CourseAuthorAccessService;
use PHPUnit\Framework\TestCase;

class CourseAccessAuditCommandTest extends TestCase {
	public function test_distinct_lessons_can_still_share_works_assessments_and_tasks(): void {
		fs_test_reset_posts();
		$posts = new PostManager();
		$courses = $this->createStub( CourseManager::class );
		$courses->method( 'getBankBySubject' )->willReturn( array(
			new CourseDTO( 1, 'inf', 'First', '', array( new ModuleDTO( 'a', 'A', array( 11 ) ) ), 5, 'publish' ),
			new CourseDTO( 2, 'inf', 'Second', '', array( new ModuleDTO( 'b', 'B', array( 12 ) ) ), 6, 'draft' ),
		) );
		foreach ( array( 11, 12 ) as $id ) {
			fs_test_seed_post( array( 'ID' => $id, 'post_type' => 'inf_lessons' ), array( 'fs_lms_meta' => array( 'steps' => array(
				array( 'key' => 'w', 'type' => 'work', 'payload' => array( 'ref' => 20 ) ),
				array( 'key' => 'a', 'type' => 'assessment', 'payload' => array( 'ref' => 21 ) ),
			) ) ) );
		}
		fs_test_seed_post( array( 'ID' => 20, 'post_type' => 'inf_works' ), array( 'fs_lms_meta' => array( 'item_ids' => array( 30, 31 ) ) ) );
		fs_test_seed_post( array( 'ID' => 21, 'post_type' => 'inf_assessments' ), array( 'fs_lms_meta' => array( 'task_ids' => array( 31 ) ) ) );
		fs_test_seed_post( array( 'ID' => 30, 'post_type' => 'inf_tasks', 'post_status' => 'publish' ) );
		fs_test_seed_post( array( 'ID' => 31, 'post_type' => 'fs_lms_problems', 'post_status' => 'publish' ) );
		$subjects = $this->createStub( SubjectRepository::class );
		$subjects->method( 'readAll' )->willReturn( array( (object) array( 'key' => 'inf' ) ) );
		$audit = new CourseAccessAuditCommand(
			$courses, $subjects, $this->createStub( GroupsRepository::class ), $this->createStub( CourseAuthorAccessService::class ),
			new LessonManager( $posts ), new WorkManager( $posts ), new AssessmentManager( $posts ), $posts,
		);
		$result = $audit->inventory();
		self::assertEmpty( $result['lessons_shared_between_courses'] );
		self::assertSame( array( 1, 2 ), $result['works_shared_between_courses'][20] );
		self::assertSame( array( 1, 2 ), $result['assessments_shared_between_courses'][21] );
		self::assertSame( array( 'course_ids' => array( 1, 2 ), 'public_trainer' => true ), $result['tasks_shared_between_courses'][30] );
		self::assertSame( array( 'course_ids' => array( 1, 2 ), 'public_trainer' => false ), $result['tasks_shared_between_courses'][31] );
	}
}
