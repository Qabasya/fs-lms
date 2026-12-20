<?php

declare( strict_types=1 );

namespace Inc\Callbacks\System;

use Inc\Controllers\Pages\BoilerplatePageController;
use Inc\Controllers\Task\LegacyTaskImportPageController;
use Inc\Core\BaseController;
use Inc\DTO\Settings\AcademicPeriodDTO;
use Inc\DTO\Log\LogPageQueryDTO;
use Inc\Enums\Log\LogChannel;
use Inc\Enums\Access\Capability;
use Inc\Enums\Access\UserRole;
use Inc\Enums\Course\WeekDay;
use Inc\Repositories\OptionsRepositories\AcademicPeriodRepository;
use Inc\Repositories\OptionsRepositories\SubjectRepository;
use Inc\Repositories\OptionsRepositories\UserRepository;
use Inc\Services\Enrollment\AcademicPeriodService;
use Inc\Repositories\WPDBRepositories\GroupsRepository;
use Inc\Repositories\WPDBRepositories\StudentRecordRepository;
use Inc\Repositories\WPDBRepositories\RoomRepository;
use Inc\Services\Log\Pages\LogPageRegistry;
use Inc\Services\Print\PrintCenterService;
use Inc\Enums\Print\PrintDocument;
use Inc\Enums\Print\PrintField;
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
	 * @param UserRepository            $users                     Репозиторий пользователей
	 * @param BoilerplatePageController $boilerplatePageController Контроллер страницы boilerplate
	 * @param AcademicPeriodService     $period_service            Сервис учебных периодов
	 * @param GroupsRepository          $groupsRepository          Репозиторий групп
	 * @param StudentRecordRepository   $studentRecordRepository   Репозиторий записей студентов
	 * @param LogPageRegistry           $logPages                  Реестр провайдеров вкладок «Журналы»
	 */
	public function __construct(
		private readonly SubjectRepository $subjects,
		private readonly AcademicPeriodRepository $periods,
		private readonly UserRepository $users,
		private readonly BoilerplatePageController $boilerplatePageController,
		private readonly AcademicPeriodService $period_service,
		private readonly GroupsRepository $groupsRepository,
		private readonly StudentRecordRepository $studentRecordRepository,
		private readonly LogPageRegistry $logPages,
		private readonly RoomRepository  $rooms,
		private readonly LegacyTaskImportPageController $legacyTaskImportPageController,
		private readonly PrintCenterService $printCenter,
		private readonly ExamGuestDirectoryService $examGuests,
		private readonly SettingsTabs $settingsTabs,
		private readonly SettingsViewData $settingsViewData,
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

	/**
	 * Форматирует расписание группы построчно с кабинетом каждого дня (Эпик 10):
	 * «Вторник 09:25 - 10:10 · Каб. 315». Порядок строк — как в `meetings`.
	 *
	 * @param array<int,mixed>  $meetings
	 * @param array<int,string> $roomNames id кабинета → название
	 */
	private function formatScheduleWithRooms( array $meetings, array $roomNames ): string {
		$lines = array();
		foreach ( $meetings as $mt ) {
			if ( ! is_array( $mt ) ) {
				continue;
			}
			$day = WeekDay::tryFrom( (string) ( $mt['day'] ?? '' ) );
			if ( null === $day ) {
				continue;
			}
			$start  = (string) ( $mt['start'] ?? '' );
			$end    = (string) ( $mt['end'] ?? '' );
			$time   = ( '' !== $start && '' !== $end ) ? " {$start} - {$end}" : '';
			$roomId = (int) ( $mt['room'] ?? 0 );
			$room   = $roomId && isset( $roomNames[ $roomId ] ) ? ' · ' . $roomNames[ $roomId ] : '';
			$lines[] = $day->fullLabel() . $time . $room;
		}
		return implode( "\n", $lines );
	}

	/**
	 * Страница групп
	 *
	 * @return void
	 */
	public function groupsPage(): void {
		$raw_periods    = $this->periods->readAll();
		$period_dtos    = array_map( fn( array $p ) => AcademicPeriodDTO::fromArray( $p ), $raw_periods );
		$sorted         = $this->period_service->getSortedPeriods( $period_dtos );
		$current_period = $sorted['current'];
		$other_periods  = $sorted['other'];

		$selected_period_id = $this->sanitizeGetKey( 'period_filter' );
		if ( '' === $selected_period_id ) {
			$selected_period_id = $current_period['id'] ?? '';
		}

		$filter_subject_key = $this->sanitizeGetKey( 'subject_key' );
		$filter_teacher_id  = $this->sanitizeGetInt( 'teacher_id' );
		$filter_room_id     = $this->sanitizeGetInt( 'room_id' );
		$filter_group_type = \Inc\Enums\Course\GroupType::tryFrom( $this->sanitizeGetKey( 'group_type' ) );

		$groups_filters = array_filter( array(
			'subject_key' => $filter_subject_key,
			'teacher_id'  => $filter_teacher_id > 0 ? $filter_teacher_id : '',
			'room_id'     => $filter_room_id > 0 ? $filter_room_id : '',
			'group_type'  => $filter_group_type?->value ?? '',
		) );

		$groups   = '' !== $selected_period_id
			? $this->groupsRepository->findByFilters( $selected_period_id, $filter_subject_key, $filter_teacher_id, $filter_room_id, $filter_group_type )
			: array();
		$subjects        = $this->subjects->readAll();    // карта имён для подписи существующих групп
		$active_subjects = $this->subjects->readActive(); // без архивных — для фильтра и скрытия групп
		$teachers        = $this->users->getByRole( \Inc\Enums\Access\UserRole::FSTeacher );

		// Группы архивных предметов не показываем в активном списке (предмет «в корзине» целиком).
		// Данные не удаляются — вернутся при разархивации предмета.
		$groups = array_filter(
			$groups,
			static fn( object $g ): bool => (int) ( $g->self_paced_course_id ?? 0 ) <= 0 && isset( $active_subjects[ $g->subject_key ] )
		);

		$teacher_map = array();
		foreach ( $teachers as $t ) {
			$teacher_map[ $t->id ] = $t->displayName;
		}

		// Карта «id кабинета → название» для колонки «Кабинет» (Эпик 9).
		$room_names = array();
		foreach ( $this->rooms->findAll() as $room ) {
			$room_names[ $room->id ] = $room->name;
		}

		$groups_view = array_map(
			fn( object $g ) => array(
				'id'           => (int) $g->id,
				'title'        => $g->name,
				'period_name'  => $raw_periods[ $g->academic_period_id ]['name'] ?? $g->academic_period_id,
				'subject_name' => $subjects[ $g->subject_key ]->name ?? $g->subject_key,
				'teacher_id'   => $g->teacher_id ? (int) $g->teacher_id : null,
				'teacher_name' => $g->teacher_id ? ( $teacher_map[ (int) $g->teacher_id ] ?? "#{$g->teacher_id}" ) : '—',
				'room_id'      => isset( $g->room_id ) && $g->room_id ? (int) $g->room_id : null,
				'room_name'    => isset( $g->room_id ) && $g->room_id ? ( $room_names[ (int) $g->room_id ] ?? '' ) : '',
				'schedule'     => $this->formatScheduleWithRooms( json_decode( $g->meetings ?? '[]', true ) ?: array(), $room_names ),
				'schedule_raw' => $g->meetings ?? '[]',
				'period_id'    => $g->academic_period_id,
				'subject_key'  => $g->subject_key,
				'access_mode'  => (string) ( $g->access_mode ?? 'scheduled' ),
				'is_shared'    => 1 === (int) ( $g->is_shared ?? 0 ),
				'broadcast_url' => (string) ( $g->broadcast_url ?? '' ),
				'active_count' => $this->studentRecordRepository->countActiveByGroup( (int) $g->id ),
			),
			$groups
		);

		$this->render(
			'admin/groups',
			array(
				'subjects'           => $active_subjects, // фильтр-дропдаун — без архивных
				'active_subjects'    => $active_subjects, // дропдаун создания группы — без архивных
				'academic_periods'   => $raw_periods,
				'current_period'     => $current_period,
				'other_periods'      => $other_periods,
				'selected_period_id' => $selected_period_id,
				'groups_filters'     => $groups_filters,
				'groups_view'        => $groups_view,
				'teachers'           => $teachers,
				'rooms'              => $this->rooms->findAll( true ),
			)
		);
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
		$documents = array_map(
			fn( PrintDocument $d ): array => array(
				'value'        => $d->value,
				'label'        => $d->label(),
				'button_label' => $d->buttonLabel(),
				'has_template' => $this->printCenter->hasTemplate( $d ),
				'needs_input'  => $d->needsInput(),
			),
			PrintDocument::cases()
		);

		$this->render(
			'admin/print-center',
			array(
				'documents'    => $documents,
				'field_groups' => PrintField::grouped(),
				'programs'     => $this->printCenter->programs(),
				'can_export'   => current_user_can( Capability::ExportPII->value ),
			)
		);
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
