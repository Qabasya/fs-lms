<?php

declare( strict_types=1 );

namespace Unit\Services\Profile;

use Inc\DTO\Person\PersonDTO;
use Inc\DTO\Profile\ProfileContext;
use Inc\Enums\Access\Capability;
use Inc\Enums\Access\UserRole;
use Inc\Managers\Course\CourseManager;
use Inc\Repositories\OptionsRepositories\SubjectRepository;
use Inc\Repositories\WPDBRepositories\GroupsRepository;
use Inc\Repositories\WPDBRepositories\PersonRepository;
use Inc\Repositories\WPDBRepositories\StudentRecordRepository;
use Inc\Services\Shared\AvatarService;
use Inc\Services\Profile\LearnerProfileView;
use Inc\Services\Profile\ProfileNavigation;
use Inc\Services\Profile\ProfileViewResolver;
use Inc\Services\Exam\ExamAccessGuard;
use Inc\Services\Profile\TeacherProfileView;
use PHPUnit\Framework\TestCase;

/**
 * Приёмка per-role доступа (Эпик 8, T8.3): роль → витрина.
 * Препод/офис → инструменты препода; ученик/родитель → витрина учащегося;
 * методист/маркетолог → null (нет фронт-кабинета → редирект в админку).
 */
class ProfileViewResolverTest extends TestCase {

	private ProfileViewResolver $resolver;

	protected function setUp(): void {
		parent::setUp();
		$this->resolver = new ProfileViewResolver(
			$this->createMock( PersonRepository::class ),
			$this->createMock( StudentRecordRepository::class ),
			$this->createMock( GroupsRepository::class ),
			new TeacherProfileView(
				$this->createMock( GroupsRepository::class ),
				$this->createMock( CourseManager::class ),
				$this->createMock( SubjectRepository::class ),
				$this->createMock( ExamAccessGuard::class ),
				$this->createStub( \Inc\Services\Profile\RankingAccessService::class ),
				$this->createStub( \Inc\Services\Profile\Learner\LearnerRankingSection::class ),
				$this->createStub( \Inc\Services\Course\TeacherGroupResolver::class ),
			),
			new LearnerProfileView(),
			$this->createMock( SubjectRepository::class ),
			$this->createMock( \Inc\Services\Course\LiveLessonService::class ),
			$this->createMock( AvatarService::class ),
			$this->createStub( \Inc\Services\Profile\HomeLayoutService::class ),
			$this->createStub( \Inc\Services\Profile\RankingAccessService::class ),
			$this->createStub( \Inc\Services\Profile\Learner\LearnerRankingSection::class ),
			new ProfileNavigation(),
		);
	}

	public function test_teacher_and_office_get_teacher_view(): void {
		self::assertInstanceOf( TeacherProfileView::class, $this->resolver->viewFor( UserRole::FSTeacher ) );
		self::assertInstanceOf( TeacherProfileView::class, $this->resolver->viewFor( UserRole::FSOffice ) );
		self::assertInstanceOf( TeacherProfileView::class, $this->resolver->viewFor( UserRole::FSMethodist ) );
	}

	public function test_learner_roles_get_learner_view(): void {
		self::assertInstanceOf( LearnerProfileView::class, $this->resolver->viewFor( UserRole::FSStudent ) );
		self::assertInstanceOf( LearnerProfileView::class, $this->resolver->viewFor( UserRole::FSParent ) );
	}

	public function test_manage_zone_requires_capability_independently_of_learn_view(): void {
		$resolver = $this->resolverFor( UserRole::FSTeacher );
		try {
			$GLOBALS['_test_user_can'][21] = array( Capability::ManageSubjects->value => true );
			self::assertSame( array( 'learn' ), array_keys( $resolver->jsConfig( 21 )['zones'] ) );

			$GLOBALS['_test_user_can'][21][ Capability::ManageLmsPlatform->value ] = true;
			$config = $resolver->jsConfig( 21 );
			self::assertSame( array( 'learn', 'manage' ), array_keys( $config['zones'] ) );
			self::assertSame( 'Преподаватель', $config['zones']['learn']['label'] );
			self::assertSame( 'Администратор', $config['zones']['manage']['label'] );
			self::assertSame( $config['screens'][0], $config['zones']['learn']['start'] );
			self::assertCount( 5, $config['zones']['manage']['nav'] );
			self::assertSame( 'manage-home', $config['zones']['manage']['start'] );
			self::assertSame( 'Консоль', $config['zones']['manage']['nav'][0]['label'] );
			self::assertFalse( $config['zones']['manage']['nav'][0]['external'] );
			self::assertStringContainsString( 'zone=manage&screen=manage-home', $config['zones']['manage']['nav'][0]['href'] );
			self::assertSame( 'get_manage_modules', $config['zones']['manage']['settings']['actions']['getModules'] );
			self::assertArrayNotHasKey( 'theme', $config['zones']['manage']['settings'] );
			self::assertStringContainsString( 'zone=manage&screen=manage-settings', $config['zones']['manage']['nav'][1]['href'] );
			self::assertSame( 'get_manage_settings_navigation', $config['zones']['manage']['settings']['actions']['getNavigation'] );
			self::assertNotContains( 'manage-groups', array_column( $config['zones']['manage']['nav'], 'key' ) );
			self::assertNotContains( 'manage-groups', $config['zones']['manage']['screens'] );
			self::assertSame( 'get_manage_groups', $config['zones']['manage']['groups']['actions']['getPanel'] );
			self::assertSame( 'get_manage_print', $config['zones']['manage']['print']['actions']['getPanel'] );
			foreach ( $config['zones']['manage']['nav'] as $item ) {
				if ( in_array( $item['label'], array( 'Группы', 'Центр печати' ), true ) ) {
					self::assertFalse( $item['external'] );
				}
			}
		} finally {
			unset( $GLOBALS['_test_user_can'][21], $GLOBALS['_fs_test_userdata'] );
		}
	}

	public function test_office_has_one_workplace_and_teacher_scope_uses_assigned_groups(): void {
		$groups = $this->createStub( GroupsRepository::class );
		$own = (object) array( 'id' => 1, 'name' => 'Own', 'subject_key' => 'inf' );
		$other = (object) array( 'id' => 2, 'name' => 'Other', 'subject_key' => 'math' );
		$groups->method( 'findAll' )->willReturn( array( $own, $other ) );
		$groups->method( 'findByTeacherId' )->willReturn( array( $own ) );
		$resolver = $this->resolverFor( UserRole::FSOffice, builderGroups: $groups );
		try {
			$GLOBALS['_test_user_can'][21] = array( Capability::ManageLmsPlatform->value => true, Capability::ManageLmsTeaching->value => true );
			$config = $resolver->jsConfig( 21 );
			self::assertSame( array( 'manage' ), array_keys( $config['zones'] ) );
			self::assertContains( 'substitutions', $config['zones']['manage']['screens'] );
			self::assertContains( 'journal', $config['zones']['manage']['screens'] );
			self::assertSame( array( 1, 2 ), array_column( $config['groups'], 'id' ) );
			$GLOBALS['_fs_test_userdata'][21]->roles[] = UserRole::FSTeacher->value;
			$config = $resolver->jsConfig( 21 );
			self::assertSame( array( 'learn', 'manage' ), array_keys( $config['zones'] ) );
			self::assertNotContains( 'substitutions', $config['zones']['learn']['screens'] );
			self::assertSame( array( 1 ), array_column( $config['zones']['learn']['teaching']['groups'], 'id' ) );
			self::assertSame( array( 1, 2 ), array_column( $config['groups'], 'id' ) );
		} finally {
			unset( $GLOBALS['_test_user_can'][21], $GLOBALS['_fs_test_userdata'] );
		}
	}

	public function test_methodist_zone_requires_role_and_authoring_capability(): void {
		$resolver = $this->resolverFor( UserRole::FSTeacher );
		try {
			$GLOBALS['_test_user_can'][21] = array( Capability::AuthorLmsCourses->value => true, Capability::ManageLmsPlatform->value => true );
			self::assertSame( array( 'learn', 'manage' ), array_keys( $resolver->jsConfig( 21 )['zones'] ) );
			$GLOBALS['_fs_test_userdata'][21]->roles[] = UserRole::FSMethodist->value;
			$config = $resolver->jsConfig( 21 );
			self::assertSame( array( 'learn', 'methodist', 'manage' ), array_keys( $config['zones'] ) );
			self::assertSame( 'Преподаватель', $config['zones']['learn']['label'] );
			self::assertSame( 'Методист', $config['zones']['methodist']['label'] );
			$GLOBALS['_test_user_can'][21][ Capability::AuthorLmsCourses->value ] = false;
			self::assertArrayNotHasKey( 'methodist', $resolver->jsConfig( 21 )['zones'] );
		} finally {
			unset( $GLOBALS['_test_user_can'][21], $GLOBALS['_fs_test_userdata'] );
		}
	}

	public function test_wordpress_administrator_has_methodist_zone_without_separate_lms_role(): void {
		$resolver = $this->resolverFor( UserRole::FSOffice );
		try {
			$GLOBALS['_fs_test_userdata'][21]->roles = array( 'administrator' );
			$GLOBALS['_test_user_can'][21] = array( Capability::AuthorLmsCourses->value => true, Capability::ManageLmsPlatform->value => true );
			$config = $resolver->jsConfig( 21 );
			self::assertSame( array( 'learn', 'methodist', 'manage' ), array_keys( $config['zones'] ) );
			self::assertSame( 'Методист', $config['zones']['methodist']['label'] );
			self::assertSame( 'course-builder', $config['zones']['methodist']['start'] );
			self::assertSame( 'Преподаватель', $config['zones']['learn']['label'] );
			self::assertSame( 'get_builder_courses', $config['zones']['methodist']['course']['actions']['getList'] );
			$GLOBALS['_fs_test_userdata'][21]->roles = array( UserRole::FSOffice->value );
			self::assertArrayNotHasKey( 'methodist', $resolver->jsConfig( 21 )['zones'] );
			$GLOBALS['_fs_test_userdata'][21]->roles = array( 'administrator' );
			$GLOBALS['_test_user_can'][21][ Capability::AuthorLmsCourses->value ] = false;
			self::assertArrayNotHasKey( 'methodist', $resolver->jsConfig( 21 )['zones'] );
		} finally {
			unset( $GLOBALS['_test_user_can'][21], $GLOBALS['_fs_test_userdata'] );
		}
	}

	public function test_builder_settings_serialize_keyed_subjects_as_a_list_including_archived(): void {
		$subjects = $this->createStub( SubjectRepository::class );
		$subjects->method( 'readAll' )->willReturn( array(
			'inf' => new \Inc\DTO\Subject\SubjectDTO( 'inf', 'Информатика' ),
			'old' => new \Inc\DTO\Subject\SubjectDTO( 'old', 'Архив', archived: true ),
		) );
		$resolver = $this->resolverFor( UserRole::FSMethodist, subjects: $subjects );
		try {
			$GLOBALS['_test_user_can'][21] = array( Capability::AuthorLmsCourses->value => true );
			$list = $resolver->jsConfig( 21 )['zones']['methodist']['audienceSubjects'];
			self::assertTrue( array_is_list( $list ) );
			self::assertSame( array( 'inf', 'old' ), array_column( $list, 'key' ) );
			self::assertTrue( $list[1]['archived'] );
		} finally {
			unset( $GLOBALS['_test_user_can'][21], $GLOBALS['_fs_test_userdata'] );
		}
	}

	public function test_methodist_assignment_groups_follow_ktp_scope_and_exclude_service_groups(): void {
		$groups = $this->createMock( GroupsRepository::class );
		$own = (object) array( 'id' => 1, 'name' => 'Own', 'subject_key' => 'inf', 'course_id' => 0 );
		$other = (object) array( 'id' => 2, 'name' => 'Other', 'subject_key' => 'math', 'course_id' => 0 );
		$service = (object) array( 'id' => 3, 'name' => 'Service', 'subject_key' => 'inf', 'self_paced_course_id' => 4 );
		$groups->method( 'findByTeacherId' )->willReturn( array( $own, $service ) );
		$groups->method( 'findAll' )->willReturn( array( $own, $other, $service ) );
		$resolver = $this->resolverFor( UserRole::FSMethodist, builderGroups: $groups );
		try {
			$GLOBALS['_test_user_can'][21] = array( Capability::AuthorLmsCourses->value => true, Capability::AssignGroupCourses->value => true );
			$config = $resolver->jsConfig( 21 );
			self::assertSame( array( 'methodist' ), array_keys( $config['zones'] ) );
			self::assertSame( 'course-builder', $config['zones']['methodist']['start'] );
			self::assertSame( array( 'course-builder', 'exam-variants', 'ktp' ), $config['zones']['methodist']['screens'] );
			self::assertSame( array( 1 ), array_column( $config['zones']['methodist']['assignmentGroups'], 'id' ) );
			self::assertSame( array( 1 ), array_column( $config['zones']['methodist']['planning']['groups'], 'id' ) );
			self::assertFalse( $config['zones']['methodist']['planning']['schedule']['canTeach'] );
			$GLOBALS['_fs_test_userdata'][21]->roles[] = 'administrator';
			self::assertSame( array( 1, 2 ), array_column( $resolver->jsConfig( 21 )['zones']['methodist']['assignmentGroups'], 'id' ) );
		} finally {
			unset( $GLOBALS['_test_user_can'][21], $GLOBALS['_fs_test_userdata'] );
		}
	}

	/** Резолвер с заранее известным контекстом пользователя (роль и «только чтение»). */
	private function resolverFor( UserRole $role, ?PersonDTO $person = null, ?SubjectRepository $subjects = null, ?GroupsRepository $builderGroups = null ): ProfileViewResolver {
		$user             = new \WP_User();
		$user->ID         = 21;
		$user->roles      = array( $role->value );
		$user->user_login = 'u21';
		$GLOBALS['_fs_test_userdata'] = array( 21 => $user );

		$people = $this->createMock( PersonRepository::class );
		$people->method( 'findByWpUserId' )->willReturn( $person );

		return new ProfileViewResolver(
			$people,
			$this->createMock( StudentRecordRepository::class ),
			$this->createMock( GroupsRepository::class ),
			new TeacherProfileView(
				$builderGroups ?? $this->createMock( GroupsRepository::class ),
				$this->createMock( CourseManager::class ),
				$subjects ?? $this->createMock( SubjectRepository::class ),
				$this->createMock( ExamAccessGuard::class ),
				$this->createStub( \Inc\Services\Profile\RankingAccessService::class ),
				$this->createStub( \Inc\Services\Profile\Learner\LearnerRankingSection::class ),
				$this->createStub( \Inc\Services\Course\TeacherGroupResolver::class ),
			),
			new LearnerProfileView(),
			$subjects ?? $this->createMock( SubjectRepository::class ),
			$this->createMock( \Inc\Services\Course\LiveLessonService::class ),
			$this->createMock( AvatarService::class ),
			$this->createStub( \Inc\Services\Profile\HomeLayoutService::class ),
			$this->createStub( \Inc\Services\Profile\RankingAccessService::class ),
			$this->createStub( \Inc\Services\Profile\Learner\LearnerRankingSection::class ),
			new ProfileNavigation(),
		);
	}

	public function test_subject_colors_from_settings_are_exposed_to_every_cabinet_role(): void {
		$subjects = $this->createStub( SubjectRepository::class );
		$subjects->method( 'readAll' )->willReturn( array(
			new \Inc\DTO\Subject\SubjectDTO( 'python', 'Python', color: 'grape-7' ),
			new \Inc\DTO\Subject\SubjectDTO( 'inf_oge', 'ОГЭ', color: 'green-7' ),
			new \Inc\DTO\Subject\SubjectDTO( 'other', 'Другой' ),
		) );
		foreach ( array( UserRole::FSStudent, UserRole::FSParent, UserRole::FSTeacher ) as $role ) {
			$config = $this->resolverFor( $role, subjects: $subjects )->jsConfig( 21 );
			self::assertSame( array( 'python' => 'grape-7', 'inf_oge' => 'green-7' ), $config['subjectColors'] );
		}
		unset( $GLOBALS['_fs_test_userdata'] );
	}

	public function test_parent_config_has_no_mutating_exam_actions(): void {
		$config = $this->resolverFor( UserRole::FSParent )->jsConfig( 21 );
		unset( $GLOBALS['_fs_test_userdata'] );

		self::assertArrayHasKey( 'getExams', $config['exams']['actions'] );
		self::assertArrayHasKey( 'getReview', $config['exams']['actions'] );
		foreach ( array( 'register', 'change', 'cancel' ) as $action ) {
			self::assertArrayNotHasKey( $action, $config['exams']['actions'], "У родителя нет действия {$action}." );
		}
		self::assertNotSame( '', $config['exams']['nonce'] );
	}

	public function test_student_config_has_register_change_cancel(): void {
		$config = $this->resolverFor( UserRole::FSStudent )->jsConfig( 21 );
		unset( $GLOBALS['_fs_test_userdata'] );

		foreach ( array( 'getExams', 'getReview', 'register', 'change', 'cancel' ) as $action ) {
			self::assertArrayHasKey( $action, $config['exams']['actions'], "У ученика есть действие {$action}." );
		}
		self::assertSame( 'register_for_exam', $config['exams']['actions']['register'] );
	}

	public function test_teacher_config_has_no_learner_exam_block(): void {
		$config = $this->resolverFor( UserRole::FSTeacher )->jsConfig( 21 );
		unset( $GLOBALS['_fs_test_userdata'] );

		self::assertArrayNotHasKey( 'learner', $config );
		self::assertArrayNotHasKey( 'exams', $config, 'Блок «exams» ученика преподавателю не выдаётся (у него свой — в витрине).' );
	}

	public function test_student_config_has_ranking_block_but_parent_does_not(): void {
		$person = new PersonDTO( 15, 21, 'Иванов', 'Иван', null, null, true, null, null, null, '2026-01-01 00:00:00', '2026-01-01 00:00:00' );

		$student = $this->resolverFor( UserRole::FSStudent, $person )->jsConfig( 21 );
		$parent  = $this->resolverFor( UserRole::FSParent, $person )->jsConfig( 21 );
		unset( $GLOBALS['_fs_test_userdata'] );

		self::assertSame( 'get_subject_ranking', $student['ranking']['actions']['getRanking'] ?? null );
		self::assertArrayHasKey( 'subjects', $student['ranking'] );
		self::assertArrayHasKey( 'periods', $student['ranking'] );
		self::assertArrayNotHasKey( 'ranking', $parent, 'Родителю блок рейтинга не выдаётся.' );
	}

	public function test_methodist_front_cabinet_contains_only_ktp(): void {
		$config = $this->resolverFor( UserRole::FSMethodist )->jsConfig( 21 );
		unset( $GLOBALS['_fs_test_userdata'] );
		self::assertSame( array( 'ktp' ), $config['screens'] );
		self::assertArrayNotHasKey( 'homeLayout', $config );
	}

	// Флаг дня рождения сравнивается с current_time() — в WP-окружении он настоящий, даты считаем от «сегодня».

	public function test_user_block_carries_greeting_name_and_birthday_flag(): void {
		$today  = current_time( 'Y-m-d' );
		$person = new PersonDTO( 15, 21, 'Иванов', 'Иван', null, $today, true, null, null, null, '2026-01-01 00:00:00', '2026-01-01 00:00:00' );

		$config = $this->resolverFor( UserRole::FSStudent, $person )->jsConfig( 21 );
		unset( $GLOBALS['_fs_test_userdata'] );

		self::assertSame( 'Иван', $config['user']['firstName'] );
		self::assertSame( '', $config['user']['middleName'] );
		self::assertTrue( $config['user']['birthdayToday'], 'у ученика с днём рождения сегодня — поздравление' );
	}

	public function test_user_block_birthday_flag_false_on_other_day_and_parent_gets_middle_name(): void {
		$today = current_time( 'Y-m-d' );
		$other = '06-15' === substr( $today, 5 ) ? '1985-06-16' : '1985-06-15';
		$person = new PersonDTO( 16, 21, 'Петрова', 'Мария', 'Сергеевна', $other, false, null, null, null, '2026-01-01 00:00:00', '2026-01-01 00:00:00' );

		$config = $this->resolverFor( UserRole::FSParent, $person )->jsConfig( 21 );
		unset( $GLOBALS['_fs_test_userdata'] );

		self::assertSame( 'Мария', $config['user']['firstName'] );
		self::assertSame( 'Сергеевна', $config['user']['middleName'] );
		self::assertFalse( $config['user']['birthdayToday'], "{$other} — не сегодня" );
	}

	public function test_user_block_without_person_has_empty_greeting_fields(): void {
		$config = $this->resolverFor( UserRole::FSStudent )->jsConfig( 21 );
		unset( $GLOBALS['_fs_test_userdata'] );

		self::assertSame( '', $config['user']['firstName'] );
		self::assertSame( '', $config['user']['middleName'] );
		self::assertFalse( $config['user']['birthdayToday'], 'без привязанного Person поздравления нет' );
	}

	/**
	 * Витрина отдаёт не только nav/screens, но и блоки конфига своих экранов
	 * (`groups`, `dashboard`, `journal`, …). Резолвер обязан перенести их в
	 * `window.fsProfile` целиком: без них SPA рисует «Главная недоступна» и
	 * «Нет групп» — экраны остаются без nonce и адресов AJAX.
	 */
	public function test_js_config_keeps_view_screen_blocks(): void {
		$user             = new \WP_User();
		$user->ID         = 5;
		$user->roles      = array( UserRole::FSTeacher->value );
		$user->user_login = 'teacher';

		$GLOBALS['_fs_test_userdata'] = array( 5 => $user );

		$groups = $this->createMock( GroupsRepository::class );
		$groups->method( 'findByTeacherId' )->willReturn(
			array( (object) array( 'id' => 7, 'name' => 'МЕГЕ-1', 'subject_key' => 'inf', 'access_mode' => '' ) )
		);

		$resolver = new ProfileViewResolver(
			$this->createMock( PersonRepository::class ),
			$this->createMock( StudentRecordRepository::class ),
			$this->createMock( GroupsRepository::class ),
			new TeacherProfileView(
				$groups,
				$this->createMock( CourseManager::class ),
				$this->createMock( SubjectRepository::class ),
				$this->createMock( ExamAccessGuard::class ),
				$this->createStub( \Inc\Services\Profile\RankingAccessService::class ),
				$this->createStub( \Inc\Services\Profile\Learner\LearnerRankingSection::class ),
				$this->createStub( \Inc\Services\Course\TeacherGroupResolver::class ),
			),
			new LearnerProfileView(),
			$this->createMock( SubjectRepository::class ),
			$this->createMock( \Inc\Services\Course\LiveLessonService::class ),
			$this->createMock( AvatarService::class ),
			$this->createStub( \Inc\Services\Profile\HomeLayoutService::class ),
			$this->createStub( \Inc\Services\Profile\RankingAccessService::class ),
			$this->createStub( \Inc\Services\Profile\Learner\LearnerRankingSection::class ),
			new ProfileNavigation(),
		);

		$config = $resolver->jsConfig( 5 );

		unset( $GLOBALS['_fs_test_userdata'] );

		self::assertSame( 'МЕГЕ-1', $config['groups'][0]['name'] ?? null );
		self::assertArrayHasKey( 'dashboard', $config );
		self::assertArrayHasKey( 'journal', $config );
		self::assertContains( 'dashboard', $config['screens'] );
		self::assertArrayHasKey( 'notifications', $config );
	}
}
