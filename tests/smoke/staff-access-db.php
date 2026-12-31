<?php
/**
 * WordPress role capabilities and group/substitution policy on real MariaDB.
 * Run only on a development stand: docker exec -i wp_app php < tests/smoke/staff-access-db.php
 * No account, role, group or grade is modified; fixtures are connection-local temporary tables.
 */
declare( strict_types=1 );

require $argv[1] ?? '/var/www/html/wp-load.php';

use Inc\Core\Container;
use Inc\Contracts\ClockInterface;
use Inc\Contracts\LogEventDispatcherInterface;
use Inc\Enums\Access\UserRole;
use Inc\Enums\Course\AccessMode;
use Inc\Enums\Course\GroupType;
use Inc\Enums\Settings\TableName;
use Inc\Enums\Settings\OptionName;
use Inc\Enums\Wp\MetaKeys;
use Inc\DTO\Course\GroupLessonDTO;
use Inc\DTO\Enrollment\StudentRecordInputDTO;
use Inc\Repositories\WPDBRepositories\GroupsRepository;
use Inc\Repositories\WPDBRepositories\StudentRecordRepository;
use Inc\Repositories\WPDBRepositories\GroupLessonRepository;
use Inc\Services\Group\GroupModeService;
use Inc\Services\Course\GroupAccessGuard;
use Inc\Services\Course\TeacherGroupResolver;
use Inc\Services\Course\TeacherSubjectsService;
use Inc\Services\Log\LogEventDispatcher;
use Inc\Services\Shared\WpClock;

/** Test only the process-local capability map of a real WP account and isolated SQL fixtures. */
final class StaffAccessDatabaseCheck {
	private array $caps = array();

	public function __construct( private readonly wpdb $database ) {}

	private function expect( string $name, mixed $expected, mixed $actual ): void {
		if ( $expected !== $actual ) {
			throw new RuntimeException( 'FAIL: ' . $name );
		}
		echo 'PASS: ' . $name . PHP_EOL;
	}

	private function roles( string ...$roles ): void {
		$this->caps = array();
		foreach ( $roles as $name ) {
			$role = get_role( $name );
			if ( null === $role ) {
				throw new RuntimeException( 'Missing role: ' . $name );
			}
			$this->caps = array_merge( $this->caps, $role->capabilities );
		}
	}

	private function insert( string $table, array $row ): void {
		if ( false === $this->database->insert( $table, $row ) ) {
			throw new RuntimeException( 'Fixture insertion failed: ' . $this->database->last_error );
		}
	}

	public function run(): void {
		if ( is_multisite() ) {
			throw new RuntimeException( 'Run on a single-site development stand.' );
		}
		$accounts = get_users( array( 'fields' => 'ID', 'number' => 1 ) );
		$actor = (int) ( $accounts[0] ?? 0 );
		if ( $actor <= 0 ) {
			throw new RuntimeException( 'Stand must contain a WordPress account.' );
		}
		$other = 1 === $actor ? 2 : 1;
		$prefix = $this->database->prefix;
		$temporary = 'staff_probe_' . bin2hex( random_bytes( 4 ) ) . '_';
		$tables = array( TableName::Groups, TableName::Substitutions, TableName::StudentRecords, TableName::GroupLessons );
		$created = array();
		$filter = fn( array $caps, array $required, array $args, WP_User $user ): array => (int) $user->ID === $actor ? $this->caps : $caps;
		// The synthetic "probe" subject is not assigned to a real account. Keep this
		// isolated role/schema test independent from the persisted subject policy.
		$subjectFilter = static fn(): string => '0';
		$subjectHook = 'pre_option_' . OptionName::StaffSubjectAccess->value;
		add_filter( $subjectHook, $subjectFilter, PHP_INT_MAX );
		try {
			foreach ( $tables as $table ) {
				$name = $temporary . $table->value;
				if ( false === $this->database->query( $this->database->prepare( 'CREATE TEMPORARY TABLE %i LIKE %i', $name, $prefix . $table->value ) ) ) {
					throw new RuntimeException( 'Temporary table creation failed: ' . $this->database->last_error );
				}
				$created[] = $name;
			}
			// Repository constructors capture table names. Restore the WP prefix before any role checks.
			$this->database->prefix = $temporary;
			try {
				$container = new Container();
				$container->bind( ClockInterface::class, WpClock::class );
				$container->bind( LogEventDispatcherInterface::class, LogEventDispatcher::class );
				$guard = $container->get( GroupAccessGuard::class );
				$resolver = $container->get( TeacherGroupResolver::class );
				$groupRepo = new GroupsRepository( $this->database );
				$recordRepo = new StudentRecordRepository( $this->database );
				$lessonRepo = new GroupLessonRepository( $this->database );
			} finally {
				$this->database->prefix = $prefix;
			}

			$groups = $temporary . TableName::Groups->value;
			$substitutions = $temporary . TableName::Substitutions->value;
			foreach ( array( 1 => $actor, 2 => $other, 3 => $other, 4 => $other, 5 => $other, 6 => $actor, 7 => $actor, 8 => $actor, 9 => $actor ) as $id => $owner ) {
				$this->insert( $groups, array(
					'id' => $id, 'teacher_id' => $owner, 'name' => 'Probe ' . $id,
					'subject_key' => 'probe', 'academic_period_id' => 'probe',
					'course_id' => 1, 'self_paced_course_id' => 9 === $id ? 1 : null,
					'access_mode' => 9 === $id ? 'open' : 'scheduled',
				) );
			}
			$today = new DateTimeImmutable( (string) $this->database->get_var( 'SELECT CURDATE()' ) );
			foreach ( array( 3 => array( $other, $actor, -2, 2 ), 4 => array( $other, $actor, 7, 9 ), 5 => array( $other, $actor, -9, -7 ), 6 => array( $actor, $other, -2, 2 ), 7 => array( $actor, $other, -9, -7 ), 8 => array( $actor, $other, 7, 9 ) ) as $groupId => [ $owner, $cover, $from, $to ] ) {
				$this->insert( $substitutions, array(
					'group_id' => $groupId, 'original_teacher_id' => $owner, 'substitute_teacher_id' => $cover,
					'valid_from' => $today->modify( sprintf( '%+d days', $from ) )->format( 'Y-m-d' ),
					'valid_to' => $today->modify( sprintf( '%+d days', $to ) )->format( 'Y-m-d' ),
				) );
			}
			add_filter( 'user_has_cap', $filter, PHP_INT_MAX, 4 );
			$this->roles( UserRole::FSTeacher->value );
			$this->expect( 'own group is readable and writable', array( true, true ), array( $guard->canManage( 1, $actor, true ), $guard->canWriteJournal( 1, $actor, true ) ) );
			$this->expect( 'foreign group is inaccessible', array( false, false ), array( $guard->canManage( 2, $actor, true ), $guard->canWriteJournal( 2, $actor, true ) ) );
			$this->expect( 'active substitute can read and write', array( true, true ), array( $guard->canManage( 3, $actor, true ), $guard->canWriteJournal( 3, $actor, true ) ) );
			$this->expect( 'upcoming substitute can read only', array( true, false ), array( $guard->canManage( 4, $actor, true ), $guard->canWriteJournal( 4, $actor, true ) ) );
			$this->expect( 'expired substitute loses access', array( false, false ), array( $guard->canManage( 5, $actor, true ), $guard->canWriteJournal( 5, $actor, true ) ) );
			$this->expect( 'covered original teacher reads only', array( true, false ), array( $guard->canManage( 6, $actor, true ), $guard->canWriteJournal( 6, $actor, true ) ) );
			$this->expect( 'original teacher regains write after coverage', true, $guard->canWriteJournal( 7, $actor, true ) );
			$this->expect( 'future coverage does not remove original write yet', true, $guard->canWriteJournal( 8, $actor, true ) );
			$this->expect( 'self-paced group is not an attendance journal', false, $guard->canWriteJournal( 9, $actor, true ) );
			$this->expect( 'teacher cannot assign course', false, $guard->canPlanGroup( 1, $actor ) );
			$ids = $resolver->idsFor( $actor, false );
			sort( $ids );
			$this->expect( 'teacher group list includes active and future but not expired coverage', array( 1, 3, 4, 6, 7, 8, 9 ), $ids );

			$this->roles( UserRole::FSMethodist->value );
			$this->expect( 'methodist plans assigned but not foreign group', array( true, false ), array( $guard->canPlanGroup( 1, $actor ), $guard->canPlanGroup( 2, $actor ) ) );
			$this->expect( 'methodist alone cannot conduct or write as teacher', array( false, false ), array( $guard->canTeachGroup( 1, $actor, true ), $guard->canWriteJournal( 1, $actor, true ) ) );

			$this->roles( UserRole::FSTeacher->value, UserRole::FSOffice->value, UserRole::FSMethodist->value );
			$this->expect( 'combined staff roles: foreign group remains inaccessible in teacher zone', array( false, false ), array( $guard->canManage( 2, $actor, true ), $guard->canWriteJournal( 2, $actor, true ) ) );
			$this->expect( 'combined staff roles: office write remains available', array( true, true ), array( $guard->canManage( 2, $actor ), $guard->canWriteJournal( 2, $actor ) ) );
			$this->expect( 'combined staff roles: covered original teacher remains read-only in teacher zone', false, $guard->canWriteJournal( 6, $actor, true ) );
			$this->roles( 'administrator', UserRole::FSTeacher->value, UserRole::FSMethodist->value );
			$this->expect( 'WP administrator can plan a foreign group outside teacher zone', true, $guard->canPlanGroup( 2, $actor ) );
			$this->expect( 'WP administrator still cannot write a foreign group in teacher zone', false, $guard->canWriteJournal( 2, $actor, true ) );
			// These fixtures exercise the actual migrated schema without touching existing records.
			// The roster capacity query also resolves the group table dynamically.
			$this->database->prefix = $temporary;
			$now = $today->format( 'Y-m-d' ) . ' 12:00:00';
			$records = $temporary . TableName::StudentRecords->value;
			$lessons = $temporary . TableName::GroupLessons->value;
			$this->insert( $records, array( 'student_person_id' => 101, 'parent_person_id' => 201, 'group_id' => 1, 'enrolled_at' => $now ) );
			foreach ( array( 101 => 1, 102 => 1, 103 => 2 ) as $id => $groupId ) {
				$this->insert( $lessons, array( 'id' => $id, 'group_id' => $groupId, 'scheduled_at' => $now, 'broadcast_url' => 'https://example.test/stream' ) );
			}
			$mode = new GroupModeService( $groupRepo, $recordRepo );
			$meetings = '[{"day":"mon","start":"16:00","end":"17:00"}]';
			$this->expect( 'fixed individual type saved with its schedule', true, $mode->change( 1, AccessMode::Individual, GroupType::IndividualFixed, array( 'meetings' => $meetings ) ) );
			$this->expect( 'fixed individual type survives storage round trip', GroupType::IndividualFixed, GroupType::fromGroup( $groupRepo->findById( 1 ) ) );
			$this->expect( 'fixed individual filter returns exact group', array( 1 ), array_map( static fn( $g ): int => (int) $g->id, $groupRepo->findByFilters( 'probe', type: GroupType::IndividualFixed ) ) );
			try {
				$mode->inTransaction( fn() => $recordRepo->create( new StudentRecordInputDTO( studentPersonId: 102, parentPersonId: 202, groupId: 1, status: 'active', enrolledAt: $now, createdAt: $now, updatedAt: $now, snapshotLastName: 'Probe', snapshotFirstName: 'Student' ) ) );
				throw new RuntimeException( 'FAIL: individual group accepted a second student' );
			} catch ( DomainException ) {
				$this->expect( 'fixed individual group still rejects a second active student', 1, $recordRepo->countActiveByGroup( 1 ) );
			}
			$this->expect( 'floating mode restored', true, $mode->change( 1, AccessMode::Individual, GroupType::Individual ) );
			$this->expect( 'floating mode does not delete scheduled lessons', array( $now, $now ), $this->database->get_col( $this->database->prepare( 'SELECT scheduled_at FROM %i WHERE group_id = 1 ORDER BY id', $lessons ) ) );
			$lesson = GroupLessonDTO::fromArray( array( 'id' => 101, 'group_id' => 1, 'position' => 1, 'scheduled_at' => $now ) );
			$this->expect( 'disable broadcast for the whole session', true, $lessonRepo->setBroadcastDisabled( $lesson, true ) );
			$this->expect( 'shared session topics are disabled but foreign group is unchanged', array( 1, 1, 0 ), array_map( 'intval', $this->database->get_col( $this->database->prepare( 'SELECT broadcast_disabled FROM %i ORDER BY id', $lessons ) ) ) );
			$this->expect( 'enable broadcast again', true, $lessonRepo->setBroadcastDisabled( $lesson, false ) );
			$this->expect( 'original broadcast URLs remain intact', array_fill( 0, 3, 'https://example.test/stream' ), $this->database->get_col( $this->database->prepare( 'SELECT broadcast_url FROM %i ORDER BY id', $lessons ) ) );
			foreach ( array( 104 => $now, 105 => $now, 106 => '2026-12-31 16:00:00' ) as $id => $at ) {
				$this->insert( $lessons, array( 'id' => $id, 'group_id' => 1, 'kind' => 'individual', 'extra_key' => 'extra-test', 'scheduled_at' => $at ) );
			}
			$extra = GroupLessonDTO::fromArray( array( 'id' => 104, 'group_id' => 1, 'position' => 0, 'kind' => 'individual', 'extra_key' => 'extra-test', 'scheduled_at' => $now ) );
			$this->expect( 'disable broadcast for the additional session', true, $lessonRepo->setBroadcastDisabled( $extra, true ) );
			$this->expect( 'rescheduled extra sibling keeps its broadcast', array( 1, 1, 0 ), array_map( 'intval', $this->database->get_col( $this->database->prepare( 'SELECT broadcast_disabled FROM %i WHERE extra_key = %s ORDER BY id', $lessons, 'extra-test' ) ) ) );
			$this->database->prefix = $prefix;
			if ( '' !== $this->database->last_error ) {
				throw new RuntimeException( 'Database error: ' . $this->database->last_error );
			}

			// Use the audited real teacher and persisted policy against isolated groups.
			// No actual account, subject assignment, group or substitution is changed.
			remove_filter( $subjectHook, $subjectFilter, PHP_INT_MAX );
			remove_filter( 'user_has_cap', $filter, PHP_INT_MAX );
			if ( TeacherSubjectsService::enforcementEnabled() && array( 'inf_oge' ) === TeacherSubjectsService::assignedSubjectKeys( 2 )
				&& array( UserRole::FSTeacher->value ) === (array) ( get_userdata( 2 )->roles ?? array() ) ) {
				foreach ( array( 10 => array( 2, 'inf_oge' ), 11 => array( 2, 'inf_ege' ), 12 => array( 1, 'inf_ege' ), 13 => array( 1, 'inf_oge' ), 14 => array( 1, 'inf_oge' ) ) as $id => [ $owner, $subject ] ) {
					$this->insert( $groups, array( 'id' => $id, 'teacher_id' => $owner, 'name' => 'Subject probe ' . $id, 'subject_key' => $subject, 'academic_period_id' => 'probe', 'course_id' => 1, 'access_mode' => 'scheduled' ) );
				}
				foreach ( array( 12, 13 ) as $id ) {
					$this->insert( $substitutions, array( 'group_id' => $id, 'original_teacher_id' => 1, 'substitute_teacher_id' => 2, 'valid_from' => $today->modify( '-2 days' )->format( 'Y-m-d' ), 'valid_to' => $today->modify( '+2 days' )->format( 'Y-m-d' ) ) );
				}
				$idsForTeacher = static function () use ( $resolver ): array {
					$ids = $resolver->idsFor( 2, false );
					sort( $ids );
					return $ids;
				};
				$this->expect( 'enforced subject scope includes only own and substituted OGE groups', array( 10, 13 ), $idsForTeacher() );
				foreach ( array( 10 => true, 11 => false, 12 => false, 13 => true, 14 => false ) as $id => $allowed ) {
					$this->expect( 'enforced subject scope: read and journal write for fixture ' . $id, array( $allowed, $allowed ), array( $guard->canManage( $id, 2, true ), $guard->canWriteJournal( $id, 2, true ) ) );
				}
				$subjects = array( 'inf_oge', 'inf_ege' );
				$metaFilter = static function ( $value, int $id, string $key ) use ( &$subjects ) {
					return 2 === $id && MetaKeys::StaffSubjects->value === $key ? array( $subjects ) : $value;
				};
				add_filter( 'get_user_metadata', $metaFilter, PHP_INT_MAX, 3 );
				try {
					$this->expect( 'second subject opens assigned groups only', array( 10, 11, 12, 13 ), $idsForTeacher() );
					$this->expect( 'second subject permits active substitute journal', true, $guard->canWriteJournal( 12, 2, true ) );
					$subjects = array();
					$this->expect( 'revoking subjects empties assigned group list', array(), $idsForTeacher() );
					$this->expect( 'revocation blocks direct read and write despite existing assignment', array( false, false, false, false ), array( $guard->canManage( 10, 2, true ), $guard->canWriteJournal( 10, 2, true ), $guard->canManage( 13, 2, true ), $guard->canWriteJournal( 13, 2, true ) ) );
				} finally {
					remove_filter( 'get_user_metadata', $metaFilter, PHP_INT_MAX );
				}
				$this->expect( 'persisted subject assignment remains unchanged', array( 'inf_oge' ), TeacherSubjectsService::assignedSubjectKeys( 2 ) );
				$this->expect( 'administrator can read both subjects', array( 'inf_oge', 'inf_ege' ), TeacherSubjectsService::filterKeys( 1, array( 'inf_oge', 'inf_ege' ) ) );
			} else {
				echo "SKIP: audited teacher subject assignment is not present.\n";
			}
		} finally {
			remove_filter( $subjectHook, $subjectFilter, PHP_INT_MAX );
			remove_filter( 'user_has_cap', $filter, PHP_INT_MAX );
			$this->database->prefix = $prefix;
			foreach ( array_reverse( $created ) as $name ) {
				$this->database->query( $this->database->prepare( 'DROP TEMPORARY TABLE IF EXISTS %i', $name ) );
			}
		}
	}
}

( new StaffAccessDatabaseCheck( $GLOBALS['wpdb'] ) )->run();
