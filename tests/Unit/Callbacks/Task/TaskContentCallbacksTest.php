<?php

declare( strict_types=1 );

namespace Unit\Callbacks\Task;

use Inc\Callbacks\Task\TaskContentCallbacks;
use Inc\Enums\Wp\PostMetaName;
use Inc\Enums\Subject\TaskTemplate;
use Inc\Managers\Wp\PostManager;
use Inc\Managers\Wp\MetaBoxManager;
use Inc\Services\Template\TemplateRegistry;
use PHPUnit\Framework\TestCase;

/**
 * Регрессия на TaskContentCallbacks (модалка-редактор задачи, Этап 6, Phase F).
 *
 * Слой не имел тестов — из-за чего уехавший импорт `use Inc\Services\PostTypeResolver`
 * (вместо `...\Subject\PostTypeResolver`) ронял ajaxGetTaskEditorForm/ajaxSaveTaskContent
 * фаталом «class not found» → HTTP 500 → «Ошибка сети.» в модалке. Оба метода дёргают
 * `PostTypeResolver::tasks()`, поэтому тесты ниже ловят такую регрессию.
 */
class TaskContentCallbacksTest extends TestCase {
	public function test_saved_task_normalizes_files_after_fields_are_saved(): void {
		fs_test_seed_post( array( 'ID' => 5, 'post_type' => 'inf_tasks', 'post_status' => 'publish', 'post_title' => 'Задача' ) );
		$saved = false;
		$boxes = $this->createMock( MetaBoxManager::class );
		$boxes->method( 'saveFields' )->willReturnCallback( static function () use ( &$saved ): void { $saved = true; } );
		$normalizer = $this->createMock( \Inc\Services\Task\TaskFileNormalizationService::class );
		$normalizer->expects( self::once() )->method( 'apply' )->with( 5 )->willReturnCallback( static function () use ( &$saved ): array {
			self::assertTrue( $saved );
			return array( 'updated' => 1, 'warnings' => array() );
		} );
		$callbacks = new TaskContentCallbacks( new TemplateRegistry(), $boxes, new PostManager(), $this->materialAccess(), $this->fileCopies(), $normalizer );
		$_POST = array( 'subject_key' => 'inf', 'template' => 'standard_task', 'title' => 'Задача', 'post_id' => 5 );
		self::assertTrue( fs_test_capture_json( fn() => $callbacks->ajaxSaveTaskContent() )->success );
	}

	private TaskContentCallbacks $callbacks;

	private function materialAccess(): \Inc\Services\Course\CourseMaterialAccessService {
		$access = $this->createStub( \Inc\Services\Course\CourseMaterialAccessService::class );
		$access->method( 'canReadMaterial' )->willReturn( true );
		$access->method( 'canEditMaterial' )->willReturn( true );
		return $access;
	}


	private function fileCopies(): \Inc\Services\Task\TaskFileCopyService {
		$copy = $this->createStub( \Inc\Services\Task\TaskFileCopyService::class );
		$copy->method( 'copyMeta' )->willReturnArgument( 0 );
		return $copy;
	}

	protected function setUp(): void {
		parent::setUp();
		fs_test_reset_posts();
		fs_test_reset_ajax();
		$this->callbacks = new TaskContentCallbacks(
			new TemplateRegistry(),
			new MetaBoxManager(),
			new PostManager(),
			$this->materialAccess(),
			$this->fileCopies()
		);
	}

	public function test_get_task_editor_form_returns_fields_html(): void {
		fs_test_seed_post( array( 'ID' => 5, 'post_type' => 'inf_tasks', 'post_title' => 'Задача' ) );
		$_POST = array( 'subject_key' => 'inf', 'template' => 'standard_task', 'post_id' => 5 );

		$r = fs_test_capture_json( fn() => $this->callbacks->ajaxGetTaskEditorForm() );

		self::assertTrue( $r->success );
		self::assertArrayHasKey( 'html', $r->payload );
		self::assertNotSame( '', $r->payload['html'] );
	}

	public function test_get_task_editor_form_unknown_template_errors(): void {
		$_POST = array( 'subject_key' => 'inf', 'template' => 'does_not_exist', 'post_id' => 5 );

		self::assertFalse( fs_test_capture_json( fn() => $this->callbacks->ajaxGetTaskEditorForm() )->success );
	}

	public function test_builder_form_includes_condition_and_hint(): void {
		$_POST = array( 'subject_key' => 'inf', 'template' => 'standard_task', 'inline_form' => 1 );
		$r = fs_test_capture_json( fn() => $this->callbacks->ajaxGetTaskEditorForm() );
		self::assertTrue( $r->success );
		self::assertStringContainsString( 'name="fs_lms_meta[common_condition]"', $r->payload['html'] );
		self::assertStringContainsString( 'name="fs_lms_meta[task_hint]"', $r->payload['html'] );
		self::assertStringContainsString( 'data-task-rich', $r->payload['html'] );
	}

	public function test_builder_can_render_all_registered_templates(): void {
		foreach ( TaskTemplate::cases() as $template ) {
			$_POST = array( 'subject_key' => 'inf', 'template' => $template->value, 'inline_form' => 1 );
			$r = fs_test_capture_json( fn() => $this->callbacks->ajaxGetTaskEditorForm() );
			self::assertTrue( $r->success, $template->value );
			self::assertStringContainsString( 'name="fs_lms_meta[task_hint]"', $r->payload['html'], $template->value );
		}
	}

	public function test_builder_rejects_code_in_survey(): void {
		$_POST = array( 'subject_key' => 'inf', 'template' => 'code_task', 'title' => 'Code',
			'inline_form' => 1, 'internal_problem' => 1, 'work_type' => 'survey' );
		self::assertFalse( fs_test_capture_json( fn() => $this->callbacks->ajaxSaveTaskContent() )->success );
	}

	public function test_builder_copy_preserves_source_and_records_provenance(): void {
		fs_test_seed_post( array( 'ID' => 5, 'post_type' => 'inf_tasks', 'post_status' => 'publish', 'post_title' => 'Original' ) );
		$_POST = array( 'subject_key' => 'inf', 'template' => 'standard_task', 'title' => 'Copy',
			'inline_form' => 1, 'internal_problem' => 1, 'work_type' => 'practice', 'source_task_id' => 5,
			'fs_lms_meta' => array( 'common_condition' => 'Condition', 'task_hint' => 'Hint' ) );
		$r = fs_test_capture_json( fn() => $this->callbacks->ajaxSaveTaskContent() );
		self::assertTrue( $r->success );
		$id = $r->payload['id'];
		self::assertNotSame( 5, $id );
		self::assertSame( 'draft', get_post( $id )->post_status );
		self::assertEquals( 5, get_post_meta( $id, PostMetaName::ForkedFrom->value, true ) );
		self::assertSame( 'inf', get_post_meta( $id, PostMetaName::BankTaskSubject->value, true ) );
		self::assertSame( 'Hint', get_post_meta( $id, PostMetaName::Meta->value, true )['task_hint'] );
		self::assertSame( 'Original', get_post( 5 )->post_title );
	}

	public function test_builder_rejects_source_from_another_subject(): void {
		fs_test_seed_post( array( 'ID' => 5, 'post_type' => 'inf_tasks', 'post_status' => 'publish', 'post_title' => 'Original' ) );
		$_POST = array( 'subject_key' => 'math', 'template' => 'standard_task', 'title' => 'Copy',
			'inline_form' => 1, 'internal_problem' => 1, 'work_type' => 'practice', 'source_task_id' => 5 );
		self::assertFalse( fs_test_capture_json( fn() => $this->callbacks->ajaxSaveTaskContent() )->success );
		self::assertSame( 'Original', get_post( 5 )->post_title );
	}

	public function test_builder_can_copy_foreign_task_already_in_imported_work(): void {
		fs_test_seed_post( array( 'ID' => 5, 'post_type' => 'inf_tasks', 'post_status' => 'draft', 'post_title' => 'Original' ), array(
			PostMetaName::Meta->value => array( 'common_condition' => 'Source condition' ),
		) );
		fs_test_seed_post( array( 'ID' => 7, 'post_type' => 'math_works', 'post_status' => 'draft' ), array(
			PostMetaName::Meta->value => array( 'item_ids' => array( 5 ) ),
		) );
		$_POST = array( 'subject_key' => 'math', 'template' => 'standard_task', 'post_id' => 5,
			'inline_form' => 1, 'source_work_id' => 7 );
		$form = fs_test_capture_json( fn() => $this->callbacks->ajaxGetTaskEditorForm() );
		self::assertTrue( $form->success );
		self::assertStringContainsString( 'Source condition', $form->payload['html'] );
		$_POST = array( 'subject_key' => 'math', 'template' => 'standard_task', 'title' => 'Copy',
			'inline_form' => 1, 'internal_problem' => 1, 'work_type' => 'practice', 'source_task_id' => 5, 'source_work_id' => 7,
			'fs_lms_meta' => array( 'common_condition' => 'Edited condition' ) );
		$result = fs_test_capture_json( fn() => $this->callbacks->ajaxSaveTaskContent() );
		self::assertTrue( $result->success );
		$id = $result->payload['id'];
		self::assertNotSame( 5, $id );
		self::assertSame( 'math', get_post_meta( $id, PostMetaName::BankTaskSubject->value, true ) );
		self::assertEquals( 5, get_post_meta( $id, PostMetaName::ForkedFrom->value, true ) );
		self::assertSame( 'Edited condition', get_post_meta( $id, PostMetaName::Meta->value, true )['common_condition'] );
		self::assertSame( 'Source condition', get_post_meta( 5, PostMetaName::Meta->value, true )['common_condition'] );
	}

	public function test_foreign_copy_requires_real_membership_in_target_subject_work(): void {
		fs_test_seed_post( array( 'ID' => 5, 'post_type' => 'inf_tasks', 'post_status' => 'publish' ) );
		fs_test_seed_post( array( 'ID' => 7, 'post_type' => 'math_works', 'post_status' => 'draft' ), array(
			PostMetaName::Meta->value => array( 'item_ids' => array( 99 ) ),
		) );
		fs_test_seed_post( array( 'ID' => 8, 'post_type' => 'inf_works', 'post_status' => 'draft' ), array(
			PostMetaName::Meta->value => array( 'item_ids' => array( 5 ) ),
		) );
		foreach ( array( 7, 8, 999 ) as $workId ) {
			$_POST = array( 'subject_key' => 'math', 'template' => 'standard_task', 'post_id' => 5, 'inline_form' => 1, 'source_work_id' => $workId );
			self::assertFalse( fs_test_capture_json( fn() => $this->callbacks->ajaxGetTaskEditorForm() )->success );
			$_POST = array( 'subject_key' => 'math', 'template' => 'standard_task', 'title' => 'Copy', 'inline_form' => 1,
				'internal_problem' => 1, 'work_type' => 'practice', 'source_task_id' => 5, 'source_work_id' => $workId );
			self::assertFalse( fs_test_capture_json( fn() => $this->callbacks->ajaxSaveTaskContent() )->success );
		}
	}

	public function test_bank_copy_accepts_explicit_published_foreign_source_only(): void {
		fs_test_seed_post( array( 'ID' => 5, 'post_type' => 'inf_tasks', 'post_status' => 'publish' ) );
		fs_test_seed_post( array( 'ID' => 6, 'post_type' => 'inf_tasks', 'post_status' => 'draft' ) );
		foreach ( array( array( 5, 'inf', true ), array( 6, 'inf', false ), array( 5, 'physics', false ) ) as [ $id, $subject, $allowed ] ) {
			$_POST = array( 'subject_key' => 'math', 'template' => 'standard_task', 'post_id' => $id,
				'inline_form' => 1, 'source_subject_key' => $subject, 'source_scope' => 'public' );
			self::assertSame( $allowed, fs_test_capture_json( fn() => $this->callbacks->ajaxGetTaskEditorForm() )->success );
			$_POST = array( 'subject_key' => 'math', 'template' => 'standard_task', 'title' => 'Copy', 'inline_form' => 1,
				'internal_problem' => 1, 'work_type' => 'practice', 'source_task_id' => $id,
				'source_subject_key' => $subject, 'source_scope' => 'public' );
			self::assertSame( $allowed, fs_test_capture_json( fn() => $this->callbacks->ajaxSaveTaskContent() )->success );
		}
	}

	public function test_builder_copy_keeps_legacy_multiple_materials_if_selection_unchanged(): void {
		fs_test_seed_post( array( 'ID' => 5, 'post_type' => 'inf_tasks', 'post_status' => 'publish', 'post_title' => 'Original' ), array(
			PostMetaName::TemplateType->value => 'file_answer_task',
			PostMetaName::Meta->value => array( 'task_materials' => array( 'attachment_ids' => array( 7, 8 ) ) ),
		) );
		$_POST = array( 'subject_key' => 'inf', 'template' => 'file_answer_task', 'title' => 'Copy',
			'inline_form' => 1, 'internal_problem' => 1, 'work_type' => 'practice', 'source_task_id' => 5,
			'fs_lms_meta' => array( 'task_materials' => array( 'attachment_ids' => array( '7' ) ) ) );
		$r = fs_test_capture_json( fn() => $this->callbacks->ajaxSaveTaskContent() );
		self::assertTrue( $r->success );
		self::assertSame( array( 7, 8 ), get_post_meta( $r->payload['id'], PostMetaName::Meta->value, true )['task_materials']['attachment_ids'] );
	}

	public function test_save_task_content_creates_subject_task(): void {
		$GLOBALS['_fs_test_user_id'] = 42; // авторство банка (Фаза 1): создатель = текущий юзер
		$_POST = array( 'subject_key' => 'inf', 'template' => 'standard_task', 'title' => 'Новая задача', 'post_id' => 0 );

		$r = fs_test_capture_json( fn() => $this->callbacks->ajaxSaveTaskContent() );

		self::assertTrue( $r->success );
		self::assertGreaterThan( 0, $r->payload['id'] );
		$post = get_post( $r->payload['id'] );
		self::assertSame( 'inf_tasks', $post->post_type );
		self::assertSame( 'Новая задача', $r->payload['title'] );
		self::assertSame( 42, $post->post_author ); // post_author проставлен создателем
	}

	public function test_save_task_content_missing_subject_errors(): void {
		$_POST = array( 'template' => 'standard_task', 'title' => 'X' );

		self::assertFalse( fs_test_capture_json( fn() => $this->callbacks->ajaxSaveTaskContent() )->success );
	}

	public function test_existing_task_can_be_edited_inline(): void {
		fs_test_seed_post( array( 'ID' => 5, 'post_type' => 'inf_tasks', 'post_title' => 'Задача' ) );
		$_POST = array( 'subject_key' => 'inf', 'template' => 'standard_task', 'title' => 'Новое', 'post_id' => 5, 'fs_lms_meta' => array() );

		$r = fs_test_capture_json( fn() => $this->callbacks->ajaxSaveTaskContent() );

		self::assertTrue( $r->success );
		self::assertSame( 'Новое', get_post( 5 )->post_title );
	}
}
