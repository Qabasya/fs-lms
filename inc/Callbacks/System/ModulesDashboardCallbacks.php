<?php

declare( strict_types=1 );

namespace Inc\Callbacks\System;

use Inc\Core\BaseController;
use Inc\Controllers\System\ModulesDashboardController;
use Inc\Enums\Wp\Nonce;
use Inc\Enums\Access\Capability;
use Inc\Shared\Traits\Authorizer;
use Inc\Shared\Traits\Sanitizer;

/**
 * AJAX-обработчики страницы управления модулями (Dashboard).
 *
 * Переключение enabled-флага конкретного модуля делегируется самому модулю
 * через generic-хук `fs_lms_module_toggle_{id}`, чтобы ядро не знало о внутренностях модулей.
 */
class ModulesDashboardCallbacks extends BaseController {

	use Authorizer;
	use Sanitizer;

	public function __construct() {
		parent::__construct();
	}

	/** The same registry supplies WordPress and the SPA; omit any extension-private fields. */
	private function modules(): array {
		$modules = array();
		foreach ( (array) apply_filters( 'fs_lms_dashboard_modules', array() ) as $module ) {
			if ( ! is_array( $module ) || ! is_string( $module['id'] ?? null ) || ! preg_match( '/^[a-z0-9_-]+$/D', $module['id'] ) ) {
				continue;
			}
			$modules[ $module['id'] ] = array(
				'id'           => $module['id'],
				'title'        => (string) ( $module['title'] ?? '' ),
				'description'  => (string) ( $module['description'] ?? '' ),
				'enabled'      => (bool) ( $module['enabled'] ?? false ),
				'const_locked' => (bool) ( $module['const_locked'] ?? false ),
				'const_key'    => (string) ( $module['const_key'] ?? '' ),
			);
		}
		return $modules;
	}

	public function ajaxGetManageModules(): void {
		$this->authorize( Nonce::ManageSettings, Capability::ManageLmsPlatform );
		$this->success( array(
			'modules' => array_values( $this->modules() ),
			'edit'    => $this->hasCapability( Capability::Admin ) ? array(
				'nonce'   => Nonce::Config->create(),
				'actions' => array( 'toggle' => ModulesDashboardController::TOGGLE_ACTION ),
			) : null,
		) );
	}

	public function ajaxToggleModule(): void {
		$this->authorizeAll( Nonce::Config, array( Capability::ManageLmsPlatform, Capability::Admin ) );

		$module  = $this->requireKey( 'module' );
		$enabled = $this->sanitizeBool( 'enabled' );
		$entry   = $this->modules()[ $module ] ?? null;

		if ( null === $entry || $entry['const_locked'] ) {
			$this->error( 'Модуль недоступен для изменения.' );
			return;
		}

		// Модуль сам знает, как сохранить свой флаг.
		do_action( "fs_lms_module_toggle_{$module}", $enabled );
		$current = $this->modules()[ $module ] ?? null;
		if ( null === $current || $current['enabled'] !== $enabled ) {
			$this->error( 'Не удалось сохранить состояние модуля.' );
			return;
		}

		$this->success( array( 'enabled' => $current['enabled'] ) );
	}
}
