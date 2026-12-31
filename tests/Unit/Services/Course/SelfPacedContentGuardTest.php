<?php

declare( strict_types=1 );

namespace Unit\Services\Course;

use Inc\DTO\Course\CourseDTO;
use Inc\DTO\Course\ModuleDTO;
use Inc\Enums\Subject\TaskTemplate;
use Inc\Enums\Wp\PostMetaName;
use Inc\Managers\Wp\PostManager;
use Inc\Repositories\OptionsRepositories\SubjectRepository;
use Inc\Services\Course\SelfPacedContentGuard;
use Inc\Services\Task\TaskCheckerRegistry;
use Inc\Services\Task\TaskPublishValidator;
use Inc\Services\Template\TemplateResolver;
use PHPUnit\Framework\TestCase;

class SelfPacedContentGuardTest extends TestCase {
	private function guard( array $posts, array $meta, bool $automatic = true, bool $catalog = false, ?string $taskError = null ): SelfPacedContentGuard {
		$manager = $this->createMock( PostManager::class );
		$manager->method( 'get' )->willReturnCallback( static fn( int $id ) => $posts[ $id ] ?? null );
		$manager->method( 'getMeta' )->willReturnCallback( static fn( int $id, string $key ) => $meta[ $id ][ $key ] ?? array() );
		$manager->method( 'search' )->willReturn( $catalog ? array( $posts[1] ) : array() );
		$resolver = $this->createMock( TemplateResolver::class );
		$resolver->method( 'resolveId' )->willReturn( TaskTemplate::Standard->value );
		$registry = $this->createMock( TaskCheckerRegistry::class );
		$registry->method( 'has' )->willReturn( $automatic );
		$subjects = $this->createMock( SubjectRepository::class );
		$subjects->method( 'readAll' )->willReturn( array( new \Inc\DTO\Subject\SubjectDTO( 'inf', 'Информатика' ) ) );
		$taskValidator = $this->createStub( TaskPublishValidator::class );
		$taskValidator->method( 'getSoftError' )->willReturn( $taskError );
		return new SelfPacedContentGuard( $manager, $subjects, $resolver, $registry, $taskValidator );
	}

	private function course( bool $enabled = true ): CourseDTO {
		return new CourseDTO( 1, 'inf', 'Курс', '', array( new ModuleDTO( 'm', 'Модуль', array( 10 ) ) ), 1, 'publish', selfPacedEnabled: $enabled );
	}

	private function post( int $id, string $type ): \WP_Post {
		return new \WP_Post( array( 'ID' => $id, 'post_type' => $type, 'post_title' => 'Контент', 'post_author' => 1, 'post_status' => 'publish' ) );
	}

	public function test_legacy_course_does_not_receive_new_restrictions(): void {
		$this->guard( array(), array() )->assertCourse( $this->course( false ) );
		$this->addToAssertionCount( 1 );
	}

	public function test_online_preflight_reports_exact_steps_without_enabling_school_enrollment(): void {
		$posts = array( 10 => $this->post( 10, 'inf_lessons' ), 20 => $this->post( 20, 'inf_works' ), 30 => $this->post( 30, 'fs_lms_problems' ) );
		$meta = array(
			10 => array( PostMetaName::Meta->value => array( 'steps' => array(
				array( 'key' => 'video', 'type' => 'video', 'payload' => array( 'url' => '', 'attachments' => array( 999999 ) ) ),
				array( 'key' => 'work', 'type' => 'work', 'payload' => array( 'ref' => 20 ) ),
				array( 'key' => 'exam', 'type' => 'assessment', 'payload' => array( 'ref' => 55 ) ),
			) ) ),
			20 => array( PostMetaName::Meta->value => array( 'item_ids' => array( 30, 31 ) ) ),
		);
		$course = $this->course( false );
		$guard = $this->guard( $posts, $meta, false );
		self::assertSame( array(
			'«Контент», шаг 1: Нет ссылки на видео',
			'«Контент», шаг 1: Вложение #999999 недоступно',
			'«Контент», шаг 2: Задание #30: Задача без автопроверки',
			'«Контент», шаг 2: Задание #31: Задача не найдена',
			'«Контент», шаг 3: Контрольные недоступны',
		), $guard->onlineProblems( $course ) );
		$guard->assertCourse( $course );
		self::assertFalse( $course->selfPacedEnabled );
	}

	public function test_online_preflight_accepts_complete_draft_and_rejects_empty_work(): void {
		$posts = array( 10 => $this->post( 10, 'inf_lessons' ), 20 => $this->post( 20, 'inf_works' ), 30 => $this->post( 30, 'fs_lms_problems' ) );
		foreach ( $posts as $post ) {
			$post->post_status = 'draft';
		}
		$meta = array(
			10 => array( PostMetaName::Meta->value => array( 'steps' => array(
				array( 'key' => 'text', 'type' => 'text', 'payload' => array( 'content' => 'Теория' ) ),
				array( 'key' => 'work', 'type' => 'work', 'payload' => array( 'ref' => 20 ) ),
			) ) ),
			20 => array( PostMetaName::Meta->value => array( 'item_ids' => array( 30 ) ) ),
		);
		self::assertSame( array(), $this->guard( $posts, $meta )->onlineProblems( $this->course( false ) ) );
		self::assertSame( array( '«Контент», шаг 2: Задание #30: Заполните ответ.' ), $this->guard( $posts, $meta, taskError: 'Заполните ответ.' )->onlineProblems( $this->course( false ) ) );
		$meta[20][PostMetaName::Meta->value]['item_ids'] = array();
		self::assertSame( array( '«Контент», шаг 2: В работе нет заданий' ), $this->guard( $posts, $meta )->onlineProblems( $this->course( false ) ) );
	}

	public function test_online_preflight_rejects_empty_program_and_unavailable_lesson(): void {
		$empty = new CourseDTO( 1, 'inf', 'Курс', '', array(), 1, 'draft' );
		$guard = $this->guard( array(), array() );
		self::assertSame( array( 'В онлайн-программе нет уроков.' ), $guard->onlineProblems( $empty ) );
		self::assertSame( array( 'Урок #10 недоступен' ), $guard->onlineProblems( $this->course( false ) ) );
	}

	public function test_online_preflight_rejects_a_repeated_lesson_instead_of_losing_it_in_delivery(): void {
		$course = new CourseDTO( 1, 'inf', 'Курс', '', array( new ModuleDTO( 'm', 'Модуль', array( 10, 10 ) ) ), 1, 'draft' );
		$meta = array( 10 => array( PostMetaName::Meta->value => array( 'steps' => array( array( 'key' => 'text', 'type' => 'text', 'payload' => array( 'content' => 'Теория' ) ) ) ) ) );
		self::assertSame( array( 'Урок #10 включён в онлайн-программу несколько раз.' ), $this->guard( array( 10 => $this->post( 10, 'inf_lessons' ) ), $meta )->onlineProblems( $course ) );
	}

	public function test_missing_lesson_fails_closed(): void {
		$this->expectException( \InvalidArgumentException::class );
		$this->guard( array(), array() )->assertCourse( $this->course() );
	}

	public function test_assessment_is_rejected_before_enable(): void {
		$this->expectException( \InvalidArgumentException::class );
		$this->guard( array( 10 => $this->post( 10, 'inf_lessons' ) ), array( 10 => array( PostMetaName::Meta->value => array( 'steps' => array( array( 'id' => 's', 'type' => 'assessment', 'payload' => array( 'ref' => 20 ) ) ) ) ) ) )->assertCourse( $this->course() );
	}


	public function test_lesson_candidate_is_checked_before_current_valid_state_is_overwritten(): void {
		$meta = array(
			1 => array( PostMetaName::CourseSelfPacedEnabled->value => true, PostMetaName::Meta->value => array( 'modules' => array( array( 'id' => 'm', 'title' => 'M', 'lesson_ids' => array( 10 ) ) ) ) ),
			10 => array( PostMetaName::Meta->value => array( 'steps' => array() ) ),
		);
		$guard = $this->guard( array( 1 => $this->post( 1, 'inf_courses' ), 10 => $this->post( 10, 'inf_lessons' ) ), $meta, true, true );
		$this->expectException( \InvalidArgumentException::class );
		$guard->assertMetadata( 10, PostMetaName::Meta->value, array( 'steps' => array( array( 'id' => 's', 'type' => 'assessment', 'payload' => array( 'ref' => 20 ) ) ) ) );
	}

	public function test_work_candidate_cannot_insert_manual_task_into_published_self_paced_course(): void {
		$meta = array(
			1 => array( PostMetaName::CourseSelfPacedEnabled->value => true, PostMetaName::Meta->value => array( 'modules' => array( array( 'id' => 'm', 'title' => 'M', 'lesson_ids' => array( 10 ) ) ) ) ),
			10 => array( PostMetaName::Meta->value => array( 'steps' => array( array( 'id' => 's', 'type' => 'work', 'payload' => array( 'ref' => 30 ) ) ) ) ),
			30 => array( PostMetaName::Meta->value => array( 'item_ids' => array() ) ),
		);
		$guard = $this->guard( array( 1 => $this->post( 1, 'inf_courses' ), 10 => $this->post( 10, 'inf_lessons' ), 30 => $this->post( 30, 'inf_works' ), 20 => $this->post( 20, 'inf_tasks' ) ), $meta, false, true );
		$this->expectException( \InvalidArgumentException::class );
		$guard->assertMetadata( 30, PostMetaName::Meta->value, array( 'item_ids' => array( 20 ) ) );
	}

	public function test_lesson_manager_refuses_before_any_post_write(): void {
		$posts = $this->createMock( PostManager::class );
		$posts->expects( self::never() )->method( 'update' );
		$posts->expects( self::never() )->method( 'updateMeta' );
		$guard = $this->createMock( SelfPacedContentGuard::class );
		$guard->method( 'assertMetadata' )->willThrowException( new \InvalidArgumentException( 'Blocked' ) );
		$manager = new \Inc\Managers\Course\LessonManager( $posts, $guard );
		$this->expectException( \InvalidArgumentException::class );
		$manager->update( 10, new \Inc\DTO\Course\LessonDTO( 10, 'inf', 'Урок', array(), 1, 'publish' ) );
	}

}
