<?php

declare( strict_types=1 );

namespace Inc\Modules\SmartCaptcha\Controllers;

use Inc\Core\BaseController;
use Inc\Enums\Access\Capability;
use Inc\Enums\Wp\Nonce;
use Inc\Modules\SmartCaptcha\Callbacks\SmartCaptchaSettingsCallbacks;
use Inc\Modules\SmartCaptcha\Config\SmartCaptchaConfig;
use Inc\Shared\Traits\Sanitizer;

/**
 * Class SmartCaptchaSettingsController
 *
 * Настройки модуля SmartCaptcha: секция Manage «Интеграции» через generic-хук ядра
 * `fs_lms_manage_integrations` (ядро о модуле не знает), регистрация в Dashboard
 * (`fs_lms_dashboard_modules`), тумблер вкл/выкл (`fs_lms_module_toggle_smart_captcha`)
 * и собственное AJAX-сохранение (без зависимости ядра от модуля).
 *
 * Секция в «Интеграции» показывается только когда модуль включён.
 *
 * @package Inc\Modules\SmartCaptcha\Controllers
 */
class SmartCaptchaSettingsController extends BaseController {

	use Sanitizer;

	/** Собственное имя AJAX-действия (вне core AjaxHook — изоляция). */
	public const SAVE_ACTION = 'fs_lms_smart_captcha_save';

	public function __construct(
		private readonly SmartCaptchaSettingsCallbacks $callbacks,
		private readonly SmartCaptchaConfig            $config,
	) {
		parent::__construct();
	}

	public function register(): void {
		add_action( 'wp_ajax_' . self::SAVE_ACTION, array( $this->callbacks, 'ajaxSaveSettings' ) );
		add_filter( 'fs_lms_manage_integrations', array( $this, 'registerManageIntegration' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueueAssets' ) );
		add_filter( 'fs_lms_dashboard_modules', array( $this, 'registerDashboardModule' ) );
		add_action( 'fs_lms_module_toggle_smart_captcha', array( $this, 'onToggle' ) );
	}

	/** Отложенная регистрация: значения читаются только при загрузке «Интеграции». */
	public function registerManageIntegration( array $providers ): array {
		if ( $this->config->isEnabled() ) {
			$providers['smart_captcha'] = $this->manageSettingsView( ... );
		}
		return $providers;
	}

	public function manageSettingsView(): array {
		return array(
			'title' => 'Yandex SmartCaptcha',
			'description' => 'Защита форм заявки и входа от ботов с помощью невидимой капчи.',
			'help' => array( 'url' => 'https://yandex.cloud/ru/docs/smartcaptcha/quickstart#create-captcha', 'text' => 'Создайте невидимую капчу для доменов сайта и сохраните клиентский и серверный ключи.' ),
			'fields' => array(
				array( 'name' => 'captcha_site_key', 'label' => 'Клиентский ключ', 'type' => 'text',
					'value' => $this->config->siteKey(), 'locked' => $this->config->siteKeyFromConstant(),
					'constant' => 'FS_LMS_CAPTCHA_SITE_KEY' ),
				array( 'name' => 'captcha_server_key', 'label' => 'Серверный ключ', 'type' => 'password',
					'configured' => '' !== $this->config->serverKey(), 'locked' => $this->config->serverKeyFromConstant(),
					'constant' => 'FS_LMS_CAPTCHA_SERVER_KEY' ),
			),
			'edit' => current_user_can( Capability::Admin->value ) ? array(
				'nonce' => Nonce::Config->create(), 'actions' => array( 'save' => self::SAVE_ACTION ),
			) : null,
		);
	}

	/**
	 * Рендерит секцию настроек SmartCaptcha. Вызывается из generic-хука ядра.
	 * Показывается только когда модуль включён.
	 *
	 * @param array $subjects Список предметов (из шаблона таба конфигурации; модулю не нужен).
	 */
	public function renderSection( array $subjects = array() ): void {
		if ( ! $this->config->isEnabled() ) {
			return;
		}

		$config = $this->config;
		require $this->path( 'inc/Modules/SmartCaptcha/templates/settings-section.php' );
	}

	/**
	 * @param array<int, array<string, mixed>> $modules
	 * @return array<int, array<string, mixed>>
	 */
	public function registerDashboardModule( array $modules ): array {
		$modules[] = array(
			'id'           => 'smart_captcha',
			'title'        => 'Yandex SmartCaptcha',
			'description'  => 'Защита формы заявки (/lms/apply) и формы входа (/sign-in/) невидимой капчей Yandex SmartCaptcha. При включении в «Интеграции» появляется секция с вводом ключей. Honeypot, rate-limit и OTP работают независимо от капчи.',
			'enabled'      => $this->config->isEnabled(),
			'const_locked' => defined( 'FS_LMS_SMART_CAPTCHA' ),
			'const_key'    => 'FS_LMS_SMART_CAPTCHA',
		);

		return $modules;
	}

	public function onToggle( bool $enabled ): void {
		$this->config->save( array( 'enabled' => $enabled ) );
	}

	public function enqueueAssets( string $hook ): void {
		if ( 'fs_lms_settings' !== $this->sanitizeGetKey( 'page' ) || false === has_filter( 'fs_lms_config_sections' ) ) {
			return;
		}

		// Выключенный модуль свой JS не грузит (секция настроек всё равно скрыта).
		if ( ! $this->config->isEnabled() ) {
			return;
		}

		$rel  = 'inc/Modules/SmartCaptcha/assets/admin.js';
		$path = $this->path( $rel );
		wp_enqueue_script(
			'fs-lms-smart-captcha',
			$this->url( $rel ),
			array( 'jquery' ),
			file_exists( $path ) ? (string) filemtime( $path ) : $this->plugin_version,
			true
		);
		wp_localize_script( 'fs-lms-smart-captcha', 'fsLmsSmartCaptcha', array(
			'ajaxurl' => admin_url( 'admin-ajax.php' ),
			'action'  => self::SAVE_ACTION,
			'nonce'   => Nonce::Config->create(),
		) );
	}
}
