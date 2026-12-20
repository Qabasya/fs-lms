<?php

declare( strict_types=1 );

namespace Inc\Services\Profile;

use Inc\Enums\Access\Capability;
use Inc\Enums\Wp\AjaxHook;
use Inc\Enums\Wp\Menu;
use Inc\Enums\Wp\Nonce;
use Inc\Enums\Wp\PageRoutes;

final class ProfileNavigation {

	public function canManage( int $userId ): bool {
		return user_can( $userId, Capability::ManageLmsPlatform->value );
	}

	/** @return array<string,array{label:string,start:string,nav:array,screens?:array,settings?:array}> */
	public function zones( int $userId, array $screens, array $nav ): array {
		$zones = array();
		if ( array() !== $screens ) {
			$zones['learn'] = array( 'label' => 'Обучение', 'start' => $screens[0], 'nav' => $nav );
		}
		if ( ! $this->canManage( $userId ) ) {
			return $zones;
		}

		$links  = array();
		foreach ( Menu::platformRoutes() as $key => $menu ) {
			$internal = Menu::Settings === $menu;
			$links[] = array(
				'key'      => $key,
				'label'    => $menu->menu_title(),
				'external' => ! $internal,
				'href'     => $internal
					? (string) add_query_arg( array( 'zone' => 'manage', 'screen' => $key, 'tab' => 'directories' ), PageRoutes::UserProfile->url() )
					: (string) add_query_arg( array( 'page' => $menu->value ), admin_url( 'admin.php' ) ),
			);
		}
		$zones['manage'] = array(
			'label'    => 'Управление',
			'start'    => 'manage-home',
			'nav'      => $links,
			'screens'  => array( 'manage-home', 'manage-settings' ),
			'settings' => array(
				'nonce' => Nonce::ManageSettings->create(),
				'actions' => array(
					'getNavigation'  => AjaxHook::GetManageSettingsNavigation->jsAction(),
					'getDirectories' => AjaxHook::GetManageDirectories->jsAction(),
					'getRoles'       => AjaxHook::GetManageRoles->jsAction(),
					'getEmailTemplates' => AjaxHook::GetManageEmailTemplates->jsAction(),
					'getEmailPreview'   => AjaxHook::GetManageEmailPreview->jsAction(),
					'getConsents'       => AjaxHook::GetManageConsents->jsAction(),
					'getImport'         => AjaxHook::GetManageImport->jsAction(),
					'getAvatars'        => AjaxHook::GetManageAvatars->jsAction(),
				),
			),
		);
		return $zones;
	}
}
