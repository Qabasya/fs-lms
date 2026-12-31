<?php

declare( strict_types=1 );

namespace Inc\Callbacks\Task;

use Inc\Core\BaseController;
use Inc\Enums\Access\Capability;
use Inc\Enums\Wp\Nonce;
use Inc\Enums\Wp\PostMetaName;
use Inc\Managers\Wp\MetaBoxManager;
use Inc\Enums\Course\WorkType;
use Inc\Enums\Subject\TaskTemplate;
use Inc\MetaBoxes\Fields\HintField;
use Inc\Managers\Wp\PostManager;
use Inc\Services\Subject\PostTypeResolver;
use Inc\Services\Template\TemplateRegistry;
use Inc\Services\Task\TaskFileNormalizationService;
use Inc\Services\Task\TaskFileCopyService;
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
		private readonly \Inc\Services\Course\CourseMaterialAccessService $materialAccess,
		private readonly TaskFileCopyService $fileCopies,
		private readonly ?TaskFileNormalizationService $fileNormalization = null,
	) {}

	/**
	 * Возвращает HTML полей выбранного шаблона для модалки-редактора.
	 * POST: subject_key, template, post_id? (0 = новая задача → пустые поля).
	 */
	public function ajaxGetTaskEditorForm(): void {
		$this->authorize( Nonce::TaskContent, Capability::AuthorLmsCourses );

		$subjectKey = $this->requireKey( 'subject_key' );
		$this->requireStaffSubject( $subjectKey );
		$templateId = $this->requireKey( 'template' );
		$postId     = $this->sanitizeInt( 'post_id' );
		$inline     = $this->sanitizeBool( 'inline_form' );

		$template = $this->templateRegistry->get( $templateId );
		if ( ! $template || ( $inline && ! TaskTemplate::tryFrom( $templateId ) ) ) {
			$this->error( 'Неизвестный шаблон задания' );
			return;
		}

		$postType = PostTypeResolver::tasks( $subjectKey );

		if ( $postId > 0 ) {
			if ( ! $this->materialAccess->canReadMaterial( $postId, get_current_user_id() ) ) {
				$this->error( 'Задание не найдено.' );
				return;
			}
			$post = get_post( $postId );
			if ( ! $post || ( $inline && ! $this->validCopySource( $post, $subjectKey, $templateId, $this->sanitizeInt( 'source_work_id' ) ) ) ) {
				$this->error( 'Задание не найдено или шаблон не совпадает' );
				return;
			}
		} else {
			// Поля task-шаблонов не используют $post — отдаём пустую болванку.
			$post = new \WP_Post( (object) array( 'ID' => 0, 'post_type' => $postType ) );
		}

		ob_start();
		$values = $this->posts->taskMeta( $post->ID );
		if ( $inline ) {
			// В SPA wp.editor.initialize() создаёт редактор после вставки HTML.
			// Все поля, включая отдельные метабоксы, берём из того же шаблона.
			foreach ( $this->inlineFields( $template->get_fields() ) as $id => $config ) {
				$field = $config['object'];
				$value = $values[ $id ] ?? $config['default'] ?? '';
				if ( in_array( $field->editorType(), array( 'rich_text', 'editor', 'hint' ), true ) ) {
					$editorId = 'mc-task-' . $id;
					printf( '<div class="fs-lms-field-group"><label for="%1$s" class="fs-lms-label">%2$s</label><textarea id="%1$s" name="%3$s" rows="8" data-task-rich>%4$s</textarea></div>',
						esc_attr( $editorId ), esc_html( $config['label'] ),
						esc_attr( PostMetaName::Meta->value . '[' . $id . ']' ), esc_textarea( (string) $value ) );
				} else {
					$field->render( $post, $id, $config['label'], $value );
				}
			}
		} else {
			$template->render( $post, $values );
		}
		$html = (string) ob_get_clean();

		$this->success( array( 'html' => $html ) );
	}

	private function inlineFields( array $fields ): array {
		return $fields + array( 'task_hint' => array( 'label' => 'Подсказка', 'object' => new HintField() ) );
	}

	private function validCopySource( ?\WP_Post $post, string $subjectKey, string $templateId, int $workId = 0 ): bool {
		if ( ! $post || in_array( $post->post_status, array( 'trash', 'auto-draft' ), true ) ) {
			return false;
		}
		$isSubjectTask = PostTypeResolver::tasks( $subjectKey ) === $post->post_type;
		$isBankTask = PostTypeResolver::isProblemPostType( $post->post_type )
			&& $subjectKey === (string) $this->posts->getMeta( $post->ID, PostMetaName::BankTaskSubject->value );
		$stored = (string) $this->posts->getMeta( $post->ID, PostMetaName::TemplateType->value );
		if ( ( $stored ?: TaskTemplate::Standard->value ) !== $templateId ) {
			return false;
		}
		if ( $isSubjectTask || $isBankTask ) {
			return true;
		}
		// Источник из банка должен совпадать с предметом задачи; чужие subject-задачи — только опубликованные.
		$sourceSubject = $this->sanitizeKey( 'source_subject_key' );
		$sourceScope = $this->sanitizeKey( 'source_scope' );
		if ( $this->sanitizeInt( 'inline_form' ) && '' !== $sourceSubject && in_array( $sourceScope, array( 'subject', 'all', 'public' ), true ) ) {
			if ( 'publish' === $post->post_status && PostTypeResolver::tasks( $sourceSubject ) === $post->post_type ) {
				return true;
			}
			if ( 'public' !== $sourceScope && PostTypeResolver::isProblemPostType( $post->post_type )
				&& ( 'all' === $sourceScope || $sourceSubject === (string) $this->posts->getMeta( $post->ID, PostMetaName::BankTaskSubject->value ) ) ) {
				return true;
			}
		}
		// Импортированные работы могут содержать задания другого предмета. Разрешаем
		// копию только если задание уже входит в работу целевого предмета, не произвольный ID.
		if ( $workId <= 0 || ( ! PostTypeResolver::isTaskPostType( $post->post_type ) && ! PostTypeResolver::isProblemPostType( $post->post_type ) ) ) {
			return false;
		}
		$work = $this->posts->get( $workId );
		if ( ! $work || PostTypeResolver::works( $subjectKey ) !== $work->post_type || in_array( $work->post_status, array( 'trash', 'auto-draft' ), true ) ) {
			return false;
		}
		$meta = $this->posts->getMeta( $workId, PostMetaName::Meta->value );
		$ids = is_array( $meta['item_ids'] ?? null ) ? $meta['item_ids'] : array();
		return in_array( $post->ID, array_map( 'intval', $ids ), true );
	}

	/**
	 * Создаёт новую задачу или обновляет существующую со всеми полями.
	 * POST: subject_key, template, title, post_id? (0 = создать), fs_lms_meta[...] (поля шаблона).
	 */
	public function ajaxSaveTaskContent(): void {
		$this->authorize( Nonce::TaskContent, Capability::AuthorLmsCourses );

		$subjectKey = $this->requireKey( 'subject_key' );
		$this->requireStaffSubject( $subjectKey );
		$templateId = $this->requireKey( 'template' );
		$title      = $this->requireText( 'title' );
		$postId     = $this->sanitizeInt( 'post_id' );
		$rawMeta    = $this->unslashArray( PostMetaName::Meta->value );

		$template = $this->templateRegistry->get( $templateId );
		if ( ! $template ) {
			$this->error( 'Неизвестный шаблон задания' );
			return;
		}

		$inline = $this->sanitizeBool( 'inline_form' );
		$fields = $inline ? $this->inlineFields( $template->get_fields() ) : $template->get_fields();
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
		$sourceId = $this->sanitizeInt( 'source_task_id' );
		if ( ( $postId > 0 && ! $this->materialAccess->canEditMaterial( $postId, get_current_user_id() ) )
			|| ( $sourceId > 0 && ! $this->materialAccess->canReadMaterial( $sourceId, get_current_user_id() ) ) ) {
			$this->error( 'Задание недоступно.' );
			return;
		}
		if ( $sourceId > 0 && ( ! $internal || ! $this->validCopySource( $this->posts->get( $sourceId ), $subjectKey, $templateId, $inline ? $this->sanitizeInt( 'source_work_id' ) : 0 ) ) ) {
			$this->error( 'Нельзя создать копию этого задания.' );
			return;
		}
		if ( $inline ) {
			$workType = WorkType::tryFrom( $this->sanitizeKey( 'work_type' ) );
			if ( ! $internal || ! $workType || ! in_array( TaskTemplate::tryFrom( $templateId ), $workType->allowedTemplates(), true ) ) {
				$this->error( 'Шаблон не подходит для выбранного типа работы.' );
				return;
			}
		}
		if ( $internal && $postId > 0 ) {
			$this->error( 'Для внутренней копии требуется новое задание.' );
			return;
		}
		if ( $inline && $sourceId > 0 && isset( $rawMeta['task_materials']['attachment_ids'] ) ) {
			// The existing materials field displays one attachment, but older tasks can have multiple.
			$sourceMeta = $this->posts->taskMeta( $sourceId );
			$oldIds = $sourceMeta['task_materials']['attachment_ids'] ?? array();
			$newIds = $rawMeta['task_materials']['attachment_ids'];
			if ( is_array( $oldIds ) && is_array( $newIds ) && count( $newIds ) === 1
				&& (int) ( $oldIds[0] ?? 0 ) === (int) $newIds[0] ) {
				$rawMeta['task_materials']['attachment_ids'] = $oldIds;
			}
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
				$number = $this->sanitizeInt( 'bank_task_number' );
				if ( $number > 0 ) {
					$this->posts->updateMeta( $postId, PostMetaName::BankTaskNumber->value, (string) $number );
				}
				if ( $sourceId > 0 ) {
					$this->posts->updateMeta( $postId, PostMetaName::ForkedFrom->value, $sourceId );
				}
			}
		}

		$this->metaBoxManager->saveFields(
			$postId,
			PostMetaName::Meta->value,
			$rawMeta,
			$fields
		);
		if ( $sourceId > 0 ) {
			$attachmentIds = array();
			$fileOps = array();
			try {
				$copiedMeta = $this->fileCopies->copyMeta( $this->posts->taskMeta( $postId ), $subjectKey, $postId, $attachmentIds, $fileOps );
				$this->posts->updateMeta( $postId, PostMetaName::Meta->value, $copiedMeta );
				if ( $this->posts->taskMeta( $postId ) !== $copiedMeta ) {
					throw new \RuntimeException( 'Не удалось сохранить файлы копии задания.' );
				}
			} catch ( \Throwable $error ) {
				$this->fileCopies->deleteAttachments( $attachmentIds );
				$this->fileCopies->rollbackFiles( $fileOps );
				$this->posts->delete( $postId );
				PluginLogger::exception( 'TaskCopy', $error );
				$this->error( 'Не удалось скопировать файлы задания. ' . $error->getMessage() );
				return;
			}
		}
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
