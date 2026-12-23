<?php

declare( strict_types=1 );

namespace Inc\Modules\AdSync\Controllers;

use Inc\Core\BaseController;
use Inc\Enums\Wp\Nonce;
use Inc\Modules\AdSync\Callbacks\AdSyncSettingsCallbacks;
use Inc\Modules\AdSync\Config\AdSyncConfig;
use Inc\Modules\AdSync\Repositories\AdOutboxRepository;
use Inc\Modules\AdSync\Repositories\AdSyncStateRepository;
use Inc\Shared\Traits\Sanitizer;

/**
 * Class AdSyncSettingsController
 *
 * Admin-настройки модуля AdSync: отдельная вкладка через
 * generic-хук ядра `fs_lms_config_sections` (ядро о модуле не знает), AJAX-сохранение,
 * регистрация в Dashboard через `fs_lms_dashboard_modules`,
 * и собственный admin-JS (модуль self-contained, не лезет в core-бандл).
 *
 * Секция в Конфигурации показывается только когда модуль включён.
 * Enable-тумблер живёт на Dashboard — здесь детальные настройки (адрес сервера в офисе,
 * направления, режим сверки), состояние доставки и действия над очередью.
 *
 * @package Inc\Modules\AdSync\Controllers
 */
class AdSyncSettingsController extends BaseController {

	use Sanitizer;

	/** Собственное имя AJAX-действия (вне core AjaxHook — изоляция). */
	public const SAVE_ACTION  = 'fs_lms_ad_sync_save';
	public const MANAGE_READ_ACTION = 'fs_lms_ad_sync_manage_settings';
	public const CHECK_ACTION = 'fs_lms_ad_sync_check';
	public const FLUSH_ACTION = 'fs_lms_ad_sync_flush';
	public const RETRY_ACTION = 'fs_lms_ad_sync_retry_dead';
	public const SYNC_ACTION = 'fs_lms_ad_sync_full_sync';

	public function __construct(
		private readonly AdSyncSettingsCallbacks    $callbacks,
		private readonly AdSyncConfig               $config,
		private readonly AdOutboxRepository         $outbox,
		private readonly AdSyncStateRepository      $state,
		private readonly AdSyncCronController       $cron,
	) {
		parent::__construct();
	}

	public function register(): void {
		add_action( 'wp_ajax_' . self::SAVE_ACTION, array( $this->callbacks, 'ajaxSaveSettings' ) );
		add_action( 'wp_ajax_' . self::MANAGE_READ_ACTION, array( $this->callbacks, 'ajaxManageSettings' ) );
		add_action( 'wp_ajax_' . self::CHECK_ACTION, array( $this->callbacks, 'ajaxCheckConnection' ) );
		add_action( 'wp_ajax_' . self::FLUSH_ACTION, array( $this->callbacks, 'ajaxDeliverNow' ) );
		add_action( 'wp_ajax_' . self::RETRY_ACTION, array( $this->callbacks, 'ajaxRetryDead' ) );
		add_action( 'wp_ajax_' . self::SYNC_ACTION, array( $this->callbacks, 'ajaxFullSync' ) );
		add_filter( 'fs_lms_settings_tabs', array( $this, 'registerSettingsTab' ) );
		add_action( 'fs_lms_adsync_settings', array( $this, 'renderSection' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueueAssets' ) );
		add_filter( 'fs_lms_dashboard_modules', array( $this, 'registerDashboardModule' ) );
		add_action( 'fs_lms_module_toggle_ad_sync', array( $this, 'onToggle' ) );
	}

	/**
	 * Рендерит секцию настроек AD. Вызывается из generic-хука ядра.
	 * Показывается только когда модуль включён — enable-тумблер на Dashboard.
	 *
	 * @param array $subjects Список предметов (из шаблона таба конфигурации).
	 */
	public function registerSettingsTab( array $tabs ): array {
		if ( $this->config->isEnabled() ) {
			$path = $this->path( 'inc/Modules/AdSync/templates/settings-tab.php' );
			$tabs['tab-adsync'] = array(
				'title' => 'AdSync', 'path' => $path, 'group' => 'Интеграции',
				'manage' => array( 'path' => $path, 'card' => 'adsync', 'readAction' => self::MANAGE_READ_ACTION ),
			);
		}
		return $tabs;
	}

	public function renderSection( array $subjects = array() ): void {
		if ( ! $this->config->isEnabled() ) {
			return;
		}

		$config      = $this->config;
		$counts      = $this->outbox->countByStatus();
		$state       = $this->state->get();
		$pausedUntil = $this->state->pausedUntil();
		require $this->path( 'inc/Modules/AdSync/templates/settings-section.php' );
	}

	/**
	 * @param array<int, array<string, mixed>> $modules
	 * @return array<int, array<string, mixed>>
	 */
	public function registerDashboardModule( array $modules ): array {
		$const_defined = defined( 'FS_LMS_AD_SYNC' );

		$modules[] = array(
			'id'           => 'ad_sync',
			'title'        => 'Синхронизация с доменом (AD)',
			'description'  => 'Создание учётных записей в Active Directory по заявкам. Сайт сам отправляет задания серверу в офисе (push). При отключении исчезает секция «Синхронизация с доменом» во вкладке «Интеграции» настроек.',
			'enabled'      => $this->config->isEnabled(),
			'const_locked' => $const_defined,
			'const_key'    => 'FS_LMS_AD_SYNC',
		);

		return $modules;
	}

	public function onToggle( bool $enabled ): void {
		$this->config->save( array( 'enabled' => $enabled ) );

		// Выключенный модуль не регистрирует обработчики — снимаем и события cron.
		if ( ! $enabled ) {
			$this->cron->unschedule();
		}
	}

	public function enqueueAssets( string $hook ): void {
		if ( 'fs_lms_settings' !== $this->sanitizeGetKey( 'page' ) ) {
			return;
		}

		// Выключенный модуль свой JS не грузит (секция настроек всё равно скрыта).
		if ( ! $this->config->isEnabled() ) {
			return;
		}

		$rel  = 'inc/Modules/AdSync/assets/admin.js';
		$path = $this->path( $rel );
		wp_enqueue_script(
			'fs-lms-ad-sync',
			$this->url( $rel ),
			array( 'jquery' ),
			file_exists( $path ) ? (string) filemtime( $path ) : $this->plugin_version,
			true
		);
		wp_localize_script( 'fs-lms-ad-sync', 'fsLmsAdSync', array(
			'ajaxurl' => admin_url( 'admin-ajax.php' ),
			'action'  => self::SAVE_ACTION,
			'actions' => array(
				'check' => self::CHECK_ACTION,
				'flush' => self::FLUSH_ACTION,
				'retry' => self::RETRY_ACTION,
				'sync' => self::SYNC_ACTION,
			),
			'nonce'   => Nonce::Config->create(),
		) );
	}
}
