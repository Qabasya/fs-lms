<?php

declare( strict_types=1 );

namespace Inc\Controllers\Subject;

use Inc\Controllers\System\AjaxController;

use Inc\Controllers\Builders\SubjectTaskListFilters;
use Inc\Callbacks\Subject\SubjectBundleCallbacks;
use Inc\Callbacks\Subject\SubjectCrudCallbacks;
use Inc\Callbacks\Subject\SubjectDataCallbacks;
use Inc\Callbacks\Subject\SubjectImportExportCallbacks;
use Inc\Callbacks\Subject\SubjectValidationCallbacks;
use Inc\Callbacks\Subject\TaxonomySettingsCallbacks;
use Inc\Callbacks\Task\TemplateCallbacks;
use Inc\Callbacks\Task\TemplateManagerCallbacks;
use Inc\Contracts\LogEventDispatcherInterface;
use Inc\Core\DeferredCallbacks;
use Inc\DTO\Log\Events\EntityChangedEvent;
use Inc\Enums\Wp\AjaxHook;
use Inc\Enums\Log\EntityType;
use Inc\Enums\Log\LogEvent;
use Inc\Enums\Log\OperationType;
use Inc\Registrars\SubjectContentRegistrar;
use Inc\Repositories\OptionsRepositories\SubjectRepository;
use Inc\Repositories\OptionsRepositories\TaxonomyRepository;
use Inc\Services\Subject\ContentCacheService;
use Inc\Services\Subject\PostTypeResolver;
use Inc\Services\Subject\TaskNumberTermGuard;
use Inc\Shared\Traits\NumericSorter;
use Inc\Shared\Traits\TemplateRenderer;

/**
 * Class SubjectController
 *
 * Контроллер для управления предметами и связанными с ними CPT.
 *
 * @package Inc\Controllers
 *
 * ### Основные обязанности:
 *
 * 1. **Регистрация CPT** — динамически создаёт типы постов "задания" и "статьи" для каждого предмета.
 * 2. **Регистрация таксономий** — подключает фиксированную таксономию номеров заданий и пользовательские таксономии.
 * 3. **Регистрация AJAX-хуков** — подключает обработчики CRUD, данных, импорта/экспорта, таксономий и шаблонов.
 * 4. **Настройка сортировки** — реализует числовую сортировку для таксономии номеров заданий.
 * 5. **Кеширование** — очищает кеш при сохранении/удалении постов.
 *
 * ### Архитектурная роль:
 *
 * Делегирует регистрацию CPT и таксономий специализированным регистраторам, а AJAX-логику — коллбекам.
 */
class SubjectController extends AjaxController {
	use NumericSorter;
	use TemplateRenderer;

	public function __construct(
		private readonly SubjectRepository $subjects,
		private readonly SubjectContentRegistrar $content_registrar,
		private readonly TaxonomyRepository $taxonomies,
		private readonly LogEventDispatcherInterface $logEvents,
		private readonly DeferredCallbacks $deferred,
	) {
		parent::__construct();
	}

	// ============================ ПУБЛИЧНЫЕ МЕТОДЫ ============================ //

	/**
	 * Точка входа контроллера — регистрирует все его компоненты.
	 *
	 * @return void
	 */
	public function register(): void {
		// Регистрация CPT и таксономий для всех предметов
		$task_post_types = $this->content_registrar->registerAll( $this->subjects->readAll() );

		// Метабокс «Номера заданий» на экране задания скрыт — номер выбирается в модалке
		if ( ! empty( $task_post_types ) ) {
			add_action(
				'add_meta_boxes',
				static function () use ( $task_post_types ): void {
					foreach ( $task_post_types as $task_cpt ) {
						remove_meta_box( 'tagsdiv-' . PostTypeResolver::subjectFromTaskPostType( $task_cpt ) . '_task_number', $task_cpt, 'side' );
					}
				}
			);
		}

		// Валидация обязательных таксономий при сохранении поста
		add_filter( 'wp_insert_post_data', $this->deferred->callback( SubjectValidationCallbacks::class, 'validateRequiredTaxonomies' ), 10, 2 );

		// Регистрация AJAX-обработчиков (унаследовано из AjaxController)
		parent::register();

		// Настройка числовой сортировки терминов таксономий
		$this->setupTermSorting();

		add_action( 'admin_notices', $this->deferred->callback( SubjectValidationCallbacks::class, 'showEmptyRequiredTaxNotice' ) );
		add_action( 'created_term', array( $this, 'onTermCreated' ), 10, 3 );

		// Валидация терминов "Номера заданий" на нативных экранах WP (edit-tags.php):
		// добавление — pre_insert_term, переименование (в т.ч. быстрое) — edit_terms.
		add_filter( 'pre_insert_term', $this->deferred->callback( TaskNumberTermGuard::class, 'validateInsert' ), 10, 2 );
		add_filter( 'wp_insert_term_data', $this->deferred->callback( TaskNumberTermGuard::class, 'normalizeSlug' ), 10, 2 );
		add_action( 'edit_terms', $this->deferred->callback( TaskNumberTermGuard::class, 'validateUpdate' ), 10, 3 );
		// Удаление номера с привязанными записями: право прячет ссылку, действие — страховка.
		add_filter( 'map_meta_cap', $this->deferred->callback( TaskNumberTermGuard::class, 'restrictDeleteCapability' ), 10, 4 );
		add_action( 'pre_delete_term', $this->deferred->callback( TaskNumberTermGuard::class, 'preventDeleteWithContent' ), 10, 2 );



		// Очистка кеша при сохранении или удалении поста
		// 'save_post' — хук сохранения поста (передаёт ID и объект поста)
		add_action( 'save_post', $this->deferred->callback( ContentCacheService::class, 'clearRecentContentCache' ), 10, 2 );

		// 'delete_post' — хук удаления поста (передаёт ID поста)
		add_action( 'delete_post', $this->deferred->callback( ContentCacheService::class, 'clearCacheOnDelete' ) );

		// 'template_include' — фильтр для подмены шаблона темы
		add_filter( 'template_include', $this->deferred->callback( TemplateCallbacks::class, 'loadTaskFrontendTemplate' ) );

		// Фильтры над нативной таблицей заданий предмета.
		add_action( 'restrict_manage_posts', array( $this, 'renderTaskListFilters' ), 10, 2 );

		// Кастомный статус «В архиве» для банков контента (жизненный цикл, T1.27).
		add_action( 'init', array( $this, 'registerArchivedStatus' ) );
	}

	/**
	 * Фильтры над таблицей заданий предмета (хук restrict_manage_posts).
	 *
	 * Отбор по выбранным значениям делает сам WordPress: таксономии предмета
	 * зарегистрированы с `query_var`, а `author` — штатный параметр экрана
	 * `edit.php`. Поэтому своего `pre_get_posts` тут нет.
	 *
	 * @param string $post_type CPT экрана
	 * @param string $which     Позиция панели: top|bottom
	 *
	 * @return void
	 */
	public function renderTaskListFilters( string $post_type, string $which = 'top' ): void {
		if ( 'top' !== $which || ! PostTypeResolver::isTaskPostType( $post_type ) ) {
			return;
		}

		$this->render( 'admin/subject/task-filters', ($this->deferred->callback( SubjectTaskListFilters::class, 'data' ))( $post_type ) );
	}

	/**
	 * Регистрирует кастомный статус публикации `fs_archived` для банков контента.
	 *
	 * Архивный контент убран из селекторов для новых ссылок, но существующие
	 * ссылки на него продолжают резолвиться (пост существует).
	 *
	 * @return void
	 */
	public function registerArchivedStatus(): void {
		register_post_status(
			'fs_archived',
			array(
				'label'                     => 'В архиве',
				'public'                    => false,
				'internal'                  => false,
				'protected'                 => true,
				'exclude_from_search'       => true,
				'show_in_admin_all_list'    => false,
				'show_in_admin_status_list' => true,
				'label_count'               => _n_noop(
					'В архиве <span class="count">(%s)</span>',
					'В архиве <span class="count">(%s)</span>'
				),
			)
		);
	}

	// ============================ AJAX-ДЕЙСТВИЯ ============================ //

	/**
	 * Возвращает список AJAX-действий для регистрации (только для авторизованных пользователей).
	 *
	 * @return array Массив действий, каждое с хуком и объектом-коллбеком
	 */
	protected function ajaxActions(): array {
		return array(
			// CRUD-операции с предметами
			$this->deferred->ajax( AjaxHook::StoreSubject, SubjectCrudCallbacks::class ),
			$this->deferred->ajax( AjaxHook::SaveSubjectExam, SubjectCrudCallbacks::class ),
			$this->deferred->ajax( AjaxHook::UpdateSubject, SubjectCrudCallbacks::class ),
			$this->deferred->ajax( AjaxHook::DeleteSubject, SubjectCrudCallbacks::class ),
			$this->deferred->ajax( AjaxHook::ToggleSubjectArchive, SubjectCrudCallbacks::class ),
			// Получение данных (таблицы, списки)
			$this->deferred->ajax( AjaxHook::GetPostsTable, SubjectDataCallbacks::class ),
			$this->deferred->ajax( AjaxHook::GetTasksByNumber, SubjectDataCallbacks::class ),
			$this->deferred->ajax( AjaxHook::GetRecentTasks, SubjectDataCallbacks::class ),
			$this->deferred->ajax( AjaxHook::GetRecentArticles, SubjectDataCallbacks::class ),
			// Импорт/экспорт предметов
			$this->deferred->ajax( AjaxHook::ExportSubject, SubjectImportExportCallbacks::class ),
			$this->deferred->ajax( AjaxHook::ImportSubject, SubjectImportExportCallbacks::class ),
			$this->deferred->ajax( AjaxHook::PreviewSubjectImport, SubjectImportExportCallbacks::class ),
			// Полный пакет переноса предмета (ZIP)
			$this->deferred->ajax( AjaxHook::ExportSubjectBundle, SubjectBundleCallbacks::class ),
			$this->deferred->ajax( AjaxHook::PreviewSubjectBundle, SubjectBundleCallbacks::class ),
			$this->deferred->ajax( AjaxHook::ImportSubjectBundle, SubjectBundleCallbacks::class ),
			// Управление таксономиями
			$this->deferred->ajax( AjaxHook::StoreTaxonomy, TaxonomySettingsCallbacks::class ),
			$this->deferred->ajax( AjaxHook::UpdateTaxonomy, TaxonomySettingsCallbacks::class ),
			$this->deferred->ajax( AjaxHook::DeleteTaxonomy, TaxonomySettingsCallbacks::class ),
			// Управление шаблонами метабоксов
			$this->deferred->ajax( AjaxHook::UpdateTermTemplate, TemplateManagerCallbacks::class ),
		);
	}

	// ============================ ПРИВАТНЫЕ МЕТОДЫ ============================ //

	/**
	 * Подключает числовую сортировку для таксономий вида "{subject}_task_number".
	 *
	 * @return void
	 */
	private function setupTermSorting(): void {
		// numericSortFilter() — метод трейта NumericSorter: строит фильтр,
		// хук вешаем здесь (регистрация хуков — обязанность контроллера).
		add_filter(
			'get_terms_orderby', // Хук WordPress для изменения сортировки терминов
			$this->numericSortFilter( 't.name', array( self::class, 'isTaskNumberTaxonomyQuery' ) ),
			10,
			2
		);
	}

	/**
	 * Условие для {@see numericSortFilter()}: запрос идёт по таксономии
	 * `{subject}_task_number`. `$args['taxonomy']` может отсутствовать или прийти
	 * пустым массивом (напр. `term_exists()` без явной таксономии) — `reset()` на
	 * пустом массиве даёт `false`, и `str_contains( false, ... )` кидает TypeError
	 * при `strict_types=1`; поэтому пустой случай отсекается до `reset()`.
	 *
	 * @param array $args Query vars запроса терминов (`WP_Term_Query`).
	 */
	private static function isTaskNumberTaxonomyQuery( array $args ): bool {
		$tax = (array) ( $args['taxonomy'] ?? array() );
		if ( array() === $tax ) {
			return false;
		}

		$first = reset( $tax );

		return is_string( $first ) && str_contains( $first, '_task_number' );
	}

	/**
	 * Логирует создание терма в плагинной таксономии.
	 *
	 * @param int    $termId   ID созданного терма
	 * @param int    $ttId     ID term_taxonomy
	 * @param string $taxonomy Слаг таксономии
	 *
	 * @return void
	 */
	public function onTermCreated( int $termId, int $ttId, string $taxonomy ): void {
		$isTaskNumber = str_ends_with( $taxonomy, '_task_number' );

		if ( ! $isTaskNumber ) {
			$allTaxonomies = $this->taxonomies->readAll();
			$isPlugin      = false;
			foreach ( $allTaxonomies as $taxes ) {
				foreach ( $taxes as $dto ) {
					if ( $dto->slug === $taxonomy ) {
						$isPlugin = true;
						break 2;
					}
				}
			}
			if ( ! $isPlugin ) {
				return;
			}
		}

		$term = get_term( $termId, $taxonomy );
		if ( ! $term instanceof \WP_Term ) {
			return;
		}

		$taxObj   = get_taxonomy( $taxonomy );
		$taxLabel = $taxObj ? $taxObj->labels->singular_name : $taxonomy;

		$this->logEvents->dispatch(
			LogEvent::TermCreated,
			new EntityChangedEvent(
				get_current_user_id(),
				OperationType::Create,
				EntityType::Term,
				$termId,
				"{$taxLabel}→{$term->name}"
			)
		);
	}
}
