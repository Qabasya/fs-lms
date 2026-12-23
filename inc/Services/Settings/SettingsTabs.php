<?php

declare( strict_types=1 );

namespace Inc\Services\Settings;

use Inc\Enums\Access\Capability;
use Inc\Enums\Settings\DirectoryCard;
use Inc\Enums\Wp\Menu;
use Inc\Enums\Wp\PageRoutes;

final class SettingsTabs {
	private const MOVED = array(
		'tab-8' => array( 'roles', 'settings-8-roles.php' ),
		'tab-4' => array( 'email-templates', 'settings-4-email-templates.php' ),
		'tab-5' => array( 'consents', 'settings-5-consents.php' ),
		'tab-6' => array( 'import', 'settings-6-import.php' ),
		'tab-avatars' => array( 'avatars', 'settings-10-avatars.php' ),
		'tab-exams' => array( 'exams', 'settings-exams.php' ),
	);

	private const BASE = array(
		'tab-1'       => array( 'Предметы', 'settings-1-subjects-manager.php', 'Учебный процесс' ),
		'tab-3'       => array( 'Периоды', 'settings-3-periods.php', 'Учебный процесс' ),
		'tab-rooms'   => array( 'Кабинеты', 'settings-9-rooms.php', 'Учебный процесс' ),
		'tab-avatars' => array( 'Аватары', 'settings-10-avatars.php', 'Оформление' ),
		'tab-4'       => array( 'Шаблоны писем', 'settings-4-email-templates.php', 'Коммуникации' ),
		'tab-5'       => array( 'Согласия', 'settings-5-consents.php', 'Коммуникации' ),
		'tab-6'       => array( 'Импорт', 'settings-6-import.php', 'Система' ),
		'tab-exams'   => array( 'Экзамены', 'settings-exams.php', 'Учебный процесс' ),
		'tab-7'       => array( 'Конфигурация', 'settings-7-config.php', 'Система' ),
	);

	private ?array $tabs = null;

	/** @return array<string,array{title:string,path:string,data:array,group:string,manage?:array{card:string,readAction:string}}> */
	public function all(): array {
		if ( ! current_user_can( Capability::ManageLmsPlatform->value ) ) {
			return array();
		}
		if ( null !== $this->tabs ) {
			return $this->tabs;
		}

		$base = array();
		foreach ( self::BASE as $key => [ $title, $file, $group ] ) {
			$base[ $key ] = array( 'title' => $title, 'file' => '/components/tabs/settings-tabs/' . $file, 'group' => $group );
		}
		$this->tabs = array();
		foreach ( (array) apply_filters( 'fs_lms_settings_tabs', $base ) as $key => $tab ) {
			if ( ! is_string( $key ) || ! preg_match( '/^[a-z0-9_-]+$/D', $key ) || ! is_array( $tab ) ) {
				continue;
			}
			if ( 'tab-8' === $key && ! current_user_can( Capability::ManageLmsRoles->value ) ) {
				continue;
			}
			$title = $tab['title'] ?? null;
			$path  = $tab['path'] ?? null;
			$file  = $tab['file'] ?? null;
			if ( null === $path && is_string( $file ) && ! in_array( '..', explode( '/', str_replace( '\\', '/', $file ) ), true ) ) {
				$path = FS_LMS_PATH . 'templates/admin/' . ltrim( $file, '/\\' );
			}
			if ( ! is_string( $title ) || '' === trim( $title ) || ! is_string( $path ) || ! is_file( $path ) ) {
				continue;
			}
			$group = $tab['group'] ?? 'Дополнительно';
			$this->tabs[ $key ] = array(
				'title' => $title,
				'path'  => $path,
				'data'  => is_array( $tab['data'] ?? null ) ? $tab['data'] : array(),
				'group' => is_string( $group ) && '' !== trim( $group ) ? $group : 'Дополнительно',
			);
			$manage = $tab['manage'] ?? null;
			if ( is_array( $manage ) && 'Интеграции' === $group && ( $manage['path'] ?? null ) === $path
				&& is_string( $manage['card'] ?? null ) && preg_match( '/^[a-z0-9_-]+$/D', $manage['card'] )
				&& is_string( $manage['readAction'] ?? null ) && preg_match( '/^[a-z0-9_]+$/D', $manage['readAction'] ) ) {
				$this->tabs[ $key ]['manage'] = array( 'card' => $manage['card'], 'readAction' => $manage['readAction'] );
			}
		}
		return $this->tabs;
	}

	public function url( string $tab ): string {
		return (string) add_query_arg( array( 'page' => Menu::Settings->value, 'tab' => $tab ), admin_url( 'admin.php' ) );
	}

	/** @return list<DirectoryCard> */
	public function directoryCards(): array {
		$tabs = $this->all();
		return array_values( array_filter( DirectoryCard::cases(), static function ( DirectoryCard $card ) use ( $tabs ): bool {
			$key = $card->legacyTab();
			$path = $tabs[ $key ]['path'] ?? '';
			$expected = FS_LMS_PATH . 'templates/admin/components/tabs/settings-tabs/' . self::BASE[ $key ][1];
			return str_replace( '\\', '/', $path ) === str_replace( '\\', '/', $expected );
		} ) );
	}

	public function legacyDestination( string $tab, string $subjectView ): ?string {
		if ( 'tab-7' === $tab && $this->hasManageConfigSettings() ) {
			return $this->configUrl();
		}
		if ( $this->isMoved( $tab ) ) {
			return $this->movedUrl( $tab );
		}
		$module = $this->all()[ $tab ]['manage'] ?? null;
		if ( null !== $module ) {
			return $this->integrationUrl( $module['card'] );
		}
		$cards = $this->directoryCards();
		if ( array() === $cards ) {
			return null;
		}
		if ( 'tab-home-layout' === $tab ) {
			return $this->directoryUrl( $cards[0] );
		}
		foreach ( $cards as $card ) {
			if ( $card->legacyTab() === $tab ) {
				return $this->directoryUrl( $card, $subjectView );
			}
		}
		return null;
	}

	public function hasManageRoles(): bool {
		return $this->isMoved( 'tab-8' );
	}

	public function hasManageEmailTemplates(): bool {
		return $this->isMoved( 'tab-4' );
	}

	public function hasManageConsents(): bool {
		return $this->isMoved( 'tab-5' );
	}

	public function hasManageImport(): bool {
		return $this->isMoved( 'tab-6' );
	}

	public function hasManageAvatars(): bool {
		return $this->isMoved( 'tab-avatars' );
	}

	public function hasManageExamSettings(): bool {
		return $this->isMoved( 'tab-exams' );
	}

	public function hasManageRankingSettings(): bool {
		return $this->hasManageConfigSettings();
	}

	public function hasManageConfigSettings(): bool {
		$path = $this->all()['tab-7']['path'] ?? '';
		$expected = FS_LMS_PATH . 'templates/admin/components/tabs/settings-tabs/settings-7-config.php';
		return str_replace( '\\', '/', $path ) === str_replace( '\\', '/', $expected );
	}

	/**
	 * Enabled modules register their own deferred settings providers.
	 * Navigation never invokes these providers or reads their configuration.
	 *
	 * @return array<string,callable>
	 */
	public function integrationProviders(): array {
		if ( ! current_user_can( Capability::ManageLmsPlatform->value ) ) {
			return array();
		}
		return array_filter( (array) apply_filters( 'fs_lms_manage_integrations', array() ), static function ( $provider, $id ): bool {
			return is_string( $id ) && (bool) preg_match( '/^[a-z0-9_-]+$/D', $id ) && is_callable( $provider );
		}, ARRAY_FILTER_USE_BOTH );
	}

	public function hasLegacyConfigSections(): bool {
		return $this->hasManageConfigSettings() && false !== has_filter( 'fs_lms_config_sections' );
	}

	public function configUrl(): string {
		return (string) add_query_arg( array( 'zone' => 'manage', 'screen' => 'manage-settings', 'tab' => 'system' ), PageRoutes::UserProfile->url() ) . '#config';
	}

	public function consultationUrl(): string {
		return (string) add_query_arg( array( 'zone' => 'manage', 'screen' => 'manage-settings', 'tab' => 'appearance' ), PageRoutes::UserProfile->url() ) . '#consultation';
	}

	public function rankingUrl(): string {
		return (string) add_query_arg( array( 'zone' => 'manage', 'screen' => 'manage-settings', 'tab' => 'learning' ), PageRoutes::UserProfile->url() ) . '#ranking';
	}

	private function isMoved( string $tab ): bool {
		if ( ! isset( self::MOVED[ $tab ] ) ) {
			return false;
		}
		$path = $this->all()[ $tab ]['path'] ?? '';
		$expected = FS_LMS_PATH . 'templates/admin/components/tabs/settings-tabs/' . self::MOVED[ $tab ][1];
		return str_replace( '\\', '/', $path ) === str_replace( '\\', '/', $expected );
	}

	private function movedUrl( string $tab ): string {
		$card = self::MOVED[ $tab ][0];
		$category = match ( $card ) {
			'avatars' => 'appearance',
			'exams' => 'learning',
			'email-templates', 'consents' => 'communications',
			default => 'system',
		};
		return (string) add_query_arg( array( 'zone' => 'manage', 'screen' => 'manage-settings', 'tab' => $category ), PageRoutes::UserProfile->url() ) . '#' . $card;
	}

	private function integrationUrl( string $card ): string {
		return (string) add_query_arg( array( 'zone' => 'manage', 'screen' => 'manage-settings', 'tab' => 'integrations' ), PageRoutes::UserProfile->url() ) . '#' . $card;
	}

	private function directoryUrl( ?DirectoryCard $card = null, string $subjectView = 'active' ): string {
		$args = array( 'zone' => 'manage', 'screen' => 'manage-settings', 'tab' => 'learning' );
		if ( DirectoryCard::Subjects === $card && 'archived' === $subjectView ) {
			$args['subject_view'] = 'archived';
		}
		return (string) add_query_arg( $args, PageRoutes::UserProfile->url() ) . ( $card ? '#' . $card->value : '' );
	}

	/** @return list<array{label:string,title:string,href:string,screen?:string,tab?:string,readAction?:string}> */
	public function navigation(): array {
		$links = array();
		$directories = array_map( static fn( DirectoryCard $card ): string => $card->legacyTab(), $this->directoryCards() );
		$directoryAdded = false;
		foreach ( $this->all() as $key => $tab ) {
			if ( in_array( $key, $directories, true ) ) {
				if ( ! $directoryAdded ) {
					$links[] = array(
						'label' => 'Учебный процесс', 'title' => 'Справочники', 'screen' => 'manage-settings', 'tab' => 'directories',
						'href' => $this->directoryUrl(),
					);
					$directoryAdded = true;
				}
				continue;
			}
			if ( $this->isMoved( $key ) ) {
				$links[] = array( 'label' => $tab['group'], 'title' => $tab['title'], 'screen' => 'manage-settings', 'tab' => self::MOVED[ $key ][0], 'href' => $this->movedUrl( $key ) );
				continue;
			}
			if ( 'tab-7' === $key && $this->hasManageRankingSettings() ) {
				$links[] = array( 'label' => 'Учебный процесс', 'title' => 'Рейтинг', 'screen' => 'manage-settings', 'tab' => 'ranking',
					'href' => $this->rankingUrl() );
				$links[] = array( 'label' => 'Оформление', 'title' => 'Ссылка на консультацию', 'screen' => 'manage-settings', 'tab' => 'consultation', 'href' => $this->consultationUrl() );
				$links[] = array( 'label' => 'Система', 'title' => 'Конфигурация', 'screen' => 'manage-settings', 'tab' => 'config', 'href' => $this->configUrl() );
				if ( $this->hasLegacyConfigSections() ) {
					$links[] = array( 'label' => 'Интеграции', 'title' => 'Настройки модулей', 'href' => (string) add_query_arg( array( 'legacy_sections' => '1' ), $this->url( $key ) ) );
				}
				continue;
			}
			if ( isset( $tab['manage'] ) ) {
				$links[] = array(
					'label' => $tab['group'], 'title' => $tab['title'], 'screen' => 'manage-settings',
					'tab' => $tab['manage']['card'], 'href' => $this->integrationUrl( $tab['manage']['card'] ),
					'readAction' => $tab['manage']['readAction'],
				);
				continue;
			}
			$links[] = array( 'label' => $tab['group'], 'title' => $tab['title'], 'href' => $this->url( $key ) );
		}
		if ( current_user_can( Capability::ManageLmsPlatform->value ) ) {
			$links[] = array( 'label' => 'Учебный процесс', 'title' => 'Группы', 'screen' => 'manage-settings', 'tab' => 'groups',
				'href' => (string) add_query_arg( array( 'zone' => 'manage', 'screen' => 'manage-settings', 'tab' => 'learning' ), PageRoutes::UserProfile->url() ) . '#groups' );
		}
		if ( array() !== $this->integrationProviders() ) {
			$links[] = array(
				'label' => 'Интеграции', 'title' => 'Подключения', 'screen' => 'manage-settings', 'tab' => 'integration-fields',
				'href' => (string) add_query_arg( array( 'zone' => 'manage', 'screen' => 'manage-settings', 'tab' => 'integrations' ), PageRoutes::UserProfile->url() ) . '#integration-fields',
			);
		}
		return $links;
	}
}
