<?php
/**
 * Read-only AJAX integration smoke for the audited local Docker fixture.
 * PowerShell: Get-Content -Raw tests/smoke/staff-http.php | docker exec -i wp_app php
 * Creates short-lived session tokens for existing local accounts; destroys only those tokens.
 * Requests always go to container loopback. No redirects, no response bodies or cookies printed.
 */
declare( strict_types=1 );

use Inc\Enums\Wp\AjaxHook;
use Inc\Enums\Wp\Nonce;
use Inc\Repositories\WPDBRepositories\GroupsRepository;
use Inc\Services\Course\TeacherSubjectsService;

if ( PHP_SAPI !== 'cli' ) {
	throw new RuntimeException( 'CLI only.' );
}
require_once $argv[1] ?? '/var/www/html/wp-load.php';

$assert = static function ( bool $ok, string $test ): void {
	if ( ! $ok ) {
		throw new RuntimeException( 'FAIL: ' . $test );
	}
	echo 'PASS: ' . $test . PHP_EOL;
};
$assert( TeacherSubjectsService::enforcementEnabled() && array( 'inf_oge' ) === TeacherSubjectsService::assignedSubjectKeys( 2 )
	&& in_array( 'administrator', (array) ( get_userdata( 1 )->roles ?? array() ), true ) && array( 'lms_teacher' ) === (array) ( get_userdata( 2 )->roles ?? array() ),
	'audited local staff policy is active' );
if ( ! extension_loaded( 'curl' ) ) {
	throw new RuntimeException( 'The local PHP container must have cURL.' );
}

$parts = wp_parse_url( admin_url( 'admin-ajax.php' ) );
$path = $parts['path'] ?? '';
$host = ( $parts['host'] ?? '' ) . ( isset( $parts['port'] ) ? ':' . $parts['port'] : '' );
if ( ! str_starts_with( $path, '/' ) || ! str_ends_with( $path, '/wp-admin/admin-ajax.php' ) || ! preg_match( '/^[a-zA-Z0-9.\-:]+$/D', $host ) ) {
	throw new RuntimeException( 'Unexpected local AJAX URL.' );
}
$url = 'http://127.0.0.1' . $path;

$asUser = static function ( int $id, callable $scenario ) use ( $url, $host ): void {
	$previousUser = get_current_user_id();
	$previousCookies = $_COOKIE;
	$tokens = WP_Session_Tokens::get_instance( $id );
	$expiry = time() + 300;
	$token = $tokens->create( $expiry );
	try {
		wp_set_current_user( $id );
		$cookies = array(
			LOGGED_IN_COOKIE => wp_generate_auth_cookie( $id, $expiry, 'logged_in', $token ),
			AUTH_COOKIE => wp_generate_auth_cookie( $id, $expiry, 'auth', $token ),
			SECURE_AUTH_COOKIE => wp_generate_auth_cookie( $id, $expiry, 'secure_auth', $token ),
		);
		$_COOKIE = array_replace( $_COOKIE, $cookies );
		$cookieHeader = implode( '; ', array_map( static fn( string $name, string $value ): string => $name . '=' . rawurlencode( $value ), array_keys( $cookies ), $cookies ) );
		$request = static function ( AjaxHook $action, Nonce $nonce, array $params = array() ) use ( $url, $host, $cookieHeader ): array {
			$ch = curl_init( $url );
			curl_setopt_array( $ch, array(
				CURLOPT_POST => true,
				CURLOPT_POSTFIELDS => http_build_query( array( 'action' => $action->jsAction(), 'security' => $nonce->create() ) + $params ),
				CURLOPT_HTTPHEADER => array( 'Host: ' . $host, 'Cookie: ' . $cookieHeader, 'Content-Type: application/x-www-form-urlencoded' ),
				CURLOPT_RETURNTRANSFER => true,
				CURLOPT_FOLLOWLOCATION => false,
				CURLOPT_NOPROXY => '*',
				CURLOPT_CONNECTTIMEOUT => 3,
				CURLOPT_TIMEOUT => 20,
			) );
			try {
				$body = curl_exec( $ch );
				$status = (int) curl_getinfo( $ch, CURLINFO_RESPONSE_CODE );
				$json = is_string( $body ) ? json_decode( $body, true ) : null;
				if ( ! is_array( $json ) || ! isset( $json['success'] ) ) {
					throw new RuntimeException( 'Unexpected AJAX response for ' . $action->jsAction() . ' (HTTP ' . $status . ', cURL errno ' . curl_errno( $ch ) . ').' );
				}
				return array( 'status' => $status, 'success' => $json['success'], 'data' => $json['data'] ?? null );
			} finally {
				unset( $ch );
			}
		};
		$scenario( $request );
	} finally {
		$tokens->destroy( $token );
		$_COOKIE = $previousCookies;
		wp_set_current_user( $previousUser );
	}
};
$ok = static fn( array $response ): bool => 200 === $response['status'] && true === $response['success'];
$denied = static fn( array $response ): bool => in_array( $response['status'], array( 200, 400, 403, 404 ), true ) && false === $response['success'];

$asUser( 1, static function ( callable $request ) use ( $assert, $ok ): void {
	$roles = $request( AjaxHook::GetManageRoles, Nonce::ManageSettings );
	$rows = array_column( $roles['data']['rows'] ?? array(), null, 'id' );
	$assert( $ok( $roles ) && true === ( $roles['data']['subject_access_enabled'] ?? null ) && array( 'inf_oge' ) === ( $rows[2]['subjects'] ?? null )
		&& 'all' === ( $rows[1]['subject_access'] ?? null ), 'administrator sees active subject settings via AJAX' );
	$assert( $ok( $request( AjaxHook::GetManageSettingsNavigation, Nonce::ManageSettings ) ), 'administrator settings navigation' );
	$courses = $request( AjaxHook::GetBuilderCourses, Nonce::AuthorCourse );
	$assert( $ok( $courses ) && is_array( $courses['data'] ), 'administrator course catalog' );
	foreach ( array( 'lesson', 'work', 'task' ) as $kind ) {
		$bank = $request( AjaxHook::GetBuilderLessons, Nonce::AuthorCourse, array( 'kind' => $kind, 'subject_key' => '__all__', 'page' => 1 ) );
		$assert( $ok( $bank ) && is_array( $bank['data']['rows'] ?? null ), 'administrator ' . $kind . ' bank' );
	}
	if ( ! empty( $courses['data'][0]['id'] ) ) {
		$tree = $request( AjaxHook::GetCourseBuilder, Nonce::AuthorCourse, array( 'course_id' => $courses['data'][0]['id'] ) );
		$assert( $ok( $tree ) && is_array( $tree['data']['modules'] ?? null ), 'administrator opens existing course tree' );
	} else {
		echo "SKIP: no course in administrator catalog.\n";
	}
} );

$asUser( 2, static function ( callable $request ) use ( $assert, $ok, $denied ): void {
	$dashboard = $request( AjaxHook::GetProfileDashboard, Nonce::SaveSchedule, array( 'teacher_view' => 1 ) );
	$assert( $ok( $dashboard ) && array( 2 ) === array_column( $dashboard['data']['groups'] ?? array(), 'id' ), 'teacher dashboard contains only assigned group' );
	$journal = $request( AjaxHook::GetGroupJournal, Nonce::SaveSchedule, array( 'group_id' => 2, 'teacher_view' => 1 ) );
	$assert( $ok( $journal ) && true === ( $journal['data']['can_write'] ?? null ), 'teacher reads own journal with write permission' );
	$assert( $ok( $request( AjaxHook::GetGroupProgram, Nonce::SaveSchedule, array( 'group_id' => 2, 'teacher_view' => 1 ) ) ), 'teacher opens own KTP' );
	$assert( $ok( $request( AjaxHook::GetPassedWorks, Nonce::GradeWork, array( 'group_id' => 2, 'teacher_view' => 1 ) ) ), 'teacher opens own work feed' );
	$exam = $request( AjaxHook::GetExamConduct, Nonce::ExamManage, array( 'subject_key' => 'inf_ege', 'teacher_view' => 1 ) );
	$assert( $denied( $exam ) || ( $ok( $exam ) && is_array( $exam['data'] ) && array_key_exists( 'board', $exam['data'] ) && null === $exam['data']['board'] ), 'teacher receives no exam board for an unassigned subject' );
	$assert( $denied( $request( AjaxHook::GetManageRoles, Nonce::ManageSettings ) ), 'teacher cannot read administrator role settings' );
	$assert( $denied( $request( AjaxHook::GetBuilderCourses, Nonce::AuthorCourse ) ), 'teacher cannot open methodist course catalog' );
	foreach ( array( 'inf_oge', 'inf_ege' ) as $subject ) {
		$assert( $denied( $request( AjaxHook::GetBuilderLessons, Nonce::AuthorCourse, array( 'kind' => 'task', 'subject_key' => $subject ) ) ), 'teacher cannot open methodist task bank: ' . $subject );
	}
	$groups = ( new GroupsRepository() )->findAll();
	foreach ( $groups as $group ) {
		if ( 2 !== (int) $group->id && 'inf_ege' === (string) $group->subject_key ) {
			$foreign = array( 'group_id' => (int) $group->id, 'teacher_view' => 1 );
			$assert( $denied( $request( AjaxHook::GetGroupJournal, Nonce::SaveSchedule, $foreign ) ), 'teacher cannot read foreign-subject journal by ID' );
			$assert( $denied( $request( AjaxHook::GetGroupProgram, Nonce::SaveSchedule, $foreign ) ), 'teacher cannot read foreign-subject KTP by ID' );
			return;
		}
	}
	echo "SKIP: no foreign-subject group on the local stand.\n";
} );

echo "PASS: local HTTP smoke completed; temporary authentication sessions removed.\n";
