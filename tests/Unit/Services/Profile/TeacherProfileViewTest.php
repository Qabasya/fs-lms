<?php

declare( strict_types=1 );

namespace Unit\Services\Profile;

use Inc\DTO\Profile\ProfileContext;
use Inc\Enums\Access\Capability;
use Inc\Enums\Access\UserRole;
use Inc\Managers\Course\CourseManager;
use Inc\Repositories\OptionsRepositories\SubjectRepository;
use Inc\Repositories\WPDBRepositories\GroupsRepository;
use Inc\DTO\Subject\SubjectDTO;
use Inc\Services\Exam\ExamAccessGuard;
use Inc\Services\Profile\TeacherProfileView;
use PHPUnit\Framework\TestCase;

class TeacherProfileViewTest extends TestCase {

	private TeacherProfileView $view;
	private ExamAccessGuard $guard;
	private SubjectRepository $subjects;

	protected function setUp(): void {
		parent::setUp();
		$groups = $this->createMock( GroupsRepository::class );
		$groups->method( 'findAll' )->willReturn( array() );
		$groups->method( 'findByTeacherId' )->willReturn( array() );

		$this->guard    = $this->createStub( ExamAccessGuard::class );
		$this->subjects = $this->createStub( SubjectRepository::class );
		$this->subjects->method( 'readActive' )->willReturn( array( new SubjectDTO( 'inf_ege', 'Информатика ЕГЭ' ), new SubjectDTO( 'python', 'Python' ) ) );
		$this->subjects->method( 'getByKey' )->willReturnCallback( static fn ( string $key ): ?SubjectDTO => new SubjectDTO( $key, strtoupper( $key ) ) );
		$this->guard->method( 'manageableSubjectKeys' )->willReturn( array( 'inf_ege' ) );
		$this->guard->method( 'isExamAdministrator' )->willReturnCallback( static fn ( int $id ): bool => user_can( $id, Capability::ManageExams->value ) && user_can( $id, Capability::ManageLmsPlatform->value ) );

		$this->view = new TeacherProfileView( $groups, $this->createMock( CourseManager::class ), $this->subjects, $this->guard, $this->createStub( \Inc\Services\Profile\RankingAccessService::class ), $this->createStub( \Inc\Services\Profile\Learner\LearnerRankingSection::class ), $this->createStub( \Inc\Services\Course\TeacherGroupResolver::class ) );
		$GLOBALS['_test_user_can'] = array();
	}

	protected function tearDown(): void {
		unset( $GLOBALS['_test_user_can'], $GLOBALS['_fs_test_userdata'] );
		parent::tearDown();
	}

	private function grant( int $userId, Capability ...$caps ): void {
		foreach ( $caps as $cap ) {
			$GLOBALS['_test_user_can'][ $userId ][ $cap->value ] = true;
		}
	}

	/** T12.7: пункт «Группы» убран из меню, но экран остаётся в screens (маршрут жив). */
	public function test_course_picker_only_for_assignment_permission(): void {
		$ctx = new ProfileContext( 1, null, UserRole::FSTeacher, null, false );
		$this->grant( 1, Capability::ManageLmsTeaching );
		self::assertNull( $this->view->build( $ctx )['courses'] );
		$this->grant( 1, Capability::AssignGroupCourses );
		self::assertSame( 'assign_course', $this->view->build( $ctx )['courses']['actions']['assignCourse'] );
	}

	public function test_teacher_ktp_group_list_contains_only_own_and_covering_groups(): void {
		$own = (object) array( 'id' => 5, 'name' => 'Своя', 'subject_key' => 'inf_ege', 'teacher_id' => 1 );
		$covering = (object) array( 'id' => 7, 'name' => 'Замена', 'subject_key' => 'inf_ege', 'teacher_id' => 2 );
		$groups = $this->createMock( GroupsRepository::class );
		$groups->expects( $this->never() )->method( 'findAll' );
		$groups->method( 'findByTeacherId' )->with( 1 )->willReturn( array( $own ) );
		$groups->method( 'findById' )->with( 7 )->willReturn( $covering );
		$resolver = $this->createMock( \Inc\Services\Course\TeacherGroupResolver::class );
		$resolver->method( 'idsFor' )->with( 1, false )->willReturn( array( 5, 7 ) );
		$view = new TeacherProfileView( $groups, $this->createMock( CourseManager::class ), $this->subjects, $this->guard, $this->createStub( \Inc\Services\Profile\RankingAccessService::class ), $this->createStub( \Inc\Services\Profile\Learner\LearnerRankingSection::class ), $resolver );
		$GLOBALS['_test_user_can'][1] = UserRole::FSTeacher->capabilities();

		$built = $view->build( new ProfileContext( 1, null, UserRole::FSTeacher, null, false ) );
		self::assertSame( array( 5, 7 ), array_column( $built['groups'], 'id' ) );
		self::assertArrayNotHasKey( 'ktpGroups', $built );
		self::assertNull( $built['courses'] );

		// Дуал-роль преподаватель + методист не расширяет список групп.
		$GLOBALS['_test_user_can'][1] += UserRole::FSMethodist->capabilities();
		$built = $view->build( new ProfileContext( 1, null, UserRole::FSTeacher, null, false ) );
		self::assertSame( array( 5, 7 ), array_column( $built['groups'], 'id' ) );
		self::assertArrayNotHasKey( 'ktpGroups', $built );
		self::assertSame( 'assign_course', $built['courses']['actions']['assignCourse'] );

		$built = $view->build( new ProfileContext( 1, null, UserRole::FSMethodist, null, false ) );
		self::assertSame( array( 5, 7 ), array_column( $built['groups'], 'id' ) );
		self::assertFalse( $built['schedule']['canTeach'] );
	}

	public function test_admin_ktp_scope_survives_additional_roles(): void {
		$own = (object) array( 'id' => 5, 'name' => 'Своя', 'subject_key' => 'inf_ege', 'teacher_id' => 1 );
		$other = (object) array( 'id' => 8, 'name' => 'Чужая', 'subject_key' => 'inf_ege', 'teacher_id' => 2 );
		$groups = $this->createMock( GroupsRepository::class );
		$groups->method( 'findAll' )->willReturn( array( $own, $other ) );
		$groups->method( 'findByTeacherId' )->with( 1 )->willReturn( array() );
		$view = new TeacherProfileView( $groups, $this->createMock( CourseManager::class ), $this->subjects, $this->guard, $this->createStub( \Inc\Services\Profile\RankingAccessService::class ), $this->createStub( \Inc\Services\Profile\Learner\LearnerRankingSection::class ), $this->createStub( \Inc\Services\Course\TeacherGroupResolver::class ) );
		$user = new \WP_User();
		$GLOBALS['_fs_test_userdata'][1] = $user;
		foreach ( array(
			array( UserRole::FSOffice->value, UserRole::FSMethodist->value ),
			array( UserRole::FSTeacher->value, UserRole::FSMethodist->value, UserRole::FSOffice->value ),
			array( 'administrator' ),
			array( 'administrator', UserRole::FSMethodist->value ),
			array( 'administrator', UserRole::FSTeacher->value, UserRole::FSMethodist->value ),
		) as $roles ) {
			$user->roles = $roles;
			$this->grant( 1, Capability::AssignGroupCourses );
			$role = UserRole::primaryViewRole( $roles ) ?? UserRole::primaryForCabinet( $roles );
			$built = $view->build( new ProfileContext( 1, null, $role, null, false ) );
			self::assertSame( array( 5, 8 ), array_column( $built['ktpGroups'] ?? $built['groups'], 'id' ), implode( ', ', $roles ) );
			if ( UserRole::FSTeacher === $role ) {
				self::assertSame( array(), $built['groups'] );
			}
			if ( UserRole::FSMethodist === $role ) {
				self::assertFalse( $built['schedule']['canTeach'] );
			}
		}
	}

	public function test_methodist_without_assignments_has_no_groups_even_with_course_rights(): void {
		$user = new \WP_User();
		$user->roles = array( UserRole::FSMethodist->value );
		$GLOBALS['_fs_test_userdata'][1] = $user;
		$GLOBALS['_test_user_can'][1] = UserRole::FSMethodist->capabilities();
		$built = $this->view->build( new ProfileContext( 1, null, UserRole::FSMethodist, null, false ) );
		self::assertSame( array(), $built['ktpGroups'] ?? $built['groups'] );
	}

	public function test_methodist_has_ktp_without_teaching_tools(): void {
		$this->grant( 1, Capability::AssignGroupCourses );
		$built = $this->view->build( new ProfileContext( 1, null, UserRole::FSMethodist, null, false ) );
		self::assertSame( array( 'ktp' ), $built['screens'] );
		self::assertFalse( $built['schedule']['canTeach'] );
		self::assertSame( array( 'getCalendar', 'publish', 'unpublish' ), array_keys( $built['schedule']['actions'] ) );
		self::assertArrayNotHasKey( 'works', $built );
		self::assertSame( 'assign_course', $built['courses']['actions']['assignCourse'] );
	}

	public function test_teacher_nav_excludes_groups_but_screens_keeps_it(): void {
		$ctx  = new ProfileContext( 1, null, UserRole::FSTeacher, null, false );
		$built = $this->view->build( $ctx );

		$navKeys = array_column( $built['nav'], 'key' );
		self::assertNotContains( 'groups', $navKeys );
		self::assertContains( 'groups', $built['screens'] );
		self::assertNotContains( 'journal', $navKeys );
		self::assertContains( 'journal', $built['screens'] );
	}

	public function test_office_gets_substitutions_screen_groups_still_hidden_from_nav(): void {
		$ctx  = new ProfileContext( 1, null, UserRole::FSOffice, null, false );
		$built = $this->view->build( $ctx );

		$navKeys = array_column( $built['nav'], 'key' );
		self::assertNotContains( 'groups', $navKeys );
		self::assertContains( 'substitutions', $navKeys );
		self::assertContains( 'substitutions', $built['screens'] );
	}

	public function test_teacher_does_not_get_substitutions(): void {
		$ctx  = new ProfileContext( 1, null, UserRole::FSTeacher, null, false );
		$built = $this->view->build( $ctx );

		self::assertNotContains( 'substitutions', array_column( $built['nav'], 'key' ) );
		self::assertNotContains( 'substitutions', $built['screens'] );
	}
	public function test_exam_nav_present_for_user_with_manage_exams(): void {
		$this->grant( 1, Capability::ManageExams );

		$built = $this->view->build( new ProfileContext( 1, null, UserRole::FSTeacher, null, false ) );

		self::assertSame(
			array( 'exam-conduct' ),
			array_column( $built['examNav'], 'key' )
		);
		self::assertSame( array( 'Проведение экзамена' ), array_column( $built['examNav'], 'label' ) );
		foreach ( array( 'exam-conduct' ) as $screen ) {
			self::assertContains( $screen, $built['screens'] );
		}
		self::assertNotContains( 'exam-payments', $built['screens'] );
	}

	public function test_exam_nav_absent_without_capability(): void {
		$built = $this->view->build( new ProfileContext( 1, null, UserRole::FSTeacher, null, false ) );

		self::assertSame( array(), $built['examNav'] );
		self::assertArrayNotHasKey( 'exams', $built, 'Блока конфига экзаменов без права нет.' );
		self::assertNotContains( 'exam-plan', $built['screens'] );
	}

	/** Преподаватель без групп по экзаменационным предметам (inf_ege, inf_oge) разделов экзаменов не видит. */
	public function test_exam_nav_hidden_for_teacher_without_exam_subjects(): void {
		$this->grant( 1, Capability::ManageExams );
		$guard = $this->createStub( ExamAccessGuard::class );
		$guard->method( 'manageableSubjectKeys' )->willReturn( array() );
		$groups = $this->createStub( GroupsRepository::class );
		$groups->method( 'findAll' )->willReturn( array() );
		$groups->method( 'findByTeacherId' )->willReturn( array() );
		$view  = new TeacherProfileView( $groups, $this->createMock( CourseManager::class ), $this->subjects, $guard, $this->createStub( \Inc\Services\Profile\RankingAccessService::class ), $this->createStub( \Inc\Services\Profile\Learner\LearnerRankingSection::class ), $this->createStub( \Inc\Services\Course\TeacherGroupResolver::class ) );

		$built = $view->build( new ProfileContext( 1, null, UserRole::FSTeacher, null, false ) );

		self::assertSame( array(), $built['examNav'] );
		self::assertArrayNotHasKey( 'exams', $built );
		self::assertNotContains( 'exam-plan', $built['screens'] );
	}

	public function test_office_sees_only_payments_item(): void {
		$this->grant( 1, Capability::ResolveExamPayments );

		$built = $this->view->build( new ProfileContext( 1, null, UserRole::FSOffice, null, false ) );

		self::assertSame( array( 'exam-payments' ), array_column( $built['examNav'], 'key' ) );
		self::assertContains( 'exam-payments', $built['screens'] );
		self::assertNotContains( 'exam-plan', $built['screens'] );
		self::assertArrayHasKey( 'exams', $built );
	}

	public function test_admin_without_lms_role_sees_exam_nav(): void {
		// Администратор WP без LMS-роли получает витрину офиса: меню — по праву, а не по роли.
		$this->grant( 1, Capability::ManageExams, Capability::ResolveExamPayments, Capability::ManageLmsPlatform );

		$built = $this->view->build( new ProfileContext( 1, null, UserRole::FSOffice, null, false ) );

		self::assertSame( 5, count( $built['examNav'] ) );
		self::assertSame( 'exam-payments', $built['examNav'][4]['key'] );
	}

	public function test_exam_screens_not_in_main_nav(): void {
		$this->grant( 1, Capability::ManageExams, Capability::ResolveExamPayments );

		$navKeys = array_column( $this->view->build( new ProfileContext( 1, null, UserRole::FSTeacher, null, false ) )['nav'], 'key' );

		foreach ( array( 'exam-conduct', 'exam-stats', 'exam-plan', 'exam-results', 'exam-payments' ) as $screen ) {
			self::assertNotContains( $screen, $navKeys );
		}
	}

	public function test_exams_config_carries_nonce_actions_and_manageable_subjects_only(): void {
		$this->grant( 1, Capability::ManageExams );

		$exams = $this->view->build( new ProfileContext( 1, null, UserRole::FSTeacher, null, false ) )['exams'];

		self::assertNotSame( '', $exams['nonce'] );
		self::assertSame( 'get_exam_plan', $exams['actions']['getPlan'] );
		self::assertSame( 'save_exam_session', $exams['actions']['saveSession'] );
		self::assertSame( array( array( 'key' => 'inf_ege', 'name' => 'INF_EGE' ) ), $exams['subjects' ], 'Только предметы, которыми он вправе управлять (по guard).' );
		self::assertArrayNotHasKey( 'guestSignupReady', $exams, 'Готовность гостевой записи теперь приходит с чек-листом плана (launch).' );
	}
}
