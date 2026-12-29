<?php

declare( strict_types=1 );

namespace Inc\Services\Profile;

use Inc\Enums\Access\Capability;
use Inc\Enums\Access\UserRole;
use Inc\Enums\Enrollment\UserDirectoryTab;
use Inc\Enums\Wp\AjaxHook;
use Inc\Enums\Wp\Menu;
use Inc\Enums\Wp\Nonce;
use Inc\Enums\Wp\PageRoutes;

final class ProfileNavigation {

	public function canManage( int $userId ): bool {
		return user_can( $userId, Capability::ManageLmsPlatform->value );
	}

	/** @return array<string,array{label:string,start:string,nav:array,screens?:array,settings?:array,logs?:array,users?:array}> */
	public function zones( int $userId, array $screens, array $nav ): array {
		$zones = array();
		$roles = (array) ( get_userdata( $userId )->roles ?? array() );
		$methodistOnly = $screens === array( 'ktp' ) && UserRole::hasMethodistRole( $roles ) && user_can( $userId, Capability::AuthorLmsCourses->value );
		if ( array() !== $screens && ! $methodistOnly ) {
			$label = match ( true ) {
				in_array( UserRole::FSTeacher->value, $roles, true ) || in_array( 'administrator', $roles, true ) => 'Преподаватель',
				$screens === array( 'ktp' ) => 'КТП и расписание',
				default => 'Обучение',
			};
			$zones['learn'] = array( 'label' => $label, 'start' => $screens[0], 'nav' => $nav, 'screens' => $screens );
		}
		if ( UserRole::hasMethodistRole( $roles ) && user_can( $userId, Capability::AuthorLmsCourses->value ) ) {
			$zones['methodist'] = array(
				'label'   => 'Методист',
				'start'   => 'course-builder',
				'screens' => array( 'course-builder' ),
				'nav'     => array( array( 'key' => 'course-builder', 'label' => 'Конструктор курсов' ) ),
			);
			if ( user_can( $userId, Capability::AssignGroupCourses->value ) ) {
				$zones['methodist']['screens'][] = 'ktp';
				$zones['methodist']['nav'][] = array( 'key' => 'ktp', 'label' => 'Программы групп' );
			}
		}
		if ( ! $this->canManage( $userId ) ) {
			return $zones;
		}

		$links  = array();
		$userTabs = UserDirectoryTab::forUser( $userId );
		$canReadUsers = in_array( true, array_column( $userTabs, 'native' ), true );
		$canReadLogs = user_can( $userId, Capability::Admin->value );
		foreach ( Menu::platformRoutes() as $key => $menu ) {
			if ( Menu::Groups === $menu ) {
				continue; // Группы находятся в настройках учебного процесса.
			}
			$internal = in_array( $menu, array( Menu::Main, Menu::Settings, Menu::PrintCenter ), true ) || ( Menu::Logs === $menu && $canReadLogs ) || ( Menu::UserList === $menu && $canReadUsers );
			$args = array( 'zone' => 'manage', 'screen' => $key );
			if ( Menu::Settings === $menu ) {
				$args['tab'] = 'learning';
			}
			$links[] = array(
				'key'      => $key,
				'label'    => $menu->menu_title(),
				'external' => ! $internal,
				'href'     => $internal
					? (string) add_query_arg( $args, PageRoutes::UserProfile->url() )
					: (string) add_query_arg( array( 'page' => $menu->value ), admin_url( 'admin.php' ) ),
			);
		}
		$zones['manage'] = array(
			'label'    => 'Администратор',
			'start'    => 'manage-home',
			'nav'      => $links,
			'screens'  => array( 'manage-home', 'manage-settings', 'manage-print' ),
			'groups' => array( 'nonce' => Nonce::ManageGroups->create(), 'actions' => array( 'getPanel' => AjaxHook::GetManageGroups->jsAction() ) ),
			'print' => array( 'nonce' => Nonce::ManagePrint->create(), 'actions' => array( 'getPanel' => AjaxHook::GetManagePrint->jsAction() ) ),
			'settings' => array(
				'nonce' => Nonce::ManageSettings->create(),
				'actions' => array(
					'getModules'     => AjaxHook::GetManageModules->jsAction(),
					'getNavigation'  => AjaxHook::GetManageSettingsNavigation->jsAction(),
					'getDirectories' => AjaxHook::GetManageDirectories->jsAction(),
					'getRoles'       => AjaxHook::GetManageRoles->jsAction(),
					'getEmailTemplates' => AjaxHook::GetManageEmailTemplates->jsAction(),
					'getEmailPreview'   => AjaxHook::GetManageEmailPreview->jsAction(),
					'getConsents'       => AjaxHook::GetManageConsents->jsAction(),
					'getImport'         => AjaxHook::GetManageImport->jsAction(),
					'getAvatars'        => AjaxHook::GetManageAvatars->jsAction(),
					'getExamSettings'   => AjaxHook::GetManageExamSettings->jsAction(),
					'getRankingSettings' => AjaxHook::GetManageRankingSettings->jsAction(),
					'getConfigSettings' => AjaxHook::GetManageConfigSettings->jsAction(),
					'getIntegrationSettings' => AjaxHook::GetManageIntegrationSettings->jsAction(),
					'getConsultationSettings' => AjaxHook::GetManageConsultationSettings->jsAction(),
				),
			),
		);
		if ( $canReadUsers ) {
			$zones['manage']['screens'][] = 'manage-users';
			$zones['manage']['users'] = array(
				'nonce' => Nonce::ManageUsers->create(),
				'actions' => array( 'getUsers' => AjaxHook::GetManageUsers->jsAction() ),
				'tabs' => $userTabs,
			);
			if ( user_can( $userId, Capability::ManageApplications->value ) ) {
				$zones['manage']['users']['leads'] = array( 'nonce' => Nonce::DeleteLeads->create(), 'actions' => array( 'deleteSelected' => AjaxHook::DeleteLeads->jsAction(), 'deleteRejected' => AjaxHook::DeleteRejectedLeads->jsAction() ) );
				$zones['manage']['users']['security'] = array( 'nonce' => Nonce::RevealPii->create(), 'actions' => array( 'unlockUser' => AjaxHook::UnlockUserLogin->jsAction() ) );
			}
		}
		if ( $canReadLogs ) {
			$zones['manage']['screens'][] = 'manage-logs';
			$zones['manage']['logs'] = array(
				'nonce' => Nonce::ManageLogs->create(),
				'actions' => array( 'getErrors' => AjaxHook::GetManageErrorLog->jsAction(), 'getLog' => AjaxHook::GetManageLog->jsAction() ),
				'security' => array(
					'nonce' => Nonce::Manager->create(),
					'actions' => array( 'unlockIp' => AjaxHook::UnlockLoginIp->jsAction() ),
				),
			);
			if ( user_can( $userId, Capability::ExportPII->value ) ) {
				$zones['manage']['logs']['archive'] = array(
					'nonce' => Nonce::Manager->create(),
					'actions' => array(
						'getStatus' => AjaxHook::GetLogArchiveStatus->jsAction(),
						'exportArchive' => AjaxHook::ExportLogArchive->jsAction(),
						'purgeArchive' => AjaxHook::PurgeLogArchive->jsAction(),
					),
				);
				$zones['manage']['logs']['export'] = array(
					'nonce' => Nonce::Manager->create(),
					'actions' => array( 'exportErrors' => AjaxHook::ExportErrorLog->jsAction(),
						'exportPii' => AjaxHook::ExportPiiLog->jsAction(),
						'exportExport' => AjaxHook::ExportExportLog->jsAction(),
						'exportDataChange' => AjaxHook::ExportDataChangeLog->jsAction(),
						'exportConsent' => AjaxHook::ExportConsentChangeLog->jsAction(),
						'exportEmail' => AjaxHook::ExportEmailLog->jsAction(),
						'exportEntityAudit' => AjaxHook::ExportEntityAuditLog->jsAction(),
						'exportEnrollment' => AjaxHook::ExportEnrollmentLog->jsAction(),
						'exportAuth' => AjaxHook::ExportAuthLog->jsAction() ),
				);
			}
		}
		return $zones;
	}
}
