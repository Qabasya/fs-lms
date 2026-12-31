<?php

declare( strict_types=1 );

namespace Unit\Callbacks\Settings;

use Inc\Callbacks\Settings\ManageSettingsCallbacks;
use Inc\DTO\Course\RoomDTO;
use Inc\DTO\Subject\SubjectDTO;
use Inc\Enums\Access\Capability;
use Inc\Managers\Woo\WooCommerceManager;
use Inc\Managers\Wp\PostManager;
use Inc\Repositories\OptionsRepositories\AcademicPeriodRepository;
use Inc\Repositories\OptionsRepositories\ConsentDefinitionsRepository;
use Inc\Repositories\OptionsRepositories\EmailTemplatesRepository;
use Inc\Repositories\OptionsRepositories\SubjectRepository;
use Inc\Repositories\OptionsRepositories\UserRepository;
use Inc\Repositories\WPDBRepositories\GroupsRepository;
use Inc\Repositories\WPDBRepositories\RoomRepository;
use Inc\Services\Exam\ExamLaunchChecklist;
use Inc\Services\Exam\SubjectExamProfileService;
use Inc\Services\Settings\RankingSettingsViewService;
use Inc\Services\Settings\SettingsTabs;
use Inc\Services\Settings\SettingsViewData;
use Inc\Services\Settings\StaffRolesView;
use Inc\Services\Shared\AvatarService;
use Inc\Services\Shared\PluginConfig;
use PHPUnit\Framework\TestCase;

final class ManageSettingsCallbacksTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		fs_test_reset_ajax();
		if ( ! defined( 'FS_LMS_PATH' ) ) {
			define( 'FS_LMS_PATH', dirname( __DIR__, 4 ) . '/' );
		}
	}

	protected function tearDown(): void {
		unset( $GLOBALS['_fs_test_filter_returns']['fs_lms_settings_tabs'], $GLOBALS['_fs_test_can_callback'], $GLOBALS['_fs_test_has_filter']['fs_lms_config_sections'], $GLOBALS['_fs_test_filter_returns']['fs_lms_manage_integrations'] );
		fs_test_reset_ajax();
		parent::tearDown();
	}

	public function test_navigation_checks_capability_and_nonce_before_returning_links(): void {
		$callback = $this->callbacks();
		$GLOBALS['_fs_test_can_callback'] = static fn( string $cap ): bool => Capability::ManageLmsRoles->value === $cap;
		self::assertFalse( fs_test_capture_json( $callback->ajaxGetManageSettingsNavigation( ... ) )->success );

		$GLOBALS['_fs_test_can_callback'] = static fn( string $cap ): bool => Capability::ManageLmsPlatform->value === $cap;
		$GLOBALS['_fs_test_nonce_ok'] = false;
		self::assertFalse( fs_test_capture_json( $callback->ajaxGetManageSettingsNavigation( ... ) )->success );
		$GLOBALS['_fs_test_nonce_ok'] = true;
		$links = fs_test_capture_json( $callback->ajaxGetManageSettingsNavigation( ... ) )->payload['links'];
		self::assertCount( 10, $links );
		self::assertNotContains( 'theme', array_column( $links, 'tab' ) );
		self::assertSame( array( 'label', 'title', 'screen', 'tab', 'href' ), array_keys( $links[0] ) );
		self::assertSame( 'directories', $links[0]['tab'] );
		self::assertStringContainsString( 'tab=learning', $links[0]['href'] );
	}

	public function test_registered_tabs_keep_module_data_and_filter_out_invalid_or_hidden_entries(): void {
		$GLOBALS['_fs_test_can_callback'] = static fn( string $cap ): bool => Capability::ManageLmsPlatform->value === $cap;
		$moduleData = array( 'load' => static fn() => throw new \RuntimeException( 'Навигация не вызывает загрузчик' ) );
		$GLOBALS['_fs_test_filter_returns']['fs_lms_settings_tabs'] = array(
			'module' => array( 'title' => 'Модуль', 'path' => __FILE__, 'data' => $moduleData ),
			'tab-8' => array( 'title' => 'Роли', 'path' => __FILE__ ),
			'bad' => array( 'title' => 'Путь', 'file' => '../profile.php' ),
		);
		$tabs = new SettingsTabs();
		self::assertSame( array( 'module' ), array_keys( $tabs->all() ) );
		self::assertSame( $moduleData, $tabs->all()['module']['data'] );
		self::assertSame( 'Дополнительно', $tabs->navigation()[0]['label'] );
	}

	public function test_room_refresh_uses_meeting_rooms_and_preserves_group_tooltips(): void {
		$groups = $this->createMock( GroupsRepository::class );
		$groups->expects( self::once() )->method( 'findAll' )->willReturn( array(
			(object) array( 'name' => 'Группа А', 'room_id' => 99, 'meetings' => '[{"day":"mon","start":"10:00","end":"11:00","room":7},{"day":"wed","start":"12:00","end":"13:00","room":8},{"day":"fri","room":"7x"}]' ),
			(object) array( 'name' => 'Служебная', 'self_paced_course_id' => 12, 'meetings' => '[{"day":"mon","room":7}]' ),
		) );
		$rooms = $this->createMock( RoomRepository::class );
		$rooms->expects( self::once() )->method( 'findAll' )->willReturn( array( new RoomDTO( 7, 'Первый', 10, array(), true ) ) );
		$callback = $this->callbacks( $this->view( $groups, $rooms ) );
		$html = fs_test_capture_json( $callback->ajaxGetRoomDirectory( ... ) )->payload['html'];
		self::assertStringContainsString( 'data-tooltip="Пн 10:00-11:00"', $html );
		self::assertStringContainsString( 'Группа А', $html );
		self::assertStringNotContainsString( '12:00', $html );
		self::assertStringNotContainsString( 'Служебная', $html );
		self::assertStringNotContainsString( 'Пт', $html );
	}

	public function test_email_tab_loads_only_templates(): void {
		$email = $this->createMock( EmailTemplatesRepository::class );
		$email->expects( self::once() )->method( 'readAll' )->willReturn( array() );
		$view = $this->view( email: $email )->load( 'tab-4' );
		self::assertSame( array(), $view['saved_templates'] );
		self::assertSame( array( 'otp_code', 'welcome_with_credentials' ), array_keys( $view['email_types'] ) );
		self::assertStringContainsString( '{code}', $view['email_types']['otp_code']['default_body'] );
	}

	public function test_subject_archive_only_counts_visible_rows_and_skips_missing_bank(): void {
		$subjects = $this->createStub( SubjectRepository::class );
		$subjects->method( 'readAll' )->willReturn( array(
			new SubjectDTO( 'active', 'Активный' ),
			new SubjectDTO( 'archived', 'Архив', archived: true, hasBank: false ),
		) );
		$groups = $this->createMock( GroupsRepository::class );
		$groups->expects( self::once() )->method( 'countForSubjectKeys' )->with( array( 'archived' ) )->willReturn( array( 'archived' => 3 ) );
		$groups->expects( self::never() )->method( 'findAll' );
		$posts = $this->createMock( PostManager::class );
		$posts->expects( self::never() )->method( 'countByStatuses' );
		$view = $this->view( $groups, subjects: $subjects, posts: $posts )->load( 'tab-1', 'archived' );
		self::assertSame( array( 'archived' => array( 'groups' => 3, 'tasks' => null, 'articles' => null ) ), $view['subject_counts'] );
		self::assertCount( 2, $view['subjects'] );
	}

	public function test_combined_directories_share_one_group_read_and_filter_write_access(): void {
		$GLOBALS['_fs_test_can_callback'] = static fn( string $cap ): bool => Capability::ManageLmsPlatform->value === $cap;
		$subjects = $this->createStub( SubjectRepository::class );
		$subjects->method( 'readAll' )->willReturn( array(
			'inf' => new SubjectDTO( 'inf', 'Информатика', hasBank: false ),
			'arc' => new SubjectDTO( 'arc', 'Архив', archived: true ),
		) );
		$rooms = $this->createStub( RoomRepository::class );
		$rooms->method( 'findAll' )->willReturn( array( new RoomDTO( 7, 'Первый', 10, array( 'inf' ), true ) ) );
		$periods = $this->createStub( AcademicPeriodRepository::class );
		$periods->method( 'readAll' )->willReturn( array( array( 'id' => 'p1', 'name' => 'Зима', 'holidays' => array( '2027-01-02' ) ) ) );
		$groups = $this->createMock( GroupsRepository::class );
		$groups->expects( self::once() )->method( 'findAll' )->willReturn( array(
			(object) array( 'name' => 'Общая', 'academic_period_id' => 'p1', 'meetings' => '[{"day":"mon","start":"10:00","end":"11:00","room":7}]' ),
			(object) array( 'name' => 'Служебная', 'academic_period_id' => 'p1', 'self_paced_course_id' => 12 ),
		) );
		$groups->expects( self::once() )->method( 'countForSubjectKeys' )->with( array( 'inf' ) )->willReturn( array( 'inf' => 2 ) );
		$callback = $this->callbacks( $this->view( $groups, $rooms, subjects: $subjects, periods: $periods ) );
		$cards = fs_test_capture_json( $callback->ajaxGetManageDirectories( ... ) )->payload['cards'];

		self::assertSame( array( 'subjects', 'periods', 'rooms' ), array_keys( $cards ) );
		self::assertSame( 1, $cards['subjects']['archived'] );
		self::assertSame( 2, $cards['subjects']['rows'][0]['groups'] );
		self::assertSame( 1, $cards['periods']['rows'][0]['groups'] );
		self::assertSame( array( '2027-01-02' ), $cards['periods']['rows'][0]['holidays'] );
		self::assertSame( 'Пн 10:00-11:00', $cards['rooms']['rows'][0]['groups'][0]['schedule'] );
		self::assertNull( $cards['subjects']['edit'] );
		self::assertArrayNotHasKey( 'appearance', $cards['subjects'] );
		self::assertStringContainsString( 'tab=appearance#avatars', $cards['subjects']['avatarsUrl'] );
		self::assertNull( $cards['periods']['edit'] );
		self::assertSame( 'save_room', $cards['rooms']['edit']['actions']['save'] );
	}

	public function test_appearance_returns_subjects_with_colors_and_archived_subjects(): void {
		$GLOBALS['_fs_test_can_callback'] = static fn( string $cap ): bool => Capability::ManageLmsPlatform->value === $cap;
		$subjects = $this->createStub( SubjectRepository::class );
		$subjects->method( 'readAll' )->willReturn( array(
			'inf' => new SubjectDTO( 'inf', 'Информатика', color: 'blue-6' ),
			'arc' => new SubjectDTO( 'arc', 'Архив', archived: true ),
		) );
		$groups = $this->createStub( GroupsRepository::class );
		$groups->method( 'findAll' )->willReturn( array() );
		$result = fs_test_capture_json( $this->callbacks( $this->view( $groups, subjects: $subjects ) )->ajaxGetManageAvatars( ... ) )->payload;
		self::assertFalse( $result['canPick'] );
		self::assertSame( 'save_subject_color', $result['edit']['actions']['saveColor'] );
		self::assertSame( 'save_avatar', $result['edit']['actions']['save'] );
		self::assertSame( 'blue-6', $result['subjects'][0]['color'] );
		self::assertTrue( $result['subjects'][1]['archived'] );
		self::assertArrayHasKey( 'blue', $result['families'] );
		$GLOBALS['_fs_test_can_callback'] = static fn( string $cap ): bool => Capability::ManageSubjects->value === $cap;
		self::assertFalse( fs_test_capture_json( $this->callbacks()->ajaxGetManageAvatars( ... ) )->success );
	}

	public function test_directories_reject_unknown_keys_and_require_permission(): void {
		$callback = $this->callbacks();
		$_POST = array( 'card' => 'unregistered' );
		self::assertFalse( fs_test_capture_json( $callback->ajaxGetManageDirectories( ... ) )->success );
		$GLOBALS['_fs_test_can_callback'] = static fn( string $cap ): bool => Capability::ManageSubjects->value === $cap;
		$_POST = array( 'card' => 'subjects' );
		self::assertFalse( fs_test_capture_json( $callback->ajaxGetManageDirectories( ... ) )->success );
	}

	public function test_legacy_directories_and_removed_home_layout_redirect_without_loading_data(): void {
		$tabs = new SettingsTabs();
		self::assertStringContainsString( 'tab=learning&subject_view=archived#subjects', $tabs->legacyDestination( 'tab-1', 'archived' ) );
		self::assertStringContainsString( 'tab=learning#rooms', $tabs->legacyDestination( 'tab-rooms', 'archived' ) );
		self::assertStringContainsString( 'tab=learning#subjects', $tabs->legacyDestination( 'tab-home-layout', '' ) );
		self::assertArrayNotHasKey( 'tab-home-layout', $tabs->all() );
		self::assertStringContainsString( 'tab=appearance#avatars', $tabs->legacyDestination( 'tab-avatars', '' ) );
		self::assertStringContainsString( 'tab=communications#email-templates', $tabs->legacyDestination( 'tab-4', '' ) );
		self::assertStringContainsString( 'tab=communications#consents', $tabs->legacyDestination( 'tab-5', '' ) );
		self::assertStringContainsString( 'tab=system#import', $tabs->legacyDestination( 'tab-6', '' ) );
		self::assertNull( $tabs->legacyDestination( 'unknown', '' ) );
		$GLOBALS['_fs_test_can_callback'] = static fn( string $cap ): bool => Capability::ManageSubjects->value === $cap;
		self::assertNull( $tabs->legacyDestination( 'tab-1', '' ) );
	}

	public function test_roles_require_both_permissions_before_reading_staff(): void {
		$users = $this->createMock( UserRepository::class );
		$users->expects( self::once() )->method( 'staffWithAssignableRoles' )->willReturn( array(
			(object) array( 'ID' => 3, 'display_name' => 'Admin', 'user_email' => 'admin@example.test', 'roles' => array( 'administrator' ) ),
			(object) array( 'ID' => 4, 'display_name' => 'Staff', 'user_email' => 'staff@example.test', 'roles' => array( 'lms_teacher', 'lms_methodist', 'subscriber' ) ),
		) );
		$GLOBALS['_fs_test_filter_returns']['fs_lms_settings_tabs'] = array(
			'tab-8' => array( 'title' => 'Роли', 'file' => '/components/tabs/settings-tabs/settings-8-roles.php', 'group' => 'Система' ),
		);
		$callback = $this->callbacks( users: $users );
		foreach ( [ Capability::ManageLmsPlatform, Capability::ManageLmsRoles ] as $missing ) {
			$GLOBALS['_fs_test_can_callback'] = static fn( string $cap ): bool => $cap !== $missing->value;
			self::assertFalse( fs_test_capture_json( $callback->ajaxGetManageRoles( ... ) )->success );
		}
		unset( $GLOBALS['_fs_test_can_callback'] );
		$result = fs_test_capture_json( $callback->ajaxGetManageRoles( ... ) )->payload;
		self::assertTrue( $result['rows'][0]['locked'] );
		self::assertSame( array_keys( $result['assignable'] ), $result['rows'][0]['roles'] );
		self::assertSame( array( 'lms_teacher', 'lms_methodist' ), $result['rows'][1]['roles'] );
		self::assertSame( 'save_manage_roles', $result['edit']['actions']['save'] );
		self::assertStringContainsString( 'tab=system#roles', ( new SettingsTabs() )->legacyDestination( 'tab-8', '' ) );
	}

	public function test_consents_preserve_revisions_and_keep_mutation_actions_admin_only(): void {
		$definitions = $this->createStub( ConsentDefinitionsRepository::class );
		$definitions->method( 'readAll' )->willReturn( array( 'required' => array( 'page_id' => 17, 'name' => 'Согласие' ) ) );
		$posts = $this->createMock( PostManager::class );
		$page = new \WP_Post( array( 'ID' => 17, 'post_status' => 'publish', 'post_content' => 'Текущая версия', 'post_modified' => '2025-07-01' ) );
		$posts->expects( self::once() )->method( 'get' )->with( 17 )->willReturn( $page );
		$posts->expects( self::once() )->method( 'revisions' )->with( 17 )->willReturn( array(
			(object) array( 'post_content' => 'Предыдущая версия', 'post_date' => '2025-06-01' ),
			(object) array( 'post_content' => '', 'post_date' => '2025-05-01' ),
		) );
		$GLOBALS['_fs_test_can_callback'] = static fn( string $cap ): bool => Capability::ManageLmsPlatform->value === $cap;
		$callback = $this->callbacks( $this->view( posts: $posts, definitions: $definitions ) );
		$result = fs_test_capture_json( $callback->ajaxGetManageConsents( ... ) )->payload;
		self::assertNull( $result['edit'] );
		$row = $result['rows'][0];
		self::assertTrue( $row['published'] );
		self::assertSame( array( true, false ), array_column( $row['versions'], 'current' ) );
		self::assertSame( $row['current'], $row['versions'][0] );
		self::assertStringContainsString( '/lms/consent/required/', $row['versions'][1]['href'] );
	}

	public function test_import_tab_does_not_read_subjects_and_periods_without_admin_permission(): void {
		$subjects = $this->createMock( SubjectRepository::class );
		$subjects->expects( self::never() )->method( 'readAll' );
		$periods = $this->createMock( AcademicPeriodRepository::class );
		$periods->expects( self::never() )->method( 'readAll' );
		$GLOBALS['_fs_test_can_callback'] = static fn( string $cap ): bool => Capability::ManageLmsPlatform->value === $cap;
		$callback = $this->callbacks( $this->view( subjects: $subjects, periods: $periods ) );
		$result = fs_test_capture_json( $callback->ajaxGetManageImport( ... ) )->payload;
		self::assertNull( $result['edit'] );
		self::assertNotEmpty( $result['headers'] );
		self::assertSame( array( 'archive', 'enrolled' ), array_keys( $result['modes'] ) );
	}

	public function test_exam_settings_preserve_profiles_dates_and_split_write_permissions(): void {
		$subjects = $this->createStub( SubjectRepository::class );
		$subjects->method( 'readAll' )->willReturn( array(
			new SubjectDTO( 'inf_ege', 'Информатика' ),
			new SubjectDTO( 'archived', 'Архив', archived: true ),
		) );
		$profiles = $this->createMock( SubjectExamProfileService::class );
		$profiles->method( 'defaults' )->with( 'inf_ege' )->willReturn( array( 'kind' => 'ege_computer' ) );
		$profiles->method( 'form' )->willReturn( array( 'type' => 'computer', 'year' => 2027, 'duration' => 235, 'enabled' => false, 'scale' => '' ) );
		$profiles->expects( self::once() )->method( 'rows' )->with( 'inf_ege', array( 'kind' => 'ege_computer' ) )->willReturn( array( 1 => array( 'label' => 'Текст', 'paper' => false, 'max' => 1, 'mode' => 'text' ) ) );
		$config = $this->createMock( PluginConfig::class );
		$config->expects( self::never() )->method( 'viewState' );
		$config->expects( self::once() )->method( 'examViewState' )->willReturn( array( 'dates' => array( 'archived' => '2027-06-01 10:00' ) ) );
		$woo = $this->createStub( WooCommerceManager::class );
		$woo->method( 'isActive' )->willReturn( false );
		$woo->method( 'virtualProducts' )->willReturn( array() );
		$GLOBALS['_fs_test_can_callback'] = static fn( string $cap ): bool => in_array( $cap, array( Capability::ManageLmsPlatform->value, Capability::ManageSubjects->value ), true );
		$callback = $this->callbacks( $this->view( subjects: $subjects, config: $config, woo: $woo, examProfiles: $profiles ) );
		$GLOBALS['_fs_test_nonce_ok'] = false;
		self::assertFalse( fs_test_capture_json( $callback->ajaxGetManageExamSettings( ... ) )->success );
		$GLOBALS['_fs_test_nonce_ok'] = true;
		$result = fs_test_capture_json( $callback->ajaxGetManageExamSettings( ... ) )->payload;
		self::assertCount( 2, $result['subjects'] );
		self::assertCount( 1, $result['profiles'] );
		self::assertSame( 'computer', $result['profiles'][0]['fields']['type'] );
		self::assertObjectHasProperty( 'computer', $result['profiles'][0]['options'] );
		self::assertSame( '2027-06-01 10:00', $result['exams']['dates']['archived'] );
		self::assertFalse( $result['woo'] );
		self::assertNull( $result['editConfig'] );
		self::assertSame( 'save_subject_exam', $result['editProfiles']['actions']['save'] );
		self::assertArrayNotHasKey( 'otp_bypass_code', $result );
		self::assertStringContainsString( 'tab=learning#exams', ( new SettingsTabs() )->legacyDestination( 'tab-exams', '' ) );
	}

	public function test_ranking_settings_are_loaded_only_when_requested_and_keep_subject_mode(): void {
		$subject = new SubjectDTO( 'math', 'Математика' );
		$ranking = $this->createMock( RankingSettingsViewService::class );
		$ranking->expects( self::once() )->method( 'build' )->willReturn( array(
			'subject_settings' => true, 'subjects' => array( $subject ),
			'cards' => array( array( 'subject' => $subject, 'policy' => array( 'enabled' => true, 'homework' => 1.5 ) ) ),
			'students' => array( array( 'id' => 12, 'name' => 'Тестовый ученик' ) ),
			'hidden_subjects' => array(), 'excluded_students' => array( 12 ),
		) );
		$callback = $this->callbacks( $this->view( rankingView: $ranking ) );
		$GLOBALS['_fs_test_can_callback'] = static fn( string $cap ): bool => false;
		self::assertFalse( fs_test_capture_json( $callback->ajaxGetManageRankingSettings( ... ) )->success );
		$GLOBALS['_fs_test_can_callback'] = static fn( string $cap ): bool => Capability::ManageLmsPlatform->value === $cap;
		$links = fs_test_capture_json( $callback->ajaxGetManageSettingsNavigation( ... ) )->payload['links'];
		$link = array_values( array_filter( $links, static fn( array $link ): bool => 'ranking' === ( $link['tab'] ?? '' ) ) )[0];
		self::assertSame( 'Учебный процесс', $link['label'] );
		self::assertStringContainsString( 'tab=learning#ranking', $link['href'] );
		$result = fs_test_capture_json( $callback->ajaxGetManageRankingSettings( ... ) )->payload;
		self::assertTrue( $result['subject_settings'] );
		self::assertSame( 1.5, $result['cards'][0]['policy']['homework'] );
		self::assertSame( 'math', $result['cards'][0]['subject']['key'] );
		self::assertSame( array( 12 ), $result['excluded_students'] );
		self::assertSame( 'save_ranking_settings', $result['edit']['actions']['save'] );
	}

	public function test_exam_settings_admin_config_and_active_woo_keep_full_product_list(): void {
		$profiles = $this->createMock( SubjectExamProfileService::class );
		$profiles->expects( self::never() )->method( 'rows' );
		$config = $this->createStub( PluginConfig::class );
		$config->method( 'examViewState' )->willReturn( array( 'product_9' => 17, 'product_11' => 18 ) );
		$woo = $this->createStub( WooCommerceManager::class );
		$woo->method( 'isActive' )->willReturn( true );
		$woo->method( 'virtualProducts' )->willReturn( array( array( 'id' => 17, 'name' => 'ОГЭ', 'price' => '100', 'purchasable' => true ) ) );
		$GLOBALS['_fs_test_can_callback'] = static fn( string $cap ): bool => in_array( $cap, array( Capability::ManageLmsPlatform->value, Capability::Admin->value ), true );
		$callback = $this->callbacks( $this->view( config: $config, woo: $woo, examProfiles: $profiles ) );
		$result = fs_test_capture_json( $callback->ajaxGetManageExamSettings( ... ) )->payload;
		self::assertTrue( $result['woo'] );
		self::assertSame( 17, $result['products'][0]['id'] );
		self::assertSame( 18, $result['exams']['product_11'] );
		self::assertNull( $result['editProfiles'] );
		self::assertSame( 'save_config', $result['editConfig']['actions']['save'] );
	}

	public function test_ranking_settings_global_mode_keeps_hidden_subjects_and_weights(): void {
		$subject = new SubjectDTO( 'math', 'Математика', archived: true );
		$ranking = $this->createStub( RankingSettingsViewService::class );
		$ranking->method( 'build' )->willReturn( array(
			'subject_settings' => false, 'subjects' => array( $subject ), 'cards' => array(),
			'students' => array(), 'hidden_subjects' => array( 'math' ), 'excluded_students' => array(),
		) );
		$config = $this->createStub( PluginConfig::class );
		$config->method( 'rankingSettings' )->willReturn( array( 'homework' => 1.5 ) );
		$callback = $this->callbacks( $this->view( config: $config, rankingView: $ranking ) );
		$result = fs_test_capture_json( $callback->ajaxGetManageRankingSettings( ... ) )->payload;
		self::assertFalse( $result['subject_settings'] );
		self::assertSame( 1.5, $result['weights']['homework'] );
		self::assertTrue( $result['subjects'][0]['archived'] );
		self::assertSame( array( 'math' ), $result['hidden_subjects'] );
		self::assertSame( array(), $result['cards'] );
	}

	public function test_config_and_consultation_are_separate_and_only_admin_can_write(): void {
		$config = $this->createMock( PluginConfig::class );
		$config->expects( self::never() )->method( 'viewState' );
		$config->expects( self::exactly( 2 ) )->method( 'coreViewState' )->willReturn( array(
			'test_env' => array( 'value' => true, 'defined_in_config' => true, 'editable' => false ),
			'otp_bypass_code' => array( 'configured' => true, 'defined_in_config' => false, 'editable' => true ),
			'enc_key_set' => true, 'hash_salt_set' => false,
		) );
		$config->expects( self::exactly( 2 ) )->method( 'consultationUrl' )->willReturn( 'https://example.com/consultation' );
		$callback = $this->callbacks( $this->view( config: $config ) );
		$GLOBALS['_fs_test_can_callback'] = static fn( string $cap ): bool => false;
		self::assertFalse( fs_test_capture_json( $callback->ajaxGetManageConfigSettings( ... ) )->success );
		self::assertFalse( fs_test_capture_json( $callback->ajaxGetManageConsultationSettings( ... ) )->success );
		$GLOBALS['_fs_test_can_callback'] = static fn( string $cap ): bool => Capability::ManageLmsPlatform->value === $cap;
		$core = fs_test_capture_json( $callback->ajaxGetManageConfigSettings( ... ) )->payload;
		self::assertNull( $core['edit'] );
		self::assertTrue( $core['otp_bypass_code']['configured'] );
		self::assertArrayNotHasKey( 'value', $core['otp_bypass_code'] );
		self::assertArrayNotHasKey( 'consultation_url', $core );
		$consultation = fs_test_capture_json( $callback->ajaxGetManageConsultationSettings( ... ) )->payload;
		self::assertSame( array( 'consultation_url' => 'https://example.com/consultation', 'edit' => null ), $consultation );
		$GLOBALS['_fs_test_can_callback'] = static fn( string $cap ): bool => in_array( $cap, array( Capability::ManageLmsPlatform->value, Capability::Admin->value ), true );
		$core = fs_test_capture_json( $callback->ajaxGetManageConfigSettings( ... ) )->payload;
		self::assertSame( array( 'save' => 'save_config', 'generate' => 'generate_key' ), $core['edit']['actions'] );
		$consultation = fs_test_capture_json( $callback->ajaxGetManageConsultationSettings( ... ) )->payload;
		self::assertSame( array( 'save' => 'save_config' ), $consultation['edit']['actions'] );
	}

	public function test_integration_settings_are_deferred_and_require_platform_permission(): void {
		$called = 0;
		$GLOBALS['_fs_test_filter_returns']['fs_lms_manage_integrations'] = array(
			'module' => static function () use ( &$called ): array {
				$called++;
				return array(
					'title' => 'Module',
					'fields' => array( array( 'name' => 'token', 'type' => 'password', 'value' => 'must-not-leak', 'configured' => true ) ),
					'edit' => array( 'nonce' => 'test', 'actions' => array( 'save' => 'module_save' ) ),
				);
			},
			'invalid id' => static fn() => throw new \RuntimeException(),
			'not_callable' => array(),
		);
		$callback = $this->callbacks();
		$GLOBALS['_fs_test_can_callback'] = static fn( string $cap ): bool => false;
		self::assertFalse( fs_test_capture_json( $callback->ajaxGetManageIntegrationSettings( ... ) )->success );
		$GLOBALS['_fs_test_can_callback'] = static fn( string $cap ): bool => Capability::ManageLmsPlatform->value === $cap;
		$links = fs_test_capture_json( $callback->ajaxGetManageSettingsNavigation( ... ) )->payload['links'];
		$link = array_values( array_filter( $links, static fn( array $link ): bool => 'integration-fields' === ( $link['tab'] ?? '' ) ) )[0];
		self::assertStringContainsString( 'tab=integrations#integration-fields', $link['href'] );
		self::assertSame( 0, $called );
		$GLOBALS['_fs_test_nonce_ok'] = false;
		self::assertFalse( fs_test_capture_json( $callback->ajaxGetManageIntegrationSettings( ... ) )->success );
		self::assertSame( 0, $called );
		$GLOBALS['_fs_test_nonce_ok'] = true;
		$result = fs_test_capture_json( $callback->ajaxGetManageIntegrationSettings( ... ) )->payload['sections'];
		self::assertCount( 1, $result );
		self::assertSame( 1, $called );
		self::assertTrue( $result[0]['fields'][0]['configured'] );
		self::assertArrayNotHasKey( 'value', $result[0]['fields'][0] );
		self::assertNull( $result[0]['edit'] );
		$GLOBALS['_fs_test_can_callback'] = static fn( string $cap ): bool => in_array( $cap, array( Capability::ManageLmsPlatform->value, Capability::Admin->value ), true );
		$result = fs_test_capture_json( $callback->ajaxGetManageIntegrationSettings( ... ) )->payload['sections'];
		self::assertSame( 'module_save', $result[0]['edit']['actions']['save'] );
	}

	public function test_module_declared_spa_route_uses_its_original_template_only(): void {
		$GLOBALS['_fs_test_can_callback'] = static fn( string $cap ): bool => Capability::ManageLmsPlatform->value === $cap;
		$tab = array( 'title' => 'S3', 'path' => __FILE__, 'group' => 'Интеграции',
			'manage' => array( 'path' => __FILE__, 'card' => 's3', 'readAction' => 'module_settings' ) );
		$GLOBALS['_fs_test_filter_returns']['fs_lms_settings_tabs'] = array( 'tab-s3' => $tab );
		$tabs = new SettingsTabs();
		$link = $tabs->navigation()[0];
		self::assertSame( 's3', $link['tab'] );
		self::assertSame( 'module_settings', $link['readAction'] );
		self::assertStringContainsString( 'tab=integrations#s3', $link['href'] );
		self::assertSame( $link['href'], $tabs->legacyDestination( 'tab-s3', '' ) );
		$tab['path'] = dirname( __DIR__, 4 ) . '/templates/admin/components/tabs/settings-tabs/settings-7-config.php';
		$GLOBALS['_fs_test_filter_returns']['fs_lms_settings_tabs'] = array( 'tab-s3' => $tab );
		$replacement = new SettingsTabs();
		self::assertArrayNotHasKey( 'screen', $replacement->navigation()[0] );
		self::assertNull( $replacement->legacyDestination( 'tab-s3', '' ) );
	}

	public function test_groups_are_in_learning_settings_navigation(): void {
		$GLOBALS['_fs_test_can_callback'] = static fn( string $cap ): bool => Capability::ManageLmsPlatform->value === $cap;
		$links = array_values( array_filter( ( new SettingsTabs() )->navigation(), static fn( array $link ): bool => 'groups' === ( $link['tab'] ?? '' ) ) );
		self::assertCount( 1, $links );
		self::assertSame( 'Учебный процесс', $links[0]['label'] );
		self::assertSame( 'manage-settings', $links[0]['screen'] );
		self::assertStringContainsString( 'tab=learning#groups', $links[0]['href'] );
	}

	public function test_config_routes_keep_module_extension_sections_accessible(): void {
		$GLOBALS['_fs_test_can_callback'] = static fn( string $cap ): bool => Capability::ManageLmsPlatform->value === $cap;
		$tabs = new SettingsTabs();
		self::assertStringContainsString( 'tab=system#config', $tabs->legacyDestination( 'tab-7', '' ) );
		self::assertFalse( $tabs->hasLegacyConfigSections() );
		$GLOBALS['_fs_test_has_filter']['fs_lms_config_sections'] = 10;
		$links = $tabs->navigation();
		self::assertTrue( $tabs->hasLegacyConfigSections() );
		$module = array_values( array_filter( $links, static fn( array $link ): bool => 'Настройки модулей' === $link['title'] ) )[0];
		self::assertStringContainsString( 'legacy_sections=1', $module['href'] );
		self::assertSame( 'Интеграции', $module['label'] );
		$consultation = array_values( array_filter( $links, static fn( array $link ): bool => 'consultation' === ( $link['tab'] ?? '' ) ) )[0];
		self::assertStringContainsString( 'tab=appearance#consultation', $consultation['href'] );
	}

	public function test_replaced_legacy_tabs_are_not_used_as_spa_data_sources(): void {
		$GLOBALS['_fs_test_filter_returns']['fs_lms_settings_tabs'] = array(
			'tab-exams' => array( 'title' => 'Другие экзамены', 'path' => __FILE__ ),
			'tab-7' => array( 'title' => 'Другие настройки', 'path' => __FILE__ ),
		);
		$callback = $this->callbacks();
		self::assertFalse( fs_test_capture_json( $callback->ajaxGetManageExamSettings( ... ) )->success );
		self::assertFalse( fs_test_capture_json( $callback->ajaxGetManageRankingSettings( ... ) )->success );
		self::assertNull( ( new SettingsTabs() )->legacyDestination( 'tab-exams', '' ) );
		self::assertFalse( fs_test_capture_json( $callback->ajaxGetManageConfigSettings( ... ) )->success );
		self::assertFalse( fs_test_capture_json( $callback->ajaxGetManageConsultationSettings( ... ) )->success );
		self::assertNull( ( new SettingsTabs() )->legacyDestination( 'tab-7', '' ) );
	}

	private function callbacks( ?SettingsViewData $view = null, ?UserRepository $users = null ): ManageSettingsCallbacks {
		return new ManageSettingsCallbacks( new SettingsTabs(), $view ?? $this->view(), new StaffRolesView( $users ?? $this->createStub( UserRepository::class ), new \Inc\Services\Course\TeacherSubjectsService( $this->createStub( GroupsRepository::class ), $this->createStub( SubjectRepository::class ) ) ) );
	}

	private function view( ?GroupsRepository $groups = null, ?RoomRepository $rooms = null, ?EmailTemplatesRepository $email = null, ?SubjectRepository $subjects = null, ?PostManager $posts = null, ?AcademicPeriodRepository $periods = null, ?ConsentDefinitionsRepository $definitions = null, ?PluginConfig $config = null, ?WooCommerceManager $woo = null, ?SubjectExamProfileService $examProfiles = null, ?RankingSettingsViewService $rankingView = null ): SettingsViewData {
		if ( null === $groups ) {
			$groups = $this->createMock( GroupsRepository::class );
			$groups->expects( self::never() )->method( 'findAll' );
		}
		if ( null === $rooms ) {
			$rooms = $this->createMock( RoomRepository::class );
			$rooms->expects( self::never() )->method( 'findAll' );
		}
		return new SettingsViewData(
			$subjects ?? $this->createStub( SubjectRepository::class ), $periods ?? $this->createStub( AcademicPeriodRepository::class ), $groups, $rooms,
			$this->createStub( AvatarService::class ), $email ?? $this->createStub( EmailTemplatesRepository::class ),
			$definitions ?? $this->createStub( ConsentDefinitionsRepository::class ), $config ?? $this->createStub( PluginConfig::class ),
			$woo ?? $this->createStub( WooCommerceManager::class ), $this->createStub( ExamLaunchChecklist::class ), $posts ?? $this->createStub( PostManager::class ),
			$examProfiles ?? $this->createStub( SubjectExamProfileService::class ), $rankingView ?? $this->createStub( RankingSettingsViewService::class ),
		);
	}
}
