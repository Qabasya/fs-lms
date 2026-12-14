<?php

declare( strict_types=1 );

namespace Inc\Enums\Wp;

/**
 * Ключи транзиентов плагина — единый источник правды.
 *
 * Значение кейса — префикс; конкретный ключ собирается {@see for()} из
 * идентификатора (токен выгрузки, ID пользователя, ключ предмета). Раньше
 * строки вроде `fs_lms_export_` были продублированы в контроллере и CLI —
 * при переименовании ссылка «протухала» молча.
 */
enum TransientKey: string {

	/** Метаданные одноразовой ссылки на выгрузку ПД / пакета предмета (суффикс — токен). */
	case Export = 'fs_lms_export_';

	/** Причина отказа в удалении контента для нотиса (суффикс — ID пользователя). */
	case DeleteBlocked = 'fs_lms_delete_blocked_';

	/** Причина отказа в правке замороженного варианта экзамена для нотиса (суффикс — ID пользователя). */
	case ExamVariantBlocked = 'fs_lms_exam_variant_blocked_';

	/** Ввод при ошибке проверки критериев (пользователь и задание). */
	case TaskCriteriaDraft = 'fs_lms_criteria_draft_';

	/** Предупреждения о файлах после сохранения задания (ID автора). */
	case TaskFileNormalization = 'fs_lms_task_file_notice_';

	/** HTML-таблица последних заданий предмета (суффикс — ключ предмета). */
	case RecentTasks = 'fs_lms_recent_tasks_';

	/** HTML-таблица последних статей предмета (суффикс — ключ предмета). */
	case RecentArticles = 'fs_lms_recent_articles_';

	/** Карточки каталога учебника — весь банк статей предмета (суффикс — ключ предмета). */
	case ArticleCatalog = 'fs_lms_article_catalog_';

	/** Кэш ответа GitHub Releases API (суффикс — фиксированная метка 'latest', сущность одна на сайт). */
	case GithubRelease = 'fs_lms_github_release_';

	/** Время последнего прогона рассылки «открыта запись» новым ученикам аудитории (суффикс — фиксированная метка). */
	case ExamAudienceSync = 'fs_lms_exam_audience_sync_';

	/**
	 * Полный ключ транзиента.
	 *
	 * @param string|int $suffix Идентификатор конкретной записи
	 */
	public function for( string|int $suffix ): string {
		return $this->value . $suffix;
	}
}
