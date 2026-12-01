<?php

declare( strict_types=1 );

namespace Inc\DTO\Task;

/**
 * Class AllTasksPageDTO
 *
 * Данные первичного рендера (SSR) страницы «Все задания».
 *
 * $filters — группы фильтров сайдбара, каждая соответствует таксономии предмета
 * (тип задания + пользовательские: год, источник/автор и др.):
 *   [{ taxonomy, name, terms: [{ slug, name, count, url }] }]
 *
 * @package Inc\DTO\Task
 */
readonly class AllTasksPageDTO {

	/**
	 * @param string $subject_key  Ключ предмета.
	 * @param string $subject_name Отображаемое имя предмета.
	 * @param array  $breadcrumbs  Крошки для общего партиала (BreadcrumbsBuilder).
	 * @param array  $filters      Группы фильтров-таксономий (см. описание класса).
	 * @param array  $articles     Статьи сайдбара (подбор — ArticleService::getSidebarArticles).
	 * @param string $articles_url Учебник предмета — ссылка «Все материалы».
	 * @param array  $courses      Блок «Курсы» сайдбара (заглушка программы): CourseCardDTO[]; пусто — блока нет.
	 * @param array  $tasks        Текущая порция: TaskListItemDTO[].
	 * @param int    $total        Полное число заданий с учётом фильтров.
	 * @param int    $per_page     Размер страницы.
	 * @param bool   $has_more     Есть ли ещё страницы (для infinite scroll).
	 * @param int    $next_offset Смещение для следующего AJAX-запроса.
	 * @param string $canonical   Канонический URL текущей страницы.
	 * @param string $previous_url Ссылка на предыдущую страницу базового каталога.
	 * @param string $next_url    Ссылка на следующую страницу базового каталога.
	 * @param string $nonce        Nonce для AJAX-подгрузки.
	 */
	public function __construct(
		public string $subject_key,
		public string $subject_name,
		public array  $breadcrumbs,
		public array  $filters,
		public array  $articles,
		public string $articles_url,
		public array  $courses,
		public array  $tasks,
		public int    $total,
		public int    $per_page,
		public bool   $has_more,
		public int    $next_offset,
		public string $canonical,
		public string $previous_url,
		public string $next_url,
		public string $nonce,
	) {}
}