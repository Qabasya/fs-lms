<?php

declare( strict_types=1 );

namespace Unit\Services\Course;

use Inc\DTO\Course\CourseDTO;
use Inc\DTO\Course\GroupLessonDTO;
use Inc\DTO\Course\ModuleDTO;
use Inc\Managers\Course\CourseManager;
use Inc\Managers\Wp\PostManager;
use Inc\Repositories\OptionsRepositories\SubjectRepository;
use Inc\Repositories\WPDBRepositories\GroupLessonRepository;
use Inc\Repositories\WPDBRepositories\GroupsRepository;
use Inc\Services\Course\ContentUsageService;
use Inc\Services\Course\GroupLessonUsageGuard;
use PHPUnit\Framework\TestCase;

class ContentUsageServiceTest extends TestCase {

	private ContentUsageService $usage;

	protected function setUp(): void {
		parent::setUp();
		fs_test_reset_posts();
		$this->usage = new ContentUsageService( new PostManager(), new SubjectRepository() );
	}

	public function test_kind_of_detects_bank_types(): void {
		self::assertSame( 'work', ContentUsageService::kindOf( 'inf_works' ) );
		self::assertSame( 'lesson', ContentUsageService::kindOf( 'inf_lessons' ) );
		self::assertSame( 'course', ContentUsageService::kindOf( 'inf_courses' ) );
		self::assertSame( 'article', ContentUsageService::kindOf( 'inf_articles' ) );
		self::assertSame( 'task', ContentUsageService::kindOf( 'inf_tasks' ) );
		self::assertSame( 'problem', ContentUsageService::kindOf( 'fs_lms_problems' ) );
		self::assertSame( '', ContentUsageService::kindOf( 'page' ) );
	}

	public function test_task_used_in_work_counts(): void {
		fs_test_seed_post( array( 'ID' => 1, 'post_type' => 'inf_tasks' ) );
		fs_test_seed_post( array( 'ID' => 2, 'post_type' => 'inf_works' ), array( 'fs_lms_meta' => array( 'item_ids' => array( 1 ) ) ) );
		fs_test_seed_post( array( 'ID' => 3, 'post_type' => 'inf_works' ), array( 'fs_lms_meta' => array( 'item_ids' => array() ) ) );

		self::assertSame( 1, $this->usage->usageCount( 'task', 1 ) );
		self::assertSame( 2, $this->usage->usageList( 'task', 1 )[0]['id'] );
	}

	public function test_work_used_in_lesson_and_lesson_in_course(): void {
		fs_test_seed_post( array( 'ID' => 10, 'post_type' => 'inf_works' ) );
		fs_test_seed_post( array( 'ID' => 11, 'post_type' => 'inf_lessons' ), array( 'fs_lms_meta' => array( 'steps' => array( array( 'key' => 's1', 'type' => 'work', 'payload' => array( 'ref' => 10 ) ) ) ) ) );
		fs_test_seed_post( array( 'ID' => 12, 'post_type' => 'inf_courses' ), array( 'fs_lms_meta' => array( 'modules' => array( array( 'id' => 'm1', 'title' => 'M', 'lesson_ids' => array( 11 ) ) ) ) ) );

		self::assertSame( 1, $this->usage->usageCount( 'work', 10 ) );
		self::assertSame( 1, $this->usage->usageCount( 'lesson', 11 ) );
	}

	public function test_assessment_used_in_lesson_and_lesson_in_course(): void {
		// Регрессия: контрольная (шаг StepType::Assessment урока) не подтягивала
		// использование в курсе — relationFor() не имел ветки 'assessment'.
		fs_test_seed_post( array( 'ID' => 20, 'post_type' => 'inf_assessments' ) );
		fs_test_seed_post( array( 'ID' => 21, 'post_type' => 'inf_lessons' ), array( 'fs_lms_meta' => array( 'steps' => array( array( 'key' => 's1', 'type' => 'assessment', 'payload' => array( 'ref' => 20 ) ) ) ) ) );
		fs_test_seed_post( array( 'ID' => 22, 'post_type' => 'inf_courses' ), array( 'fs_lms_meta' => array( 'modules' => array( array( 'id' => 'm1', 'title' => 'M', 'lesson_ids' => array( 21 ) ) ) ) ) );

		self::assertSame( 1, $this->usage->usageCount( 'assessment', 20 ) );
		self::assertSame( 21, $this->usage->usageList( 'assessment', 20 )[0]['id'] );

		$links = $this->usage->courseLinksFor( 'assessment', 20 );
		self::assertCount( 1, $links );
		self::assertStringContainsString( 'course=22', $links[0]['url'] );
		self::assertStringContainsString( 'step_ref=20', $links[0]['url'] );
	}

	public function test_task_used_as_assessment_question_traces_to_course(): void {
		// Регрессия: задача — вопрос контрольной (task_ids). Цепочка
		// задача → контрольная → урок → курс не подтягивалась (usagePathList не
		// проходил через контрольные), и задача считалась неиспользуемой.
		// Поиск контрольных идёт по всем предметам (assessmentsUsingTask → readAll).
		$GLOBALS['_test_options']['fs_lms_subjects_list'] = array(
			'inf' => array( 'key' => 'inf', 'name' => 'Информатика' ),
		);
		fs_test_seed_post( array( 'ID' => 40, 'post_type' => 'inf_tasks' ) );
		fs_test_seed_post( array( 'ID' => 41, 'post_type' => 'inf_assessments' ), array( 'fs_lms_meta' => array( 'task_ids' => array( 40 ) ) ) );
		fs_test_seed_post( array( 'ID' => 42, 'post_type' => 'inf_lessons' ), array( 'fs_lms_meta' => array( 'steps' => array( array( 'key' => 's1', 'type' => 'assessment', 'payload' => array( 'ref' => 41 ) ) ) ) ) );
		fs_test_seed_post( array( 'ID' => 43, 'post_type' => 'inf_courses' ), array( 'fs_lms_meta' => array( 'modules' => array( array( 'id' => 'm1', 'title' => 'M', 'lesson_ids' => array( 42 ) ) ) ) ) );

		self::assertSame( 1, $this->usage->usageCount( 'task', 40 ) );

		$paths = $this->usage->usagePathList( 'task', 40 );
		self::assertCount( 1, $paths );
		self::assertStringContainsString( 'course=43', $paths[0]['url'] );
		self::assertStringContainsString( 'step_ref=41', $paths[0]['url'] ); // ссылка на шаг контрольной
	}

	/** Задание одного предмета может стоять в работе другого (кросс-предметный импорт заданий). */
	public function test_task_used_in_work_of_another_subject_counts(): void {
		$GLOBALS['_test_options']['fs_lms_subjects_list'] = array(
			'inf' => array( 'key' => 'inf', 'name' => 'Информатика' ),
			'py'  => array( 'key' => 'py', 'name' => 'Python' ),
		);
		fs_test_seed_post( array( 'ID' => 50, 'post_type' => 'inf_tasks' ) );
		fs_test_seed_post( array( 'ID' => 51, 'post_type' => 'py_works' ), array( 'fs_lms_meta' => array( 'item_ids' => array( 50 ) ) ) );
		fs_test_seed_post( array( 'ID' => 52, 'post_type' => 'py_lessons' ), array( 'fs_lms_meta' => array( 'steps' => array( array( 'key' => 's1', 'type' => 'work', 'payload' => array( 'ref' => 51 ) ) ) ) ) );
		fs_test_seed_post( array( 'ID' => 53, 'post_type' => 'py_courses' ), array( 'fs_lms_meta' => array( 'modules' => array( array( 'id' => 'm1', 'title' => 'M', 'lesson_ids' => array( 52 ) ) ) ) ) );

		self::assertSame( 1, $this->usage->usageCount( 'task', 50 ) );
		self::assertSame( 51, $this->usage->usageList( 'task', 50 )[0]['id'] );

		$paths = $this->usage->usagePathList( 'task', 50 );
		self::assertCount( 1, $paths );
		self::assertStringContainsString( 'course=53', $paths[0]['url'] );
	}


	public function test_bank_paths_preserve_modules_and_hide_unreadable_course_and_work(): void {
		$GLOBALS['_test_options']['fs_lms_subjects_list'] = array( 'inf' => array( 'key' => 'inf', 'name' => 'Информатика' ) );
		fs_test_seed_post( array( 'ID' => 80, 'post_type' => 'inf_tasks' ) );
		fs_test_seed_post( array( 'ID' => 81, 'post_type' => 'inf_works', 'post_title' => 'Работа' ), array( 'fs_lms_meta' => array( 'item_ids' => array( 80 ) ) ) );
		fs_test_seed_post( array( 'ID' => 82, 'post_type' => 'inf_lessons', 'post_title' => 'Урок' ), array( 'fs_lms_meta' => array( 'steps' => array( array( 'key' => 's1', 'type' => 'work', 'payload' => array( 'ref' => 81 ) ) ) ) ) );
		$modules = array( array( 'id' => 'm1', 'title' => 'Первый', 'lesson_ids' => array( 82 ) ), array( 'id' => 'm2', 'title' => 'Второй', 'lesson_ids' => array( 82 ) ) );
		fs_test_seed_post( array( 'ID' => 83, 'post_type' => 'inf_courses', 'post_title' => 'Доступный курс' ), array( 'fs_lms_meta' => array( 'modules' => $modules ) ) );
		fs_test_seed_post( array( 'ID' => 84, 'post_type' => 'inf_courses', 'post_title' => 'Чужой курс' ), array( 'fs_lms_meta' => array( 'modules' => $modules ) ) );
		$paths = $this->usage->withBankConsumerSnapshot( fn(): array => $this->usage->bankPaths( static fn( int $id ): bool => true, static fn( int $id ): bool => 83 === $id ) );
		self::assertSame( array( 'Первый', 'Второй' ), array_column( $paths['task'][80], 'module_title' ) );
		self::assertSame( array( 83, 83 ), array_column( $paths['task'][80], 'course_id' ) );
		self::assertSame( array( 81, 81 ), array_column( $paths['task'][80], 'work_id' ) );
		$restricted = $this->usage->bankPaths( static fn( int $id ): bool => 81 !== $id, static fn( int $id ): bool => 83 === $id );
		self::assertArrayNotHasKey( 80, $restricted['task'] );
		self::assertArrayNotHasKey( 81, $restricted['work'] );
		fs_test_seed_post( array( 'ID' => 85, 'post_type' => 'inf_courses' ), array( 'fs_lms_meta' => array( 'modules' => $modules ) ) );
		$fresh = $this->usage->bankPaths( static fn( int $id ): bool => true, static fn( int $id ): bool => 85 === $id );
		self::assertSame( array( 85, 85 ), array_column( $fresh['task'][80], 'course_id' ) );
	}

	public function test_orphan_has_zero_usage(): void {
		fs_test_seed_post( array( 'ID' => 30, 'post_type' => 'inf_tasks' ) );
		fs_test_seed_post( array( 'ID' => 31, 'post_type' => 'inf_works' ), array( 'fs_lms_meta' => array( 'item_ids' => array( 999 ) ) ) );

		self::assertSame( 0, $this->usage->usageCount( 'task', 30 ) );
	}

	public function test_bank_snapshot_indexes_reference_lists_once_and_discards_index_afterwards(): void {
		$GLOBALS['_test_options']['fs_lms_subjects_list'] = array( 'inf' => array( 'key' => 'inf', 'name' => 'Информатика' ) );
		foreach ( array( 101, 102, 103 ) as $id ) {
			fs_test_seed_post( array( 'ID' => $id, 'post_type' => 'inf_tasks' ) );
		}
		fs_test_seed_post( array( 'ID' => 110, 'post_type' => 'inf_works' ), array( 'fs_lms_meta' => array( 'item_ids' => array( '101', 102, 102 ) ) ) );
		fs_test_seed_post( array( 'ID' => 111, 'post_type' => 'inf_works' ), array( 'fs_lms_meta' => array( 'item_ids' => array( 102 ) ) ) );
		$posts = new class extends PostManager {
			public int $reads = 0;
			public function getMeta( int $post_id, string $key, bool $single = true ): mixed {
				$this->reads++;
				return parent::getMeta( $post_id, $key, $single );
			}
		};
		$usage = new ContentUsageService( $posts, new SubjectRepository() );
		$ids = static fn( int $id ): array => array_column( $usage->usageList( 'task', $id ), 'id' );
		self::assertSame( array( array( 110 ), array( 110, 111 ), array() ), $usage->withBankConsumerSnapshot( static fn(): array => array( $ids( 101 ), $ids( 102 ), $ids( 103 ) ) ) );
		self::assertSame( 2, $posts->reads );
		update_post_meta( 110, 'fs_lms_meta', array( 'item_ids' => array( 103 ) ) );
		self::assertSame( array( 110 ), $ids( 103 ) );
		self::assertSame( 4, $posts->reads );
	}

	public function test_legacy_direct_task_reference_is_a_parent_even_without_authorable_task_step(): void {
		$GLOBALS['_test_options']['fs_lms_subjects_list'] = array( 'inf' => array( 'key' => 'inf', 'name' => 'Информатика' ) );
		fs_test_seed_post( array( 'ID' => 120, 'post_type' => 'fs_lms_problems' ) );
		fs_test_seed_post( array( 'ID' => 121, 'post_type' => 'inf_lessons' ), array( 'fs_lms_meta' => array( 'steps' => array( array( 'key' => 'old', 'type' => 'task', 'payload' => array( 'ref' => 120 ) ) ) ) ) );
		self::assertSame( array( 121 ), array_column( $this->usage->directMaterialParents( 'problem', 120 ), 'id' ) );
		self::assertSame( array( 121 ), array_column( $this->usage->withBankConsumerSnapshot( fn(): array => $this->usage->directMaterialParents( 'problem', 120 ) ), 'id' ) );
	}

	/* ── D17.3: orphan-aware учёт доставки урока ──────────────────────────── */

	private function glRow( int $id, int $lessonId ): GroupLessonDTO {
		return new GroupLessonDTO(
			id: $id, groupId: 1, lessonId: $lessonId, position: 0, workIdsSnapshot: null, extraWorkIds: array(),
			scheduledAt: null, endsAt: null, isPinned: false, teacherUserId: null, visibility: 'hidden',
			openedAt: null, homeworkDueAt: null, allowLate: true, recordingUrl: null,
			createdByUserId: null, updatedByUserId: null, label: null,
		);
	}

	/** ContentUsageService со стаб-зависимостями доставки (одна строка урока 500 в группе 1). */
	private function usageWithDelivery( int $courseLessonId, bool $engagement, ?string $lockedAt = null ): ContentUsageService {
		fs_test_seed_post( array( 'ID' => 500, 'post_type' => 'inf_lessons' ) );

		$groupLessons = $this->createMock( GroupLessonRepository::class );
		$groups       = $this->createMock( GroupsRepository::class );
		$courses      = $this->createMock( CourseManager::class );
		$guard        = $this->createMock( GroupLessonUsageGuard::class );

		$groupLessons->method( 'listByLesson' )->with( 500 )->willReturn( array( $this->glRow( 200, 500 ) ) );
		$groups->method( 'findById' )->with( 1 )->willReturn(
			(object) array( 'id' => 1, 'course_id' => 5, 'program_locked_at' => $lockedAt )
		);
		$courses->method( 'get' )->with( 5 )->willReturn( new CourseDTO(
			id: 5, subjectKey: 'inf', title: 'C', descriptionHtml: '',
			modules: array( new ModuleDTO( 'm', 'M', array( $courseLessonId ) ) ), authorId: 1, status: 'publish',
		) );
		$guard->method( 'hasEngagement' )->with( 200 )->willReturn( $engagement );

		return new ContentUsageService( new PostManager(), new SubjectRepository(), $groupLessons, $groups, $courses, $guard );
	}

	public function test_lesson_orphan_delivery_not_counted(): void {
		// Курс группы содержит урок 10, а не 500 → строка 500 осиротела, нет вовлечённости.
		$usage = $this->usageWithDelivery( courseLessonId: 10, engagement: false );

		self::assertSame( 0, $usage->usageCount( 'lesson', 500 ) );
	}

	public function test_lesson_delivery_counts_when_course_contains_it(): void {
		// Курс группы всё ещё содержит урок 500 → реальная доставка.
		$usage = $this->usageWithDelivery( courseLessonId: 500, engagement: false );

		self::assertSame( 1, $usage->usageCount( 'lesson', 500 ) );
	}

	public function test_lesson_orphan_with_engagement_counts(): void {
		// Урок вышел из курса, но за строкой есть данные журнала → считаем использованием.
		$usage = $this->usageWithDelivery( courseLessonId: 10, engagement: true );

		self::assertSame( 1, $usage->usageCount( 'lesson', 500 ) );
	}
	public function test_hidden_service_group_still_blocks_course_deletion(): void {
		fs_test_seed_post( array( 'ID' => 15, 'post_type' => 'inf_courses', 'post_title' => 'Independent', 'post_status' => 'publish' ) );
		$groups = $this->createMock( GroupsRepository::class );
		$groups->expects( self::once() )->method( 'findByFilters' )->with( '' )->willReturn( array( (object) array( 'id' => 27, 'course_id' => 15, 'self_paced_course_id' => 15 ) ) );
		$usage = new ContentUsageService( new PostManager(), new SubjectRepository(), null, $groups );
		self::assertSame( 1, $usage->usageCount( 'course', 15 ) );
	}

}
