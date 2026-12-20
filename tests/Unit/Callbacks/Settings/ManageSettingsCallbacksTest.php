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
		unset( $GLOBALS['_fs_test_filter_returns']['fs_lms_settings_tabs'], $GLOBALS['_fs_test_can_callback'] );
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
		self::assertCount( 7, $links );
		self::assertSame( array( 'label', 'title', 'screen', 'href' ), array_keys( $links[0] ) );
		self::assertStringContainsString( 'tab=directories', $links[0]['href'] );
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
		self::assertNull( $cards['periods']['edit'] );
		self::assertSame( 'save_room', $cards['rooms']['edit']['actions']['save'] );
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
		self::assertStringContainsString( 'tab=directories&subject_view=archived#subjects', $tabs->legacyDestination( 'tab-1', 'archived' ) );
		self::assertStringContainsString( 'tab=directories#rooms', $tabs->legacyDestination( 'tab-rooms', 'archived' ) );
		self::assertStringContainsString( 'tab=directories#subjects', $tabs->legacyDestination( 'tab-home-layout', '' ) );
		self::assertArrayNotHasKey( 'tab-home-layout', $tabs->all() );
		self::assertStringContainsString( 'tab=avatars', $tabs->legacyDestination( 'tab-avatars', '' ) );
		self::assertStringContainsString( 'tab=email-templates', $tabs->legacyDestination( 'tab-4', '' ) );
		self::assertStringContainsString( 'tab=consents', $tabs->legacyDestination( 'tab-5', '' ) );
		self::assertStringContainsString( 'tab=import', $tabs->legacyDestination( 'tab-6', '' ) );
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
		self::assertStringContainsString( 'tab=roles', ( new SettingsTabs() )->legacyDestination( 'tab-8', '' ) );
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

	private function callbacks( ?SettingsViewData $view = null, ?UserRepository $users = null ): ManageSettingsCallbacks {
		return new ManageSettingsCallbacks( new SettingsTabs(), $view ?? $this->view(), new StaffRolesView( $users ?? $this->createStub( UserRepository::class ) ) );
	}

	private function view( ?GroupsRepository $groups = null, ?RoomRepository $rooms = null, ?EmailTemplatesRepository $email = null, ?SubjectRepository $subjects = null, ?PostManager $posts = null, ?AcademicPeriodRepository $periods = null, ?ConsentDefinitionsRepository $definitions = null ): SettingsViewData {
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
			$definitions ?? $this->createStub( ConsentDefinitionsRepository::class ), $this->createStub( PluginConfig::class ),
			$this->createStub( WooCommerceManager::class ), $this->createStub( ExamLaunchChecklist::class ), $posts ?? $this->createStub( PostManager::class ),
		);
	}
}
