<?php

declare( strict_types=1 );

namespace Inc\Callbacks\Task;

use Inc\Core\BaseController;
use Inc\Enums\Access\Capability;
use Inc\Enums\Wp\Nonce;
use Inc\Enums\Wp\PostMetaName;
use Inc\Managers\Wp\MetaBoxManager;
use Inc\Managers\Wp\PostManager;
use Inc\Services\Subject\PostTypeResolver;
use Inc\Services\Template\TemplateRegistry;
use Inc\Services\Task\TaskFileNormalizationService;
use Inc\Shared\PluginLogger;
use Inc\Shared\Traits\Authorizer;
use Inc\Shared\Traits\Sanitizer;

/**
 * AJAX-обработчики inline-редактора задач (Phase F, Этап 6).
 *
 * Источник истины полей — PHP `Fields/*` (путь A): модалка запрашивает готовую
 * HTML-разметку полей шаблона ({@see ajaxGetTaskEditorForm}) и отправляет её
 * как `fs_lms_meta[...]` — тот же формат, что и нативный метабокс. Сохранение
 * идёт общим путём {@see MetaBoxManager::saveFields()}. JS поля не строит.
 */
class TaskContentCallbacks extends BaseController {

	use Authorizer;
	use Sanitizer;

	public function __construct(
		private readonly TemplateRegistry $templateRegistry,
		private readonly MetaBoxManager   $metaBoxManager,
		private readonly PostManager      $posts,
		private readonly ?TaskFileNormalizationService $fileNormalization = null,
	) {}

	/**
	 * Возвращает HTML полей выбранного шаблона для модалки-редактора.
	 * POST: subject_key, template, post_id? (0 = новая задача → пустые поля).
	 */
	public function ajaxGetTaskEditorForm(): void {
		$this->authorize( Nonce::TaskContent, Capability::AuthorLmsCourses );

		$subjectKey = $this->requireKey( 'subject_key' );
		$templateId = $this->requireKey( 'template' );
		$postId     = $this->sanitizeInt( 'post_id' );

		$template = $this->templateRegistry->get( $templateId );
		if ( ! $template ) {
			$this->error( 'Неизвестный шаблон задания' );
			return;
		}

		$postType = PostTypeResolver::tasks( $subjectKey );

		if ( $postId > 0 ) {
			$post = get_post( $postId );
			if ( ! $post ) {
				$this->error( 'Задание не найдено' );
				return;
			}
		} else {
			// Поля task-шаблонов не используют $post — отдаём пустую болванку.
			$post = new \WP_Post( (object) array( 'ID' => 0, 'post_type' => $postType ) );
		}

		ob_start();
		$template->render( $post, $this->posts->taskMeta( $post->ID ) );
		$html = (string) ob_get_clean();

		$this->success( array( 'html' => $html ) );
	}

	/**
	 * Создаёт новую задачу или обновляет существующую со всеми полями.
	 * POST: subject_key, template, title, post_id? (0 = создать), fs_lms_meta[...] (поля шаблона).
	 */
	public function ajaxSaveTaskContent(): void {
		$this->authorize( Nonce::TaskContent, Capability::AuthorLmsCourses );

		$subjectKey = $this->requireKey( 'subject_key' );
		$templateId = $this->requireKey( 'template' );
		$title      = $this->requireText( 'title' );
		$postId     = $this->sanitizeInt( 'post_id' );
		$rawMeta    = $this->unslashArray( PostMetaName::Meta->value );

		$template = $this->templateRegistry->get( $templateId );
		if ( ! $template ) {
			$this->error( 'Неизвестный шаблон задания' );
			return;
		}

		$fields = $template->get_fields();
		if ( isset( $rawMeta['task_criteria'], $fields['task_criteria']['object'] ) ) {
			try {
				$fields['task_criteria']['object']->sanitize( $rawMeta['task_criteria'] );
			} catch ( \InvalidArgumentException $error ) {
				$this->error( $error->getMessage() );
				return;
			}
		}

		$postType = PostTypeResolver::tasks( $subjectKey );

		$internal = $this->sanitizeBool( 'internal_problem' );
		if ( $internal && $postId > 0 ) {
			$this->error( 'Для внутренней копии требуется новое задание.' );
			return;
		}
		if ( $postId > 0 ) {
			$this->posts->update( $postId, array( 'post_title' => $title ) );
		} else {
			$postId = $this->posts->insert( array(
				'post_type'   => $internal ? PostTypeResolver::problems() : $postType,
				'post_title'  => $title,
				'post_status' => $internal ? 'draft' : 'publish',
				// Авторство банка (общий банк, фильтр по автору — потом): создатель = текущий юзер.
				'post_author' => get_current_user_id(),
			) );

			if ( 0 === $postId ) {
				$this->error( 'Не удалось создать задание' );
				return;
			}

			$this->posts->updateMeta( $postId, PostMetaName::TemplateType->value, $templateId );
			if ( $internal ) {
				$this->posts->updateMeta( $postId, PostMetaName::BankTaskSubject->value, $subjectKey );
			}
		}

		$this->metaBoxManager->saveFields(
			$postId,
			PostMetaName::Meta->value,
			$rawMeta,
			$fields
		);
		$warnings = array();
		$savedPost = $this->posts->get( $postId );
		if ( $this->fileNormalization && $savedPost && 'publish' === $savedPost->post_status && PostTypeResolver::isTaskPostType( $savedPost->post_type ) ) {
			try {
				$warnings = $this->fileNormalization->apply( $postId )['warnings'];
			} catch ( \Throwable $error ) {
				PluginLogger::exception( 'TaskFiles', $error );
				$warnings[] = 'Файлы задания не переименованы: ' . $error->getMessage();
			}
		}

		$this->success( array(
			'id'       => $postId,
			'title'    => get_the_title( $postId ),
			'template' => $templateId,
			'edit_url' => get_edit_post_link( $postId, '' ),
			'file_warnings' => $warnings,
		) );
	}
}
