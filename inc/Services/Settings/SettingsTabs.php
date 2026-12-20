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

	/** @return array<string,array{title:string,path:string,data:array,group:string}> */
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
		if ( $this->isMoved( $tab ) ) {
			return $this->movedUrl( $tab );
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

	private function isMoved( string $tab ): bool {
		if ( ! isset( self::MOVED[ $tab ] ) ) {
			return false;
		}
		$path = $this->all()[ $tab ]['path'] ?? '';
		$expected = FS_LMS_PATH . 'templates/admin/components/tabs/settings-tabs/' . self::MOVED[ $tab ][1];
		return str_replace( '\\', '/', $path ) === str_replace( '\\', '/', $expected );
	}

	private function movedUrl( string $tab ): string {
		return (string) add_query_arg( array( 'zone' => 'manage', 'screen' => 'manage-settings', 'tab' => self::MOVED[ $tab ][0] ), PageRoutes::UserProfile->url() );
	}

	private function directoryUrl( ?DirectoryCard $card = null, string $subjectView = 'active' ): string {
		$args = array( 'zone' => 'manage', 'screen' => 'manage-settings', 'tab' => 'directories' );
		if ( DirectoryCard::Subjects === $card && 'archived' === $subjectView ) {
			$args['subject_view'] = 'archived';
		}
		return (string) add_query_arg( $args, PageRoutes::UserProfile->url() ) . ( $card ? '#' . $card->value : '' );
	}

	/** @return list<array{label:string,title:string,href:string,screen?:string}> */
	public function navigation(): array {
		$links = array();
		$directories = array_map( static fn( DirectoryCard $card ): string => $card->legacyTab(), $this->directoryCards() );
		$directoryAdded = false;
		foreach ( $this->all() as $key => $tab ) {
			if ( in_array( $key, $directories, true ) ) {
				if ( ! $directoryAdded ) {
					$links[] = array(
						'label' => 'Учебный процесс', 'title' => 'Справочники', 'screen' => 'manage-settings',
						'href' => $this->directoryUrl(),
					);
					$directoryAdded = true;
				}
				continue;
			}
			if ( $this->isMoved( $key ) ) {
				$links[] = array( 'label' => $tab['group'], 'title' => $tab['title'], 'screen' => 'manage-settings', 'href' => $this->movedUrl( $key ) );
				continue;
			}
			$links[] = array( 'label' => $tab['group'], 'title' => $tab['title'], 'href' => $this->url( $key ) );
		}
		return $links;
	}
}
