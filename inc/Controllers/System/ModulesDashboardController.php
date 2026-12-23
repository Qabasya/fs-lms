<?php

declare( strict_types=1 );

namespace Inc\Controllers\System;

use Inc\Callbacks\System\ModulesDashboardCallbacks;
use Inc\Contracts\ServiceInterface;
use Inc\Core\BaseController;
use Inc\Enums\Wp\Nonce;
use Inc\Enums\Wp\AjaxHook;
use Inc\Enums\Wp\Menu;
use Inc\Enums\Wp\PageRoutes;
use Inc\Enums\Access\Capability;
use Inc\Shared\Traits\Sanitizer;

/**
 * Контроллер страницы управления модулями (Dashboard).
 * Регистрирует AJAX для переключения enabled-флагов.
 * Данные о модулях поставляют сами модули через фильтр `fs_lms_dashboard_modules`.
 */
class ModulesDashboardController extends BaseController implements ServiceInterface {

	use Sanitizer;

	public const TOGGLE_ACTION = 'fs_lms_toggle_module';

	public function __construct(
		private readonly ModulesDashboardCallbacks $callbacks,
	) {
		parent::__construct();
	}

	public function register(): void {
		add_action( AjaxHook::GetManageModules->action(), array( $this->callbacks, 'ajaxGetManageModules' ) );
		add_action( 'wp_ajax_' . self::TOGGLE_ACTION, array( $this->callbacks, 'ajaxToggleModule' ) );
		add_action( 'admin_init', array( $this, 'redirectMovedConsole' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueueAssets' ) );
	}

	public function redirectMovedConsole(): void {
		global $pagenow;
		if ( 'admin.php' !== $pagenow || wp_doing_ajax() || 'GET' !== ( $_SERVER['REQUEST_METHOD'] ?? '' )
			|| Menu::Main->value !== $this->sanitizeKey( 'page', 'GET' )
			|| ! current_user_can( Capability::ManageLmsPlatform->value )
			|| $this->hasParam( 'action', 'GET' ) || $this->hasParam( 'download', 'GET' ) || $this->hasParam( 'export', 'GET' ) ) {
			return;
		}
		$destination = add_query_arg( array( 'zone' => 'manage', 'screen' => 'manage-home' ), PageRoutes::UserProfile->url() );
		if ( wp_safe_redirect( $destination ) ) {
			exit;
		}
	}

	public function enqueueAssets( string $hook ): void {
		// Только на Dashboard (главная страница плагина)
		if ( 'toplevel_page_fs_lms' !== $hook ) {
			return;
		}

		wp_localize_script(
			'fs-lms-admin-script',
			'fsLmsModules',
			array(
				'ajaxurl' => admin_url( 'admin-ajax.php' ),
				'action'  => self::TOGGLE_ACTION,
				'nonce'   => Nonce::Config->create(),
			)
		);
	}
}
