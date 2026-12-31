<?php
/**
 * Маршруты и AJAX-обработчики настроек FS LMS.
 *
 * @package FS_LMS
 */

declare( strict_types=1 );

namespace Inc\Controllers\Settings;

use Inc\Controllers\System\AjaxController;

use Inc\Callbacks\Settings\AcademicPeriodCallbacks;
use Inc\Callbacks\Settings\ConsentSettingsCallbacks;
use Inc\Callbacks\Settings\EmailTemplateSettingsCallbacks;
use Inc\Callbacks\Settings\RolesSettingsCallbacks;
use Inc\Callbacks\Settings\ManageSettingsCallbacks;
use Inc\Enums\Access\Capability;
use Inc\Enums\Wp\AjaxHook;
use Inc\Enums\Wp\Menu;
use Inc\Services\Settings\RankingSettingsViewService;
use Inc\Services\Settings\SettingsTabs;
use Inc\Services\Settings\StaffRolesView;
use Inc\Shared\Traits\Sanitizer;

/**
 * Class SettingsController
 *
 * Контроллер для управления настройками плагина (email-шаблоны, согласия, учебные периоды).
 *
 * @package Inc\Controllers
 *
 * ### Основные обязанности:
 *
 * 1. **Регистрация AJAX-обработчиков** — подключение коллбеков для сохранения и сброса настроек.
 *
 * ### Архитектурная роль:
 *
 * Наследует AjaxController для регистрации AJAX-хуков.
 * Делегирует бизнес-логику специализированным коллбекам:
 * - EmailTemplateSettingsCallbacks — управление шаблонами email-писем
 * - ConsentSettingsCallbacks — управление определениями согласий
 * - AcademicPeriodCallbacks — управление учебными периодами (годами/семестрами)
 *
 * ### Группы настроек:
 *
 * - **Email шаблоны** — сохранение, сброс кастомных шаблонов
 * - **Согласия** — добавление, удаление определений, поиск по хешу
 * - **Учебные периоды** — сохранение, удаление периодов
 */
class SettingsController extends AjaxController {
	use Sanitizer;

	/**
	 * Конструктор контроллера.
	 *
	 * @param EmailTemplateSettingsCallbacks $emailTemplateCallbacks Коллбеки для шаблонов email
	 * @param ConsentSettingsCallbacks       $consentCallbacks       Коллбеки для согласий
	 * @param AcademicPeriodCallbacks        $academicPeriodCallbacks Коллбеки для учебных периодов
	 */
	public function __construct(
		private readonly EmailTemplateSettingsCallbacks $emailTemplateCallbacks,
		private readonly ConsentSettingsCallbacks $consentCallbacks,
		private readonly AcademicPeriodCallbacks $academicPeriodCallbacks,
		private readonly RolesSettingsCallbacks $rolesCallbacks,
		private readonly RankingSettingsViewService $rankingSettingsView,
		private readonly ManageSettingsCallbacks $manageSettingsCallbacks,
		private readonly SettingsTabs $settingsTabs,
		private readonly StaffRolesView $staffRoles,
		private readonly \Inc\Services\Exam\SubjectExamProfileService $examProfiles = new \Inc\Services\Exam\SubjectExamProfileService(),
	) {
		parent::__construct();
	}

	/**
	 * Регистрирует все компоненты контроллера.
	 *
	 * @return void
	 */
	public function register(): void {
		parent::register();
		add_action( 'admin_init', array( $this, 'redirectMovedSettings' ) );

		// Вкладка «Роли» видна только носителям Capability::ManageLmsRoles (administrator).
		add_filter(
			'fs_lms_settings_tabs',
			function ( array $tabs ): array {
				$tabs['tab-exams']['data']['examProfiles'] = $this->examProfiles;
				if ( current_user_can( Capability::ManageLmsRoles->value ) ) {
					$tabs['tab-8'] = array(
						'title' => 'Роли',
						'file'  => '/components/tabs/settings-tabs/settings-8-roles.php',
						'group' => 'Система',
						'data' => array( 'load_staff_roles' => $this->staffRoles->build( ... ) ),
					);
				}
				if ( current_user_can( Capability::ManageLmsPlatform->value ) ) {
					$tabs['tab-7']['data']['load_ranking_settings_view'] = $this->rankingSettingsView->build( ... );
					$tabs['tab-7']['data']['ranking_settings_url'] = $this->settingsTabs->rankingUrl();
					$tabs['tab-7']['data']['core_settings_url'] = $this->settingsTabs->configUrl();
					$tabs['tab-7']['data']['consultation_settings_url'] = $this->settingsTabs->consultationUrl();
				}
				return $tabs;
			}
		);
	}

	public function redirectMovedSettings(): void {
		global $pagenow;
		if ( 'admin.php' !== $pagenow || wp_doing_ajax() || 'GET' !== ( $_SERVER['REQUEST_METHOD'] ?? '' )
			|| Menu::Settings->value !== $this->sanitizeKey( 'page', 'GET' )
			|| $this->hasParam( 'action', 'GET' ) || $this->hasParam( 'download', 'GET' ) || $this->hasParam( 'export', 'GET' ) ) {
			return;
		}
		$tab = $this->sanitizeText( 'tab', 'GET' ) ?: 'tab-1';
		if ( 'tab-7' === $tab && '1' === $this->sanitizeKey( 'legacy_sections', 'GET' ) && $this->settingsTabs->hasLegacyConfigSections() ) {
			return;
		}
		$destination = $this->settingsTabs->legacyDestination( $tab, $this->sanitizeKey( 'subject_view', 'GET' ) );
		if ( null !== $destination && wp_safe_redirect( $destination ) ) {
			exit;
		}
	}

	/**
	 * Возвращает список AJAX-действий для регистрации.
	 *
	 * @return array
	 */
	protected function ajaxActions(): array {
		return array(
			array( AjaxHook::GetManageSettingsNavigation, $this->manageSettingsCallbacks ),
			array( AjaxHook::GetManageDirectories, $this->manageSettingsCallbacks ),
			array( AjaxHook::GetManageRoles, $this->manageSettingsCallbacks ),
			array( AjaxHook::GetManageEmailTemplates, $this->manageSettingsCallbacks ),
			array( AjaxHook::GetManageEmailPreview, $this->manageSettingsCallbacks ),
			array( AjaxHook::GetManageConsents, $this->manageSettingsCallbacks ),
			array( AjaxHook::GetManageImport, $this->manageSettingsCallbacks ),
			array( AjaxHook::GetManageAvatars, $this->manageSettingsCallbacks ),
			array( AjaxHook::GetManageExamSettings, $this->manageSettingsCallbacks ),
			array( AjaxHook::GetManageRankingSettings, $this->manageSettingsCallbacks ),
			array( AjaxHook::GetManageConfigSettings, $this->manageSettingsCallbacks ),
			array( AjaxHook::GetManageIntegrationSettings, $this->manageSettingsCallbacks ),
			array( AjaxHook::GetManageConsultationSettings, $this->manageSettingsCallbacks ),
			array( AjaxHook::SaveManageRoles, $this->rolesCallbacks ),
			array( AjaxHook::SaveStaffSubjects, $this->rolesCallbacks ),
			array( AjaxHook::GetRoomDirectory, $this->manageSettingsCallbacks ),
			// Сохранение кастомного шаблона email-письма
			array( AjaxHook::SaveEmailTemplate, $this->emailTemplateCallbacks ),
			// Сброс кастомного шаблона к значению по умолчанию
			array( AjaxHook::ResetEmailTemplate, $this->emailTemplateCallbacks ),
			// Поиск версии согласия по SHA-256 хешу
			array( AjaxHook::LookupConsentByHash, $this->consentCallbacks ),
			// Добавление нового определения согласия
			array( AjaxHook::AddConsentDefinition, $this->consentCallbacks ),
			// Удаление определения согласия
			array( AjaxHook::DeleteConsentDefinition, $this->consentCallbacks ),
			// Сохранение учебного периода (создание/обновление)
			array( AjaxHook::SaveAcademicPeriod, $this->academicPeriodCallbacks ),
			// Удаление учебного периода
			// Сохранение LMS-ролей пользователя
			array( AjaxHook::SaveUserRoles, $this->rolesCallbacks ),
		);
	}
}
