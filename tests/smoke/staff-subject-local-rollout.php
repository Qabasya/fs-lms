<?php
/**
 * One-time rollout for the audited two-account local Docker fixture only.
 * PowerShell: Get-Content -Raw tests/smoke/staff-subject-local-rollout.php | docker exec -e FS_LMS_LOCAL_STAFF_ROLLOUT=apply -i wp_app php
 * Use FS_LMS_LOCAL_STAFF_ROLLOUT=rollback to disable enforcement without deleting assignments.
 * No course, task, group, enrollment, or role is edited.
 */
declare( strict_types=1 );

use Inc\Enums\Settings\OptionName;
use Inc\Enums\Wp\MetaKeys;
use Inc\Repositories\OptionsRepositories\SubjectRepository;
use Inc\Repositories\WPDBRepositories\GroupsRepository;
use Inc\Services\Course\TeacherSubjectsService;
use Inc\Services\Course\GroupAccessGuard;
use Inc\Services\Course\TeacherGroupResolver;
use Inc\Core\Container;
use Inc\Contracts\ClockInterface;
use Inc\Contracts\LogEventDispatcherInterface;
use Inc\Services\Shared\WpClock;
use Inc\Services\Log\LogEventDispatcher;

$mode = getenv( 'FS_LMS_LOCAL_STAFF_ROLLOUT' );
if ( PHP_SAPI !== 'cli' || ! in_array( $mode, array( 'apply', 'rollback' ), true ) ) {
	throw new RuntimeException( 'Explicit local CLI rollout mode required.' );
}
require_once $argv[1] ?? '/var/www/html/wp-load.php';
if ( is_multisite() ) {
	throw new RuntimeException( 'Expected the audited single-site local stand.' );
}

// Reuse the read-only audit with its real-account rehearsal as the preflight.
$audit = static function (): array {
	ob_start();
	try {
		require WP_PLUGIN_DIR . '/fs-lms/tests/smoke/staff-subject-audit.php';
		return json_decode( (string) ob_get_contents(), true, 512, JSON_THROW_ON_ERROR );
	} finally {
		ob_end_clean();
	}
};
$expect = static function ( bool $ok, string $message ): void {
	if ( ! $ok ) {
		throw new RuntimeException( $message );
	}
};
$option = OptionName::StaffSubjectAccess->value;
if ( 'rollback' === $mode ) {
	update_option( $option, '0' );
	$expect( ! TeacherSubjectsService::enforcementEnabled(), 'Rollback failed.' );
	echo "PASS: subject enforcement disabled; assignments preserved.\n";
	return;
}
$report = $audit();
$subjects = $report['active_subjects'];
sort( $subjects );
$expect( array( 'inf_ege', 'inf_oge' ) === $subjects
	&& array( 1 ) === $report['unrestricted_admin_ids']
	&& array( 2 ) === array_column( $report['staff'], 'user_id' )
	&& array( 'lms_teacher' ) === $report['staff'][0]['roles'], 'The account/subject fixture no longer matches the audited local stand.' );

$assignment = array( 'inf_oge' );
$previous = TeacherSubjectsService::assignedSubjectKeys( 2 );
$expect( null === $previous || $assignment === $previous, 'Explicit assignment changed; refusing to overwrite it.' );
$expect( null !== $previous || ! metadata_exists( 'user', 2, MetaKeys::StaffSubjects->value ), 'Existing assignment metadata is invalid; refusing to overwrite it.' );
$preview = $report['policy_preview'][0] ?? array();
$expect( array() === $report['unresolved_assignments'] && $assignment === ( $preview['allowed_subjects'] ?? null )
	&& array( 2 ) === ( $preview['groups_before'] ?? null ) && array( 2 ) === ( $preview['groups_after'] ?? null )
	&& array( 2 ) === ( $preview['read_after'] ?? null ) && array( 2 ) === ( $preview['journal_after'] ?? null )
	&& array( 'groups' => array(), 'read' => array(), 'journal' => array() ) === ( $preview['after_revocation'] ?? null ), 'Group/journal policy rehearsal no longer matches the accepted report.' );
foreach ( $report['private_problems_to_review'] as $problem ) {
	$expect( array() === $problem['consumers_including_bundle'], 'An unresolved bank task now has a consumer; review before enabling.' );
}

$oldOption = get_option( $option, false );
$service = new TeacherSubjectsService( new GroupsRepository(), new SubjectRepository() );
try {
	$service->saveAssignedSubjects( 2, $assignment );
	update_option( $option, '1' );
	$expect( TeacherSubjectsService::enforcementEnabled() && $assignment === TeacherSubjectsService::assignedSubjectKeys( 2 ), 'Unable to persist the new policy.' );
	$expect( TeacherSubjectsService::allowsSubject( 2, 'inf_oge' ) && ! TeacherSubjectsService::allowsSubject( 2, 'inf_ege' )
		&& ! TeacherSubjectsService::allowsSubject( 2, '' ) && TeacherSubjectsService::allowsSubject( 1, 'inf_oge' )
		&& TeacherSubjectsService::allowsSubject( 1, 'inf_ege' ) && TeacherSubjectsService::allowsSubject( 1, '' ), 'Persisted subject policy verification failed.' );
	$container = new Container();
	$container->bind( ClockInterface::class, WpClock::class );
	$container->bind( LogEventDispatcherInterface::class, LogEventDispatcher::class );
	$guard = $container->get( GroupAccessGuard::class );
	$resolver = $container->get( TeacherGroupResolver::class );
	$expect( array( 2 ) === $resolver->idsFor( 2, false ) && $guard->canTeachGroup( 2, 2, true ) && $guard->canWriteJournal( 2, 2, true ), 'Persisted group/journal access verification failed.' );
} catch ( Throwable $error ) {
	if ( false === $oldOption ) {
		delete_option( $option );
	} else {
		update_option( $option, $oldOption );
	}
	if ( null === $previous ) {
		delete_user_meta( 2, MetaKeys::StaffSubjects->value );
	} else {
		update_user_meta( 2, MetaKeys::StaffSubjects->value, $previous );
	}
	throw $error;
}

echo "PASS: subject enforcement enabled on the audited local stand.\n";
echo "PASS: teacher #2 - inf_oge; administrator #1 - all subjects.\n";
echo "PASS: unused untagged tasks preserved; no other records changed.\n";
