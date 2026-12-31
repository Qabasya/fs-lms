<?php

declare( strict_types=1 );

namespace Unit\Callbacks\Profile;

use Inc\Callbacks\Profile\TeacherCoursesCallbacks;
use Inc\DTO\Course\CourseDTO;
use Inc\Managers\Course\CourseManager;
use Inc\DTO\Course\GroupLessonDTO;
use Inc\Repositories\WPDBRepositories\GroupLessonRepository;
use Inc\Repositories\WPDBRepositories\GroupsRepository;
use Inc\Services\Course\CoursePreviewAccessGuard;
use Inc\Services\Course\CoursePreviewService;
use PHPUnit\Framework\TestCase;

/**
 * Страница курса преподавателя: программа курса несёт признак `held` — урок
 * проведён (по дате) хотя бы в одной группе курса. По нему фронт сворачивает
 * непроведённые уроки, кроме двух ближайших.
 */
class TeacherCoursesCallbacksTest extends TestCase {

	private CourseManager&\PHPUnit\Framework\MockObject\MockObject $courses;
	private CoursePreviewService&\PHPUnit\Framework\MockObject\MockObject $preview;
	private CoursePreviewAccessGuard&\PHPUnit\Framework\MockObject\MockObject $guard;
	private GroupLessonRepository&\PHPUnit\Framework\MockObject\MockObject $groupLessons;
	private GroupsRepository&\PHPUnit\Framework\MockObject\MockObject $groups;
	private TeacherCoursesCallbacks $cb;

	protected function setUp(): void {
		parent::setUp();
		fs_test_reset_ajax();
		$GLOBALS['_fs_test_user_id'] = 7;

		$this->courses      = $this->createMock( CourseManager::class );
		$this->preview      = $this->createMock( CoursePreviewService::class );
		$this->guard        = $this->createMock( CoursePreviewAccessGuard::class );
		$this->groupLessons = $this->createMock( GroupLessonRepository::class );
		$this->groups       = $this->createMock( GroupsRepository::class );
		$this->cb           = new TeacherCoursesCallbacks( $this->courses, $this->preview, $this->guard, $this->groupLessons, $this->groups );
	}

	private function course(): CourseDTO {
		return new CourseDTO( 5, 'math', 'Курс', '', array(), 1, 'publish' );
	}

	public function test_marks_lessons_held_in_any_group(): void {
		$this->courses->method( 'get' )->willReturn( $this->course() );
		$this->guard->method( 'canViewProgram' )->willReturn( true );
		$this->preview->method( 'program' )->willReturn( array(
			array( 'title' => 'М1', 'lessons' => array(
				array( 'id' => 10, 'num' => 1, 'title' => 'A' ),
				array( 'id' => 11, 'num' => 2, 'title' => 'B' ),
			) ),
			array( 'title' => 'М2', 'lessons' => array(
				array( 'id' => 12, 'num' => 3, 'title' => 'C' ),
			) ),
		) );
		$this->groupLessons->expects( $this->once() )->method( 'listHeldLessonIdsByCourse' )
			->with( 5, $this->isType( 'string' ) )->willReturn( array( 10 ) );
		$_POST = array( 'course_id' => '5' );

		$res = fs_test_capture_json( fn() => $this->cb->ajaxGetTaughtCourseProgram() );

		self::assertTrue( $res->success );
		$modules = $res->payload['modules'];
		self::assertTrue( $modules[0]['lessons'][0]['held'] );
		self::assertFalse( $modules[0]['lessons'][1]['held'] );
		self::assertFalse( $modules[1]['lessons'][0]['held'] );
	}

	public function test_denies_when_preview_not_allowed(): void {
		$this->courses->method( 'get' )->willReturn( $this->course() );
		$this->guard->method( 'canViewProgram' )->willReturn( false );
		$this->groupLessons->expects( $this->never() )->method( 'listHeldLessonIdsByCourse' );
		$_POST = array( 'course_id' => '5' );

		self::assertFalse( fs_test_capture_json( fn() => $this->cb->ajaxGetTaughtCourseProgram() )->success );
	}

	public function test_teacher_view_cannot_inherit_author_or_office_access_to_foreign_course(): void {
		$this->courses->method( 'get' )->willReturn( $this->course() );
		$this->guard->expects( $this->once() )->method( 'teachingGroupsForCourse' )->with( 7, 5 )->willReturn( array() );
		$this->guard->expects( $this->never() )->method( 'canViewProgram' );
		$this->preview->expects( $this->never() )->method( 'program' );
		$_POST = array( 'course_id' => '5', 'teacher_view' => '1' );
		self::assertFalse( fs_test_capture_json( fn() => $this->cb->ajaxGetTaughtCourseProgram() )->success );
	}

	public function test_teacher_view_uses_covered_group_only_and_opens_delivery_not_preview(): void {
		$this->courses->method( 'get' )->willReturn( $this->course() );
		$this->guard->method( 'teachingGroupsForCourse' )->with( 7, 5 )->willReturn( array( (object) array( 'id' => 3, 'course_id' => 5 ) ) );
		$this->guard->expects( $this->never() )->method( 'canPreview' );
		$this->groupLessons->expects( $this->never() )->method( 'listHeldLessonIdsByCourse' );
		$this->groups->expects( $this->never() )->method( 'findByTeacherId' );
		$this->preview->method( 'program' )->willReturn( array(
			array( 'title' => 'M1', 'lessons' => array( array( 'id' => 10 ), array( 'id' => 11 ) ) ),
		) );
		$this->groupLessons->expects( $this->once() )->method( 'listByGroup' )->with( 3 )->willReturn( array(
			GroupLessonDTO::fromArray( array( 'id' => 31, 'group_id' => 3, 'lesson_id' => 10, 'position' => 1, 'scheduled_at' => '2000-01-01 10:00:00' ) ),
		) );
		$_POST = array( 'course_id' => '5', 'teacher_view' => '1' );
		$result = fs_test_capture_json( fn() => $this->cb->ajaxGetTaughtCourseProgram() );
		self::assertTrue( $result->success );
		self::assertFalse( $result->payload['can_preview'] );
		$lessons = $result->payload['modules'][0]['lessons'];
		self::assertTrue( $lessons[0]['held'] );
		self::assertStringContainsString( 'gid=3', $lessons[0]['teacher_url'] );
		self::assertFalse( $lessons[1]['held'] );
		self::assertSame( '', $lessons[1]['teacher_url'] );
	}

	public function test_teacher_gets_own_group_lesson_url_and_no_preview(): void {
		$this->courses->method( 'get' )->willReturn( $this->course() );
		$this->guard->method( 'canViewProgram' )->willReturn( true );
		$this->guard->method( 'canPreview' )->willReturn( false );
		$this->preview->method( 'program' )->willReturn( array(
			array( 'title' => 'М1', 'lessons' => array(
				array( 'id' => 10, 'num' => 1, 'title' => 'A' ),
				array( 'id' => 11, 'num' => 2, 'title' => 'B' ),
			) ),
		) );
		$this->groupLessons->method( 'listHeldLessonIdsByCourse' )->willReturn( array() );
		$this->groups->method( 'findByTeacherId' )->willReturn( array(
			(object) array( 'id' => 3, 'course_id' => 5 ),
			(object) array( 'id' => 4, 'course_id' => 99 ), // чужой курс — пропускается
		) );
		$this->groupLessons->expects( $this->once() )->method( 'listByGroup' )->with( 3 )->willReturn( array(
			GroupLessonDTO::fromArray( array( 'id' => 31, 'group_id' => 3, 'lesson_id' => 10, 'position' => 1 ) ),
		) );
		$_POST = array( 'course_id' => '5' );

		$res = fs_test_capture_json( fn() => $this->cb->ajaxGetTaughtCourseProgram() );

		self::assertTrue( $res->success );
		self::assertFalse( $res->payload['can_preview'] );
		$lessons = $res->payload['modules'][0]['lessons'];
		self::assertStringContainsString( 'gl=31', $lessons[0]['teacher_url'] );
		self::assertStringContainsString( 'gid=3', $lessons[0]['teacher_url'] );
		self::assertSame( '', $lessons[1]['teacher_url'] );
	}
}
