<?php

declare( strict_types=1 );

namespace Inc\Callbacks\Subject;

use Inc\Controllers\Builders\PostsListTablePresenter;
use Inc\Managers\Wp\TransientManager;
use Inc\Enums\Wp\TransientKey;
use Inc\Core\BaseController;
use Inc\Enums\Access\Capability;
use Inc\Enums\Wp\Nonce;
use Inc\Managers\Wp\PostManager;
use Inc\Managers\Wp\TermManager;
use Inc\Repositories\OptionsRepositories\BoilerplateRepository;
use Inc\Repositories\OptionsRepositories\MetaBoxRepository;
use Inc\Repositories\OptionsRepositories\SubjectRepository;
use Inc\Repositories\OptionsRepositories\TaxonomyRepository;
use Inc\Services\Subject\PostTypeResolver;
use Inc\Shared\Traits\Authorizer;
use Inc\Shared\Traits\Sanitizer;
use Inc\Shared\Traits\TaxonomySeeder;
use Inc\Shared\Traits\TemplateRenderer;

/**
 * Class SubjectDataCallbacks
 *
 * AJAX-обработчики для получения данных предметов (таблицы, списки, кеширование).
 *
 * @package Inc\Callbacks
 *
 * ### Основные обязанности:
 *
 * 1. **Таблицы постов** — генерация HTML для WP_ListTable заданий и статей.
 * 2. **Фильтрация по номерам** — получение заданий по конкретному термину таксономии.
 * 3. **Последние записи** — получение последних 10 заданий/статей с кешированием.
 */
class SubjectDataCallbacks extends BaseController {
	use Authorizer;
	use Sanitizer;
	use TaxonomySeeder;
	use TemplateRenderer;

	public function __construct(
		private SubjectRepository $subjects,
		private TaxonomyRepository $taxonomies,
		private MetaBoxRepository $metaboxes,
		private BoilerplateRepository $boilerplates,
		private TermManager $terms,
		private PostManager $posts,
		private TransientManager $transients,
	) {
		parent::__construct();
	}

	// ============================ AJAX-КОЛЛБЕКИ (Работа с данными предмета) ============================ //

	/**
	 * Возвращает HTML таблицы постов для AJAX-обновления вкладки.
	 *
	 * @return void
	 */
	public function ajaxGetPostsTable(): void {
		$this->authorize( Nonce::Subject, Capability::ManageSubjects );

		// Санитизация параметров запроса
		$subject_key = $this->sanitizeKey( 'subject_key' );
		$this->requireStaffSubject( $subject_key );
		$tab         = $this->sanitizeKey( 'tab' );
		$page_slug   = $this->sanitizeText( 'page_slug' );

		// Проверка корректности вкладки (tab-2 — задания, tab-3 — статьи)
		if ( ! in_array( $tab, array( 'tab-2', 'tab-3' ), true ) || ! $subject_key ) {
			$this->error(
				'Неверные параметры запроса.',
				array(
					'tab' => $tab,
					'key' => $subject_key,
				)
			);
		}

		// Подготовка глобальных переменных для работы WP_ListTable
		$this->prepareTableGlobals();

		// Определение типа поста
		$post_type = 'tab-2' === $tab ? PostTypeResolver::tasks( $subject_key ) : PostTypeResolver::articles( $subject_key );

		// Эпик 18: у предмета без банка (hasBank=false) этот CPT не зарегистрирован —
		// post_type_object был бы null, а WP_ListTable упал бы на labels->search_items.
		if ( ! post_type_exists( $post_type ) ) {
			$this->error( 'У этого предмета нет собственного банка заданий/статей.' );
		}

		// Презентер готовит нативную WP-таблицу для страницы плагина
		$t = PostsListTablePresenter::for( $post_type, $page_slug, $tab );

		// Сборка HTML: представления (views), форма поиска, таблица, контейнер для AJAX, inline-редактор
		$html = $t->views()
				. '<form id="posts-filter" method="get">' . $t->searchBox() . $t->display() . '</form>'
				. '<div id="ajax-response"></div>'
				. $t->inlineEdit();

		// restore() — восстанавливает глобальные переменные после работы ListTable
		$t->restore();

		$this->success( array( 'html' => $html ) );
	}

	/**
	 * Получает список задач по конкретному номеру задания (термину).
	 *
	 * @return void
	 */
	public function ajaxGetTasksByNumber(): void {
		$this->authorize( Nonce::Subject, Capability::ManageSubjects );

		$subject_key = $this->requireKey( 'subject_key' );
		$this->requireStaffSubject( $subject_key );
		$term_id    = $this->sanitizeInt( 'term_id' );
		$tax_number = "{$subject_key}_task_number";

		if ( ! $term_id ) {
			$this->error( 'Не выбран номер задания' );
		}

		// Получение всех пользовательских таксономий предмета
		$all_taxonomies = $this->taxonomies->getBySubject( $subject_key );
		// array_filter() — исключаем системную таксономию номеров заданий
		$visible_tax = array_filter( $all_taxonomies, fn( $t ) => $t->slug !== $tax_number );

		// getPostsByTerm() — получает посты, привязанные к указанному термину таксономии
		$rows = $this->posts->getPostsByTerm( PostTypeResolver::tasks( $subject_key ), $tax_number, $term_id, $visible_tax );

		$html = $this->view(
			'admin/components/ajax-tables/task-ajax-table',
			array(
				'rows'       => $rows,
				'taxonomies' => $visible_tax,
			)
		);

		$this->success( array( 'html' => $html ) );
	}

	/**
	 * Получает последние 10 созданных задач по предмету (с кешированием).
	 *
	 * @return void
	 */
	public function ajaxGetRecentTasks(): void {
		$this->authorize( Nonce::Subject, Capability::ManageSubjects );

		$subject_key = $this->requireKey( 'subject_key' );
		$this->requireStaffSubject( $subject_key );

		// Кеш готового HTML таблицы — на сутки; сбрасывается ContentCacheService при правках
		if ( $html = $this->transients->get( TransientKey::RecentTasks, $subject_key ) ) {
			$this->success( array( 'html' => $html ) );
		}

		$tax_number = "{$subject_key}_task_number";
		$taxonomies = $this->taxonomies->getBySubject( $subject_key );
		$other_tax  = array_filter( $taxonomies, fn( $t ) => $t->slug !== $tax_number );

		// getRecentPosts() — получает последние N постов указанного типа
		$rows = $this->posts->getRecentPosts( PostTypeResolver::tasks( $subject_key ), 10, $tax_number, $other_tax );

		$html = $this->view(
			'admin/components/ajax-tables/tasks-ajax-table',
			array(
				'rows'       => $rows,
				'taxonomies' => $other_tax,
			)
		);

		// DAY_IN_SECONDS — константа WordPress (86400 секунд = 1 сутки)
		$this->transients->set( TransientKey::RecentTasks, $subject_key, $html, DAY_IN_SECONDS );

		$this->success( array( 'html' => $html ) );
	}

	/**
	 * Получает последние 10 статей по предмету (с кешированием).
	 *
	 * @return void
	 */
	public function ajaxGetRecentArticles(): void {
		$this->authorize( Nonce::Subject, Capability::ManageSubjects );

		$subject_key = $this->requireKey( 'subject_key' );
		$this->requireStaffSubject( $subject_key );

		if ( $html = $this->transients->get( TransientKey::RecentArticles, $subject_key ) ) {
			$this->success( array( 'html' => $html ) );
		}

		$rows = $this->posts->getRecentPosts( PostTypeResolver::articles( $subject_key ), 10, "{$subject_key}_task_number", array() );

		$html = $this->view(
			'admin/components/ajax-tables/articles-ajax-table',
			array(
				'rows'       => $rows,
				'taxonomies' => array(),
			)
		);

		$this->transients->set( TransientKey::RecentArticles, $subject_key, $html, DAY_IN_SECONDS );

		$this->success( array( 'html' => $html ) );
	}

	// ============================ ПРИВАТНЫЕ МЕТОДЫ ============================ //

	/**
	 * Подготавливает глобальные переменные $_GET/$_REQUEST для WP_ListTable.
	 *
	 * @return void
	 */
	private function prepareTableGlobals(): void {
		$status = $this->sanitizeKey( 'post_status' );
		$paged  = $this->sanitizeInt( 'paged' );
		$s      = $this->sanitizeText( 's' );

		// WP_ListTable читает параметры фильтрации из суперглобальных массивов —
		// здесь ЗАПИСЬ уже санитизированных значений (подготовка окружения), не чтение ввода.
		if ( $status ) {
			$_GET['post_status'] = $_REQUEST['post_status'] = $status;
		}
		if ( $paged > 1 ) {
			$_GET['paged'] = $_REQUEST['paged'] = $paged;
		}
		if ( '' !== $s ) {
			$_GET['s'] = $_REQUEST['s'] = $s;
		}
	}

	/**
	 * Обертка над render() для захвата буфера вывода.
	 *
	 * @param string $path Путь к шаблону (относительно папки templates)
	 * @param array  $args Аргументы, передаваемые в шаблон
	 *
	 * @return string
	 */
	private function view( string $path, array $args ): string {
		ob_start();
		$this->render( $path, $args );
		return (string) ob_get_clean();
	}
}
