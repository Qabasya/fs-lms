<?php

declare( strict_types=1 );

namespace Inc\Controllers\System;

use Inc\Callbacks\System\AdminCallbacks;
use Inc\Contracts\ServiceInterface;
use Inc\Controllers\Builders\SubjectsMenuBuilder;
use Inc\Core\BaseController;
use Inc\Core\Container;
use Inc\Core\DeferredCallbacks;
use Inc\Enums\Access\Capability;
use Inc\Enums\Wp\Menu;
use Inc\Registrars\MenuRegistrar;
use Inc\Shared\Traits\TemplateRenderer;

/**
 * Class AdminController
 *
 * Главный контроллер административной панели плагина.
 *
 * @package Inc\Controllers
 * @implements ServiceInterface
 *
 * ### Основные обязанности класса:
 *
 * 1. **Регистрация административных меню** — создаёт иерархию пунктов меню
 *    в админ-панели WordPress (главное меню плагина, подменю, страницы предметов).
 *
 * 2. **Оркестрация компонентов регистрации** — координирует работу MenuRegistrar
 *    (непосредственная регистрация в WP) и SubjectsMenuBuilder (построение пунктов
 *    для каждого предмета).
 *
 * 3. **Управление дублирующимися пунктами меню** — удаляет автоматически созданные
 *    WordPress дубликаты для поддержания чистоты интерфейса.
 *
 * ### Архитектурная роль:
 *
 * Реализует паттерн Orchestrator (Оркестратор) — сам не занимается низкоуровневой
 * регистрацией, а делегирует специализированным компонентам:
 * - MenuRegistrar — регистрирует страницы в WordPress
 * - SubjectsMenuBuilder — строит структуру меню для предметов

 * ### Взаимодействие с другими компонентами:
 *
 * - **AdminCallbacks** — содержит методы-коллбеки для отрисовки страниц
 * - **SubjectsMenuBuilder** — строит конфигурации меню для каждого существующего предмета
 * - **MenuRegistrar** — выполняет фактическую регистрацию страниц в WordPress
 * - **Enums (Capability, MenuSlug, MenuTitle, PageTitle)** — централизованное хранение констант
 */
class AdminController extends BaseController implements ServiceInterface {

	use TemplateRenderer;

	public function __construct(
		private readonly Container $container,
		private readonly DeferredCallbacks $deferred,
	) {
		parent::__construct();
	}

	/** Register only hooks; the administrative menu is not needed by frontend or AJAX requests. */
	public function register(): void {
		add_action( 'admin_menu', array( $this, 'registerMenus' ) );
		$this->removeAutoSubMenuItems();
		$this->registerHttpsNotice();
	}

	public function registerMenus(): void {
		$pages = $this->buildMainPages();
		$subpages = $this->buildAllSubPages();
		// MenuManager registers synchronously when admin_menu is running.
		$this->container->get( MenuRegistrar::class )
			->addPages( $pages )
			->addSubPages( $subpages )
			->register();
	}

	// ============================ ФУНКЦИОНАЛ РЕГИСТРАТОРА ============================ //

	/**
	 * Строит конфигурацию главных страниц меню.
	 *
	 * Формирует базовую конфигурацию главного меню плагина "FS LMS"
	 * и объединяет её со страницами предметов, возвращёнными билдером.
	 *
	 * Структура каждой страницы соответствует параметрам функции WordPress add_menu_page():
	 * - page_title — заголовок страницы (<title>)
	 * - menu_title — текст пункта меню
	 * - capability — минимальная роль/права доступа
	 * - menu_slug — уникальный идентификатор (используется в PageRoutes)
	 * - callback — функция/метод для отрисовки содержимого
	 * - icon_url — иконка пункта меню (Dashicons)
	 * - position — позиция в меню (чем меньше число, тем выше)
	 *
	 * @return array<int, array{
	 *     page_title: string,
	 *     menu_title: string,
	 *     capability: string,
	 *     menu_slug: string,
	 *     callback: callable,
	 *     icon_url: string,
	 *     position: int
	 * }> Конфигурация главных страниц
	 */
	private function buildMainPages(): array {
		// Главная страница плагина Main
		$pages = array(
			array(
				'page_title' => Menu::Main->page_title(),
				'menu_title' => "FS LMS", // Прописано вручную название пункта в меню
				'capability' => Capability::ManageLmsPlatform->value,
				'menu_slug'  => Menu::Main->value,
				'callback'   => $this->deferred->callback( AdminCallbacks::class, Menu::Main->callback() ),
				'icon_url'   => 'dashicons-dashboard',
				'position'   => 4,
			),
		);

		// Добавляем страницы предметов из билдера
		return array_merge( $pages, $this->container->get( SubjectsMenuBuilder::class )->buildPages() );
	}

	/**
	 * Собирает все подстраницы из разных источников.
	 *
	 * Формирует три типа подстраниц:
	 * 1. Первая подстраница (дублирует главную — будет скрыта)
	 * 2. Страница настроек плагина
	 * 3. Скрытая страница управления типовыми условиями (не отображается в меню)
	 * 4. Подстраницы для каждого предмета (создаются билдером)
	 *
	 * @return array<int, array{
	 *     parent_slug: string,
	 *     page_title: string,
	 *     menu_title: string,
	 *     capability: string,
	 *     menu_slug: string,
	 *     callback: callable
	 * }> Конфигурация всех подстраниц
	 */
	private function buildAllSubPages(): array {
		$subpages = array();

		// Первая подстраница (дублирует главную, будет скрыта WordPress) Main
		// WordPress автоматически создаёт её, чтобы у родительского пункта был дочерний
		$subpages[] = array(
			'parent_slug' => Menu::Main->value,
			'page_title' => Menu::Main->page_title(),
			'menu_title' => Menu::Main->menu_title(),
			'capability'  => Capability::ManageLmsPlatform->value,
			'menu_slug'   => Menu::Main->value,
			'callback'    => $this->deferred->callback( AdminCallbacks::class, Menu::Main->callback() ),
		);

		// Страница настроек плагина Settings
		$subpages[] = array(
			'parent_slug' => Menu::Main->value,
			'page_title'  => Menu::Settings->page_title(),
			'menu_title'  => Menu::Settings->menu_title(),
			'capability'  => Capability::ManageLmsPlatform->value,
			'menu_slug'   => Menu::Settings->value,
			'callback'    => $this->deferred->callback( AdminCallbacks::class, Menu::Settings->callback() ),
		);

		// Скрытая страница управления типовыми условиями (не отображается в боковом меню) BoilerplateManager
		// parent_slug' => 'options.php' делает страницу доступной только по прямому PageRoutes
		// Право — как у самого раздела «Предметы» ({@see Capability::ManageSubjects}):
		// типовые условия ведёт методист, и ручки их сохранения
		// ({@see \Inc\Callbacks\Task\BoilerplateCallbacks}) проверяют то же право.
		$subpages[] = array(
			'parent_slug' => Menu::_Options->value,
			'page_title'  => Menu::BoilerplateManager->page_title(),
			'menu_title'  => Menu::BoilerplateManager->menu_title(),
			'capability'  => Capability::ManageSubjects->value,
			'menu_slug'   => Menu::BoilerplateManager->value,
			'callback'    => $this->deferred->callback( AdminCallbacks::class, Menu::BoilerplateManager->callback() ),
		);

		// Скрытая страница разового переноса заданий (легаси-импорт), недоступна из бокового меню
		$subpages[] = array(
			'parent_slug' => Menu::_Options->value,
			'page_title'  => Menu::LegacyTaskImport->page_title(),
			'menu_title'  => Menu::LegacyTaskImport->menu_title(),
			'capability'  => Capability::ManageLmsPlatform->value,
			'menu_slug'   => Menu::LegacyTaskImport->value,
			'callback'    => $this->deferred->callback( AdminCallbacks::class, Menu::LegacyTaskImport->callback() ),
		);

		// ===== НОВЫЕ СТРАНИЦЫ ДОБАВЛЯТЬ ЗДЕСЬ =====//
		// Группы Groups
		$subpages[] = array(
			'parent_slug' => Menu::Main->value,
			'page_title'  => Menu::Groups->page_title(),
			'menu_title'  => Menu::Groups->menu_title(),
			'capability'  => Capability::ManageLmsPlatform->value,
			'menu_slug'   => Menu::Groups->value,
			'callback'    => $this->deferred->callback( AdminCallbacks::class, Menu::Groups->callback() ),
		);

		// Список пользователей UserList
		$subpages[] = array(
			'parent_slug' => Menu::Main->value,
			'page_title'  => Menu::UserList->page_title(),
			'menu_title'  => Menu::UserList->menu_title(),
			'capability'  => Capability::ManageLmsPlatform->value,
			'menu_slug'   => Menu::UserList->value,
			'callback'    => $this->deferred->callback( AdminCallbacks::class, Menu::UserList->callback() ),
		);

		// Журналы Logs
		$subpages[] = array(
			'parent_slug' => Menu::Main->value,
			'page_title'  => Menu::Logs->page_title(),
			'menu_title'  => Menu::Logs->page_title(),
			'capability'  => Capability::ManageLmsPlatform->value,
			'menu_slug'   => Menu::Logs->value,
			'callback'    => $this->deferred->callback( AdminCallbacks::class, Menu::Logs->callback() ),
		);

		// Центр печати PrintCenter
		$subpages[] = array(
			'parent_slug' => Menu::Main->value,
			'page_title'  => Menu::PrintCenter->page_title(),
			'menu_title'  => Menu::PrintCenter->menu_title(),
			'capability'  => Capability::ManageLmsPlatform->value,
			'menu_slug'   => Menu::PrintCenter->value,
			'callback'    => $this->deferred->callback( AdminCallbacks::class, Menu::PrintCenter->callback() ),
		);

		// Добавляем подстраницы предметов (каждый предмет — отдельная подстраница)
		return array_merge( $subpages, $this->container->get( SubjectsMenuBuilder::class )->buildSubPages() );
	}

	// ====================== ВСПОМОГАТЕЛЬНЫЕ МЕТОДЫ ======================

	/**
	 * Удаляет автоматически созданные дублирующиеся пункты меню.
	 *
	 * Использует приоритет 999, чтобы гарантировать выполнение
	 * после создания всех пунктов меню (хуки с более низким приоритетом
	 * отработают раньше).
	 *
	 * @return void
	 */
	private function registerHttpsNotice(): void {
		add_action(
			'admin_init',
			function () {
				if ( ! is_ssl() && ! defined( 'WP_DEBUG' ) ) {
					add_action(
						'admin_notices',
						function (): void {
							$this->render( 'admin/components/admin-notice', array(
								'type'    => 'error',
								'message' => 'FS LMS: плагин работает без HTTPS. Это недопустимо при обработке персональных данных.',
							) );
						}
					);
				}
			}
		);
	}

	private function removeAutoSubMenuItems(): void {
		add_action(
			'admin_menu',
			function () {
				// Удаляем дублирующийся подпункт для страницы списка предметов
				remove_submenu_page(
					Menu::Subjects->value,
					Menu::Subjects->value
				);
			},
			999
		);
	}
}
