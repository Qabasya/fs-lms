<?php
/**
 * Real WordPress/MariaDB role matrix for a dedicated QA draft course.
 * Local only: create a temporary methodist and revoke/delete only that account.
 * PowerShell: Get-Content -Raw tests/smoke/methodist-access.php | docker exec -e FS_LMS_QA_COURSE=743 -i wp_app php
 */
declare( strict_types=1 );

use Inc\Contracts\ClockInterface;
use Inc\Contracts\LogEventDispatcherInterface;
use Inc\Core\Container;
use Inc\Enums\Access\UserRole;
use Inc\Enums\Course\CourseAuthorAccess;
use Inc\Services\Course\CourseAuthorAccessService;
use Inc\Services\Course\CourseBuilderService;
use Inc\Services\Course\CourseMaterialAccessService;
use Inc\Services\Course\TeacherSubjectsService;
use Inc\Services\Log\LogEventDispatcher;
use Inc\Services\Shared\WpClock;

require '/var/www/html/wp-load.php';

$assert = static function ( bool $ok, string $test ): void {
	if ( ! $ok ) {
		throw new RuntimeException( 'FAIL: ' . $test );
	}
	echo 'PASS: ' . $test . PHP_EOL;
};

$courseId = (int) getenv( 'FS_LMS_QA_COURSE' );
$post = get_post( $courseId );
if ( PHP_SAPI !== 'cli' || 'http://localhost:8080' !== home_url() || ! $post || 'draft' !== $post->post_status || ! str_starts_with( $post->post_title, 'QA Staff ' ) || ! TeacherSubjectsService::enforcementEnabled() ) {
	throw new RuntimeException( 'An explicitly selected local QA Staff draft with subject enforcement is required.' );
}

$owner = (int) $post->post_author;
$container = new Container();
$container->bind( ClockInterface::class, WpClock::class );
$container->bind( LogEventDispatcherInterface::class, LogEventDispatcher::class );
$builder = $container->get( CourseBuilderService::class );
$access = $container->get( CourseAuthorAccessService::class );
$materials = $container->get( CourseMaterialAccessService::class );
$subjects = $container->get( TeacherSubjectsService::class );

wp_set_current_user( $owner );
$tree = $builder->buildTree( $courseId );
$assert( 'owner' === ( $tree['access_mode'] ?? '' ), 'owner opens QA course' );
$lesson = $tree['modules'][0]['lessons'][0] ?? null;
$assert( is_array( $lesson ) && count( $lesson['steps'] ) >= 2, 'persisted test lesson contains two steps' );
$lessonId = (int) $lesson['id'];
$workId = (int) ( $lesson['steps'][1]['payload']['ref'] ?? 0 );
$subject = $tree['subject_key'];
$assert( $workId > 0 && $materials->canEditMaterial( $workId, $owner ), 'owner edits persisted practice' );
$taskBank = $builder->bankCatalog( 'task', $subject, '', '', 1, array( 'course' => $courseId, 'lesson' => $lessonId, 'work' => $workId ) );
$taskId = (int) ( $taskBank['rows'][0]['id'] ?? 0 );
$assert( 1 === $taskBank['total'] && $taskId > 0 && $materials->canEditMaterial( $taskId, $owner ), 'owner finds the persisted task by its full origin' );

$login = 'qa-staff-' . wp_generate_password( 12, false, false );
$actor = wp_insert_user( array( 'user_login' => $login, 'user_pass' => wp_generate_password( 32 ), 'user_email' => $login . '@example.invalid', 'display_name' => 'QA Staff Temporary', 'role' => UserRole::FSMethodist->value ) );
if ( is_wp_error( $actor ) ) {
	throw new RuntimeException( 'Unable to create the temporary test methodist.' );
}

$bankContainsCourse = static function ( string $kind ) use ( $builder, $subject, $courseId ): bool {
	$bank = $builder->bankCatalog( $kind, $subject, '', '', 1, array( 'course' => $courseId ) );
	foreach ( $bank['rows'] as $row ) {
		foreach ( $row['origins'] as $origin ) {
			if ( $courseId === (int) ( $origin['course_id'] ?? 0 ) ) {
				return true;
			}
		}
	}
	return false;
};

try {
	$subjects->saveAssignedSubjects( $actor, array( $subject ) );
	wp_set_current_user( $actor );
	$assert( null === $builder->buildTree( $courseId ) && ! $materials->canReadLesson( $lessonId, $actor ), 'unrelated methodist cannot open course or lesson' );
	$assert( ! $materials->canReadMaterial( $workId, $actor ) && ! $materials->canReadMaterial( $taskId, $actor ), 'unrelated methodist cannot directly read QA work or task' );
	foreach ( array( 'lesson', 'work', 'task' ) as $kind ) {
		$assert( ! $bankContainsCourse( $kind ), 'unrelated methodist cannot discover QA course in ' . $kind . ' bank' );
	}

	wp_set_current_user( $owner );
	$access->change( $courseId, $owner, $actor, CourseAuthorAccess::View );
	wp_set_current_user( $actor );
	$view = $builder->buildTree( $courseId );
	$assert( 'view' === ( $view['access_mode'] ?? '' ) && false === $view['modules'][0]['lessons'][0]['can_edit'], 'reader opens course in read-only mode' );
	$assert( $materials->canReadMaterial( $workId, $actor ) && ! $materials->canEditMaterial( $workId, $actor ), 'reader can view but cannot edit practice' );
	$assert( $materials->canReadMaterial( $taskId, $actor ) && ! $materials->canEditMaterial( $taskId, $actor ), 'reader can view but cannot edit task' );
	foreach ( array( 'lesson', 'work', 'task' ) as $kind ) {
		$assert( $bankContainsCourse( $kind ), 'reader sees QA origin in ' . $kind . ' bank' );
	}
	$assert( ! $builder->updateLessonMeta( $lessonId, $lesson['title'], false ), 'reader cannot write lesson metadata' );

	wp_set_current_user( $owner );
	$access->change( $courseId, $owner, $actor, CourseAuthorAccess::Edit );
	wp_set_current_user( $actor );
	$edit = $builder->buildTree( $courseId );
	$assert( 'edit' === ( $edit['access_mode'] ?? '' ) && true === $edit['modules'][0]['lessons'][0]['can_edit'], 'editor can edit QA lesson' );
	$assert( $builder->updateLessonMeta( $lessonId, $lesson['title'], false ), 'editor saves QA draft lesson metadata' );
	$assert( $materials->canEditMaterial( $workId, $actor ), 'editor can edit unshared QA practice' );

	wp_set_current_user( $owner );
	$subjects->saveAssignedSubjects( $actor, array() );
	wp_set_current_user( $actor );
	$assert( null === $builder->buildTree( $courseId ) && ! $materials->canReadMaterial( $workId, $actor ), 'subject revocation blocks course and practice' );
	wp_set_current_user( $owner );
	$subjects->saveAssignedSubjects( $actor, array( $subject ) );
	$access->change( $courseId, $owner, $actor, null );
	wp_set_current_user( $actor );
	$assert( null === $builder->buildTree( $courseId ) && ! $materials->canReadLesson( $lessonId, $actor ), 'collaborator revocation blocks direct material access' );
} finally {
	wp_set_current_user( $owner );
	try {
		$access->change( $courseId, $owner, $actor, null );
	} finally {
		require_once ABSPATH . 'wp-admin/includes/user.php';
		$removed = wp_delete_user( $actor );
		wp_set_current_user( 0 );
		$assert( $removed && ! get_userdata( $actor ), 'temporary methodist removed' );
	}
}
