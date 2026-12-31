<?php
/**
 * Read-only evidence for explicit staff subject assignments. No grants are written.
 * PowerShell: Get-Content -Raw tests/smoke/staff-subject-audit.php | docker exec -i wp_app php
 * Reports IDs and subject keys, not names, emails or task contents.
 */
declare( strict_types=1 );

require_once $argv[1] ?? '/var/www/html/wp-load.php';

use Inc\Enums\Access\UserRole;
use Inc\Enums\Wp\PostMetaName;
use Inc\Managers\Course\CourseManager;
use Inc\Managers\Wp\PostManager;
use Inc\Repositories\OptionsRepositories\SubjectRepository;
use Inc\Repositories\WPDBRepositories\GroupsRepository;
use Inc\Repositories\WPDBRepositories\SubstitutionRepository;
use Inc\Repositories\WPDBRepositories\ExamEventRepository;
use Inc\Repositories\WPDBRepositories\ExamSessionRepository;
use Inc\Services\Subject\PostTypeResolver;
use Inc\Services\Course\TeacherSubjectsService;
use Inc\Services\Course\ContentUsageService;
use Inc\Services\Course\GroupAccessGuard;
use Inc\Services\Course\TeacherGroupResolver;
use Inc\Enums\Settings\OptionName;
use Inc\Enums\Wp\MetaKeys;
use Inc\Core\Container;
use Inc\Contracts\ClockInterface;
use Inc\Contracts\LogEventDispatcherInterface;
use Inc\Services\Shared\WpClock;
use Inc\Services\Log\LogEventDispatcher;

$subjects = ( new SubjectRepository() )->readAll();
$active = array_column( array_filter( $subjects, static fn( $subject ) => ! $subject->archived ), 'key' );
$staff = array();
$admins = array();
$unresolved = array();
$staffRoles = array( UserRole::FSMethodist->value, UserRole::FSTeacher->value );
foreach ( get_users( array( 'role__in' => array_merge( $staffRoles, array( 'administrator', UserRole::FSOffice->value ) ) ) ) as $user ) {
	$id = (int) $user->ID;
	if ( array_intersect( array( 'administrator', UserRole::FSOffice->value ), $user->roles ) ) {
		$admins[ $id ] = true;
		continue;
	}
	$staff[ $id ] = array( 'user_id' => $id, 'roles' => array_values( array_intersect( $staffRoles, $user->roles ) ), 'assigned_subjects' => TeacherSubjectsService::assignedSubjectKeys( $id ), 'subject_evidence' => array() );
}

$record = static function ( int $userId, string $subject, string $source, int $id, string $status = '' ) use ( &$staff, &$unresolved, $admins, $active ): void {
	if ( isset( $admins[ $userId ] ) ) {
		return;
	}
	$evidence = array( 'source' => $source, 'id' => $id, 'status' => $status );
	if ( ! isset( $staff[ $userId ] ) || ! in_array( $subject, $active, true ) ) {
		$unresolved[] = array( 'user_id' => $userId, 'subject' => $subject ) + $evidence;
		return;
	}
	$staff[ $userId ]['subject_evidence'][ $subject ][] = $evidence;
};

$groups = new GroupsRepository();
$substitutions = new SubstitutionRepository();
$today = wp_date( 'Y-m-d' );
foreach ( $groups->findAll() as $group ) {
	$record( (int) $group->teacher_id, (string) $group->subject_key, 'group', (int) $group->id );
	foreach ( $substitutions->listByGroup( (int) $group->id ) as $substitution ) {
		if ( $substitution->validTo >= $today ) {
			$record( $substitution->substituteTeacherId, (string) $group->subject_key, 'substitution', $substitution->id, $substitution->isActiveOn( $today ) ? 'active' : 'upcoming' );
		}
	}
}

$courses = new CourseManager( new PostManager() );
$events = new ExamEventRepository();
$statuses = array( 'draft', 'publish', 'private', 'pending', 'future', 'fs_archived' );
foreach ( $subjects as $subject ) {
	foreach ( $courses->getBankBySubject( $subject->key, array( 'limit' => -1, 'status' => $statuses ) ) as $course ) {
		$record( $course->authorId, $course->subjectKey, 'course_owner', $course->id, $course->status );
		foreach ( $courses->collaborators( $course->id ) as $userId => $mode ) {
			$record( $userId, $course->subjectKey, 'course_collaborator', $course->id, $mode );
		}
	}
	foreach ( $events->findBySubjectKey( $subject->key ) as $event ) {
		$record( $event->ownerUserId, $event->subjectKey, 'exam_owner', $event->id, $event->status );
	}
}
foreach ( ( new ExamSessionRepository() )->responsibilityRows() as $session ) {
	$record( (int) $session['responsible_user_id'], (string) $session['subject_key'], 'exam_session', (int) $session['session_id'], (string) $session['session_status'] );
}

$usage = new ContentUsageService( new PostManager(), new SubjectRepository() );
$privateProblems = $usage->withBankConsumerSnapshot( static function () use ( $usage, $active, $staff, $admins, $statuses ): array {
	$review = array();
	foreach ( get_posts( array( 'post_type' => PostTypeResolver::PROBLEMS_CPT, 'post_status' => $statuses, 'numberposts' => -1 ) ) as $post ) {
		$subject = (string) get_post_meta( $post->ID, PostMetaName::BankTaskSubject->value, true );
		$parents = array_map( static function ( array $parent ): array {
			$type = $parent['type'];
			$key = match ( true ) {
				PostTypeResolver::isWorkPostType( $type ) => PostTypeResolver::subjectFromWorkPostType( $type ),
				PostTypeResolver::isAssessmentPostType( $type ) => PostTypeResolver::subjectFromAssessmentPostType( $type ),
				PostTypeResolver::isLessonPostType( $type ) => PostTypeResolver::subjectFromLessonPostType( $type ),
				default => '',
			};
			return array( 'id' => $parent['id'], 'type' => $type, 'subject' => $key );
		}, $usage->materialParents( 'problem', $post->ID ) );
		$keys = array_values( array_unique( array_column( $parents, 'subject' ) ) );
		$ownerMissing = ! isset( $staff[ $post->post_author ] ) && ! isset( $admins[ $post->post_author ] );
		$conflict = array() !== array_diff( $keys, array( $subject ) );
		if ( in_array( $subject, $active, true ) && ! $ownerMissing && ! $conflict ) {
			continue;
		}
		$review[] = array(
			'task_id' => $post->ID, 'subject' => $subject, 'author_id' => (int) $post->post_author, 'status' => $post->post_status,
			'consumers_including_bundle' => $parents, 'consumer_subjects' => $keys,
			'suggested_subject' => '' === $subject && 1 === count( $keys ) && in_array( $keys[0], $active, true ) ? $keys[0] : null,
			'review_reason' => array_values( array_filter( array( ! in_array( $subject, $active, true ) ? 'missing_or_inactive_subject' : null, $ownerMissing ? 'missing_staff_owner' : null, $conflict ? 'consumer_subject_differs_from_tag' : null ) ) ),
		);
	}
	return $review;
} );

// Rehearse the proposed assignment on real accounts and groups, without persisting it.
// WordPress filters override only this CLI process; neither options nor user meta are written.
$enabled = TeacherSubjectsService::enforcementEnabled();
$container = new Container();
$container->bind( ClockInterface::class, WpClock::class );
$container->bind( LogEventDispatcherInterface::class, LogEventDispatcher::class );
$guard = $container->get( GroupAccessGuard::class );
$resolver = $container->get( TeacherGroupResolver::class );
$mode = '0';
$overrides = array();
$optionHook = 'pre_option_' . OptionName::StaffSubjectAccess->value;
$optionFilter = static function ( $value ) use ( &$mode ) { return $mode; };
$metaFilter = static function ( $value, int $id, string $key ) use ( &$overrides ) {
	return MetaKeys::StaffSubjects->value === $key && array_key_exists( $id, $overrides ) ? array( $overrides[ $id ] ) : $value;
};
$preview = array();
add_filter( $optionHook, $optionFilter, PHP_INT_MAX );
add_filter( 'get_user_metadata', $metaFilter, PHP_INT_MAX, 3 );
try {
	foreach ( $staff as $id => $row ) {
		$keys = array_values( array_intersect( $active, $row['assigned_subjects'] ?? array_keys( $row['subject_evidence'] ) ) );
		$mode = '0';
		$before = $resolver->idsFor( $id, false );
		$readBefore = array_values( array_filter( $before, fn( int $groupId ): bool => $guard->canTeachGroup( $groupId, $id, true ) ) );
		$writeBefore = array_values( array_filter( $before, fn( int $groupId ): bool => $guard->canWriteJournal( $groupId, $id, true ) ) );
		$mode = '1';
		$overrides[ $id ] = $keys;
		$after = $resolver->idsFor( $id, false );
		$readAfter = array_values( array_filter( $before, fn( int $groupId ): bool => $guard->canTeachGroup( $groupId, $id, true ) ) );
		$writeAfter = array_values( array_filter( $before, fn( int $groupId ): bool => $guard->canWriteJournal( $groupId, $id, true ) ) );
		$allowed = TeacherSubjectsService::filterKeys( $id, $active );
		$overrides[ $id ] = array();
		$revoked = $resolver->idsFor( $id, false );
		$readRevoked = array_values( array_filter( $before, fn( int $groupId ): bool => $guard->canTeachGroup( $groupId, $id, true ) ) );
		$writeRevoked = array_values( array_filter( $before, fn( int $groupId ): bool => $guard->canWriteJournal( $groupId, $id, true ) ) );
		$preview[] = array( 'user_id' => $id, 'proposed_subjects' => $keys, 'allowed_subjects' => $allowed, 'groups_before' => $before, 'groups_after' => $after, 'read_before' => $readBefore, 'read_after' => $readAfter, 'journal_before' => $writeBefore, 'journal_after' => $writeAfter, 'after_revocation' => array( 'groups' => $revoked, 'read' => $readRevoked, 'journal' => $writeRevoked ) );
		unset( $overrides[ $id ] );
	}
	$mode = '1';
	$adminPreview = array();
	foreach ( array_keys( $admins ) as $id ) {
		$adminPreview[] = array( 'user_id' => $id, 'allowed_subjects' => TeacherSubjectsService::filterKeys( $id, $active ) );
	}
} finally {
	remove_filter( $optionHook, $optionFilter, PHP_INT_MAX );
	remove_filter( 'get_user_metadata', $metaFilter, PHP_INT_MAX );
}

echo json_encode( array( 'enforcement_enabled' => $enabled, 'active_subjects' => $active, 'unrestricted_admin_ids' => array_keys( $admins ), 'staff' => array_values( $staff ), 'unresolved_assignments' => $unresolved, 'private_problems_to_review' => $privateProblems, 'policy_preview' => $preview, 'admin_policy_preview' => $adminPreview ), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR ) . PHP_EOL;
