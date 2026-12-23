<?php

declare( strict_types=1 );

namespace Inc\Callbacks\System;

use Inc\Controllers\Pages\BoilerplatePageController;
use Inc\Controllers\Task\LegacyTaskImportPageController;
use Inc\Core\BaseController;
use Inc\Services\Group\GroupAdminView;
use Inc\Services\Print\PrintCenterView;
use Inc\DTO\Log\LogPageQueryDTO;
use Inc\Enums\Log\LogChannel;
use Inc\Enums\Access\Capability;
use Inc\Repositories\OptionsRepositories\AcademicPeriodRepository;
use Inc\Repositories\OptionsRepositories\SubjectRepository;
use Inc\Services\Log\Pages\LogPageRegistry;
use Inc\Services\Log\Pages\AttentionLogPageProvider;
use Inc\Services\Exam\ExamGuestDirectoryService;
use Inc\Services\Settings\SettingsTabs;
use Inc\Services\Settings\SettingsViewData;
use Inc\Shared\Traits\Authorizer;
use Inc\Shared\Traits\Sanitizer;
use Inc\Shared\Traits\TemplateRenderer;

/**
 * Класс AdminCallbacks
 *
 * Обработчики (коллбеки) для административной панели WordPress.
 *
 * @package Inc\Callbacks
 *
 * ### Основные обязанности:
 *
 * 1. **Рендеринг Dashboard** — отображение главной страницы плагина (временная заглушка).
 * 2. **Рендеринг страницы настроек** — вывод интерфейса управления предметами.
 * 3. **Прокси для Boilerplate** — делегирование отображения страницы типовых условий.
 *
 * ### Архитектурная роль:
 *
 * Делегирует рендеринг страниц шаблонам, а бизнес-логику — контроллерам и репозиториям.
 *
 * @method void render(string $template, array $data = []) — метод трейта TemplateRenderer
 */
class AdminCallbacks extends BaseController {

	use Authorizer;
	use Sanitizer;
	use TemplateRenderer;

	/**
	 * Конструктор.
	 *
	 * @param SubjectRepository         $subjects                  Репозиторий предметов
	 * @param AcademicPeriodRepository  $periods                   Репозиторий учебных периодов
	 * @param BoilerplatePageController $boilerplatePageController Контроллер страницы boilerplate
	 * @param LogPageRegistry           $logPages                  Реестр провайдеров вкладок «Журналы»
	 */
	public function __construct(
		private readonly SubjectRepository $subjects,
		private readonly AcademicPeriodRepository $periods,
		private readonly BoilerplatePageController $boilerplatePageController,
		private readonly LogPageRegistry $logPages,
		private readonly LegacyTaskImportPageController $legacyTaskImportPageController,
		private readonly ExamGuestDirectoryService $examGuests,
		private readonly SettingsTabs $settingsTabs,
		private readonly SettingsViewData $settingsViewData,
		private readonly AttentionLogPageProvider $attentionLogs,
		private readonly GroupAdminView $groupAdminView,
		private readonly PrintCenterView $printCenterView,
	) {
		parent::__construct();
	}

	/**
	 * Главная страница Dashboard.
	 *
	 * @return void
	 */
	public function adminDashboard(): void {
		$this->render(
			'admin/dashboard',
			array(
				'modules' => apply_filters( 'fs_lms_dashboard_modules', array() ),
			)
		);
	}

	/**
	 * Страница настроек (управление предметами).
	 *
	 * @return void
	 */
	public function settingsPage(): void {
		$tabs = $this->settingsTabs->all();
		$activeTab = $this->sanitizeText( 'tab', 'GET' ) ?: 'tab-1';
		$selectedTab = $tabs[ $activeTab ] ?? null;

		$navigation = array();
		foreach ( $tabs as $key => $tab ) {
			$navigation[ $key ] = array( 'title' => $tab['title'], 'url' => $this->settingsTabs->url( $key ) );
		}

		$this->render( 'admin/settings', array(
			'active_tab'   => $activeTab,
			'tabs'         => $navigation,
			'selected_tab' => $selectedTab,
			'tab_data'     => null === $selectedTab ? array() : $this->settingsViewData->load( $activeTab, $this->sanitizeKey( 'subject_view', 'GET' ) ) + $selectedTab['data'],
		) );
	}

	public function groupsPage(): void {
		$this->render( 'admin/groups', $this->groupAdminView->data( array(
			'period_filter' => $this->sanitizeGetKey( 'period_filter' ),
			'subject_key' => $this->sanitizeGetKey( 'subject_key' ),
			'teacher_id' => $this->sanitizeGetInt( 'teacher_id' ),
			'room_id' => $this->sanitizeGetInt( 'room_id' ),
			'group_type' => $this->sanitizeGetKey( 'group_type' ),
		) ) );
	}

	/**
	 * Страница пользователей
	 *
	 * @return void
	 */
	public function userlistPage(): void {
		$this->render(
			'admin/userlist',
			array(
				'subjects'         => $this->subjects->readAll(),
				'academic_periods' => $this->periods->readAll(),
				'exam_guests'      => $this->examGuests,
			)
		);
	}

	/**
	 * Страница «Центр печати»: формы документов (с признаком загруженного
	 * шаблона) и справочник полей для подстановки.
	 *
	 * @return void
	 */
	public function printCenterPage(): void {
		$this->render( 'admin/print-center', $this->printCenterView->data() );
	}

	/**
	 * Страница журналов.
	 *
	 * Разбирает общий контекст запроса (вкладка, пагинация, сортировка, период,
	 * актор/физлицо) и отдаёт его провайдеру канала — данные конкретной вкладки
	 * собирает LogPageRegistry, а не эта страница.
	 *
	 * @return void
	 */
	public function logsPage(): void {
		$this->requireCap( Capability::Admin );

		$active_tab = $this->sanitizeGetKey( 'tab' ) ?: 'tab-0';
		$channel    = LogChannel::fromAdminTabId( $active_tab ); // null — вкладка неизвестна, данных нет
		$per_page   = 50;

		$orderby_raw = $this->sanitizeGetKey( 'orderby' );
		$orderby     = in_array( $orderby_raw, array( 'id', 'created_at' ), true ) ? $orderby_raw : 'id';
		$order       = 'asc' === $this->sanitizeGetKey( 'order' ) ? 'ASC' : 'DESC';

		$query = new LogPageQueryDTO(
			page:     max( 1, $this->sanitizeGetInt( 'paged' ) ),
			perPage:  $per_page,
			orderby:  $orderby,
			order:    $order,
			dateFrom: $this->sanitizeGetText( 'date_from' ),
			dateTo:   $this->sanitizeGetText( 'date_to' ),
			actorId:  $this->sanitizeGetInt( 'actor_id' ) ?: null,
			personId: $this->sanitizeGetInt( 'person_id' ) ?: null,
		);

		$data = array(
			'active_tab'  => $active_tab,
			'per_page'    => $per_page,
			'log_orderby' => $orderby,
			'log_order'   => strtolower( $order ),
		);

		if ( 'attention' === $active_tab && current_user_can( Capability::ManageLmsPlatform->value ) ) {
			$data['attention'] = $this->attentionLogs->data( $query );
		}
		$this->render( 'admin/logs', array_merge( $data, $this->logPages->data( $channel, $query ) ) );
	}


	/**
	 * Прокси-метод для страницы управления типовыми условиями (boilerplate).
	 *
	 * @return void
	 */
	public function boilerplatePage(): void {
		// displayPage() — самостоятельно определяет режим (список/редактор) по параметрам PageRoutes
		$this->boilerplatePageController->displayPage();
	}

	/**
	 * Прокси-метод для скрытой страницы разового переноса заданий (легаси-импорт).
	 *
	 * @return void
	 */
	public function legacyTaskImportPage(): void {
		$this->legacyTaskImportPageController->displayPage();
	}

}
