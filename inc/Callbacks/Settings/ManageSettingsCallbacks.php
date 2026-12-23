<?php

declare( strict_types=1 );

namespace Inc\Callbacks\Settings;

use Inc\Core\BaseController;
use Inc\Enums\Access\Capability;
use Inc\Enums\Settings\DirectoryCard;
use Inc\Enums\Wp\Nonce;
use Inc\Enums\Wp\AjaxHook;
use Inc\Services\Settings\SettingsTabs;
use Inc\Services\Settings\SettingsViewData;
use Inc\Services\Settings\StaffRolesView;
use Inc\Shared\SafeHtml;
use Inc\Shared\Traits\Authorizer;
use Inc\Shared\Traits\TemplateRenderer;
use Inc\Shared\Traits\Sanitizer;

final class ManageSettingsCallbacks extends BaseController {

	use Authorizer;
	use TemplateRenderer;
	use Sanitizer;

	public function __construct(
		private readonly SettingsTabs $tabs,
		private readonly SettingsViewData $viewData,
		private readonly StaffRolesView $staffRoles,
	) {
		parent::__construct();
	}

	public function ajaxGetManageRoles(): void {
		$this->authorizeAll( Nonce::ManageSettings, array( Capability::ManageLmsPlatform, Capability::ManageLmsRoles ) );
		if ( ! $this->tabs->hasManageRoles() ) {
			$this->error( 'Раздел ролей недоступен.' );
			return;
		}
		$this->success( $this->staffRoles->build() );
	}

	public function ajaxGetManageSettingsNavigation(): void {
		$this->authorize( Nonce::ManageSettings, Capability::ManageLmsPlatform );
		$this->success( array( 'links' => $this->tabs->navigation() ) );
	}

	public function ajaxGetManageExamSettings(): void {
		$this->authorize( Nonce::ManageSettings, Capability::ManageLmsPlatform );
		if ( ! $this->tabs->hasManageExamSettings() ) {
			$this->error( 'Настройки экзаменов недоступны.' );
			return;
		}
		$this->success( $this->viewData->examSettings() );
	}

	public function ajaxGetManageIntegrationSettings(): void {
		$this->authorize( Nonce::ManageSettings, Capability::ManageLmsPlatform );
		$sections = array();
		foreach ( $this->tabs->integrationProviders() as $id => $load ) {
			$section = $load();
			if ( ! is_array( $section ) || ! is_string( $section['title'] ?? null ) || ! is_array( $section['fields'] ?? null ) ) {
				continue;
			}
			$fields = array();
			foreach ( $section['fields'] as $field ) {
				if ( ! is_array( $field ) || ! is_string( $field['name'] ?? null ) || ! preg_match( '/^[a-z0-9_]+$/D', $field['name'] )
					|| ! in_array( $field['type'] ?? null, array( 'text', 'password' ), true ) ) {
					continue;
				}
				// Return only the declared UI fields; closed values are never sent.
				$row = array(
					'name' => $field['name'], 'type' => $field['type'], 'label' => (string) ( $field['label'] ?? '' ),
					'locked' => (bool) ( $field['locked'] ?? false ), 'constant' => (string) ( $field['constant'] ?? '' ),
				);
				$row += 'password' === $field['type']
					? array( 'configured' => (bool) ( $field['configured'] ?? false ) )
					: array( 'value' => (string) ( $field['value'] ?? '' ) );
				$fields[] = $row;
			}
			$sections[] = array(
				'id' => $id, 'title' => $section['title'], 'description' => (string) ( $section['description'] ?? '' ),
				'help' => isset( $section['help']['url'], $section['help']['text'] ) ? array(
					'url' => (string) $section['help']['url'], 'text' => (string) $section['help']['text'],
				) : null,
				'fields' => $fields,
				'edit' => $this->hasCapability( Capability::Admin ) ? ( $section['edit'] ?? null ) : null,
			);
		}
		$this->success( array( 'sections' => $sections ) );
	}

	public function ajaxGetManageConfigSettings(): void {
		$this->authorize( Nonce::ManageSettings, Capability::ManageLmsPlatform );
		if ( ! $this->tabs->hasManageConfigSettings() ) {
			$this->error( 'Конфигурация недоступна.' );
			return;
		}
		$this->success( $this->viewData->coreConfigSettings() );
	}

	public function ajaxGetManageConsultationSettings(): void {
		$this->authorize( Nonce::ManageSettings, Capability::ManageLmsPlatform );
		if ( ! $this->tabs->hasManageConfigSettings() ) {
			$this->error( 'Настройки консультации недоступны.' );
			return;
		}
		$this->success( $this->viewData->consultationSettings() );
	}

	public function ajaxGetManageRankingSettings(): void {
		$this->authorize( Nonce::ManageSettings, Capability::ManageLmsPlatform );
		if ( ! $this->tabs->hasManageRankingSettings() ) {
			$this->error( 'Настройки рейтинга недоступны.' );
			return;
		}
		$this->success( $this->viewData->rankingSettings() );
	}

	public function ajaxGetManageEmailTemplates(): void {
		$this->authorize( Nonce::ManageSettings, Capability::ManageLmsPlatform );
		if ( ! $this->tabs->hasManageEmailTemplates() ) {
			$this->error( 'Шаблоны писем недоступны.' );
			return;
		}
		$this->success( $this->viewData->emailRows() + array(
			'edit' => $this->hasCapability( Capability::Admin ) ? array(
				'nonce' => Nonce::Manager->create(),
				'actions' => array( 'save' => AjaxHook::SaveEmailTemplate->jsAction(), 'reset' => AjaxHook::ResetEmailTemplate->jsAction() ),
			) : null,
		) );
	}

	public function ajaxGetManageEmailPreview(): void {
		$this->authorize( Nonce::ManageSettings, Capability::ManageLmsPlatform );
		if ( ! $this->tabs->hasManageEmailTemplates() ) {
			$this->error( 'Шаблоны писем недоступны.' );
			return;
		}
		$examples = array(
			'{code}' => '123456', '{display_name}' => 'Пример пользователя', '{login}' => 'parent@example.test',
			'{password}' => 'пример-пароля', '{login_url}' => 'https://example.test/sign-in/',
			'{student_full_name}' => 'Пример Имя Ученика', '{parent_first_name}' => 'Имя', '{parent_middle_name}' => 'Отчество',
		);
		$this->success( array(
			'subject' => strtr( $this->sanitizeText( 'subject' ), $examples ),
			'html' => SafeHtml::post( strtr( $this->unslashRawString( 'body' ), $examples ) ),
		) );
	}

	public function ajaxGetManageConsents(): void {
		$this->authorize( Nonce::ManageSettings, Capability::ManageLmsPlatform );
		if ( ! $this->tabs->hasManageConsents() ) {
			$this->error( 'Раздел согласий недоступен.' );
			return;
		}
		$this->success( array(
			'rows' => $this->viewData->consentRows(),
			'edit' => $this->hasCapability( Capability::Admin ) ? array(
				'nonce' => Nonce::Manager->create(),
				'actions' => array( 'add' => AjaxHook::AddConsentDefinition->jsAction(), 'delete' => AjaxHook::DeleteConsentDefinition->jsAction(),
					'getVersion' => AjaxHook::LookupConsentByHash->jsAction() ),
			) : null,
		) );
	}

	public function ajaxGetManageImport(): void {
		$this->authorize( Nonce::ManageSettings, Capability::ManageLmsPlatform );
		if ( ! $this->tabs->hasManageImport() ) {
			$this->error( 'Раздел импорта недоступен.' );
			return;
		}
		$canImport = $this->hasCapability( Capability::Admin );
		$this->success( $this->viewData->importOptions( $canImport ) + array(
			'edit' => $canImport ? array(
				'nonce' => Nonce::Manager->create(),
				'actions' => array( 'run' => AjaxHook::ImportManageStudentsCsv->jsAction() ),
			) : null,
		) );
	}

	public function ajaxGetManageAvatars(): void {
		$this->authorize( Nonce::ManageSettings, Capability::ManageLmsPlatform );
		if ( ! $this->tabs->hasManageAvatars() ) {
			$this->error( 'Раздел аватаров недоступен.' );
			return;
		}
		$this->success( $this->viewData->avatarRows() + array(
			'canPick' => $this->hasCapability( Capability::UploadFiles ),
			'edit' => array( 'nonce' => Nonce::Avatar->create(), 'actions' => array( 'save' => AjaxHook::SaveAvatar->jsAction(), 'saveColor' => AjaxHook::SaveSubjectColor->jsAction() ) ),
		) );
	}

	public function ajaxGetManageDirectories(): void {
		$this->authorize( Nonce::ManageSettings, Capability::ManageLmsPlatform );
		$card = $this->sanitizeText( 'card' );
		$view = $this->hasParam( 'subject_view' ) ? $this->sanitizeText( 'subject_view' ) : 'active';
		$selected = DirectoryCard::tryFrom( $card );
		if ( ( $this->hasParam( 'card' ) && null === $selected ) || ! in_array( $view, array( 'active', 'archived' ), true ) ) {
			$this->error( 'Неизвестный справочник или представление.' );
			return;
		}

		$available = $this->tabs->directoryCards();
		if ( null !== $selected && ! in_array( $selected, $available, true ) ) {
			$this->error( 'Справочник недоступен.' );
			return;
		}

		$requested = null === $selected ? $available : array( $selected );
		if ( DirectoryCard::Subjects === $selected && $this->sanitizeBool( 'include_rooms' ) && in_array( DirectoryCard::Rooms, $available, true ) ) {
			$requested[] = DirectoryCard::Rooms;
		}
		$cards = $this->viewData->directories( $requested, $view );
		foreach ( $cards as $key => &$data ) {
			$data['legacyUrl'] = $this->tabs->url( DirectoryCard::from( $key )->legacyTab() );
			if ( DirectoryCard::Subjects->value === $key && $this->tabs->hasManageAvatars() ) {
				$data['avatarsUrl'] = $this->tabs->legacyDestination( 'tab-avatars', '' );
			}
			if ( DirectoryCard::Subjects->value === $key && 'archived' === $view ) {
				$data['legacyUrl'] = (string) add_query_arg( array( 'subject_view' => 'archived' ), $data['legacyUrl'] );
			}
		}
		unset( $data );
		$this->success( array( 'cards' => $cards ) );
	}

	public function ajaxGetRoomDirectory(): void {
		$this->authorize( Nonce::Room, Capability::ManageLmsPlatform );
		ob_start();
		try {
			$this->render( 'admin/components/tabs/settings-tabs/rooms-table', $this->viewData->roomRows() );
			$html = (string) ob_get_contents();
		} finally {
			ob_end_clean();
		}
		$this->success( array( 'html' => $html ) );
	}
}
