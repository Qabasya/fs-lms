<?php
/**
 * Read-only dev profiler. Run: docker exec -i wp_app php < tests/smoke/profile-performance.php
 * Reports aggregate costs and SQL fingerprints; never exports profile values or identities.
 */

declare( strict_types=1 );

// Comparison mode runs on two disposable copies of the same DB, never the active site.
$compare = '1' === getenv( 'FS_LMS_BENCHMARK_COMPARE' );
if ( $compare && '1' !== getenv( 'FS_LMS_BENCHMARK_ISOLATED' ) ) {
	fwrite( STDERR, 'Comparison requires an isolated disposable WordPress/DB/cache copy.' . PHP_EOL );
	exit( 1 );
}
define( 'SAVEQUERIES', true );
$bootStarted = hrtime( true );
require $argv[1] ?? '/var/www/html/wp-load.php';

use Inc\Callbacks\Log\ManageLogsCallbacks;
use Inc\Contracts\ClockInterface;
use Inc\Contracts\LogEventDispatcherInterface;
use Inc\Core\Container;
use Inc\Enums\Access\UserRole;
use Inc\Enums\Access\Capability;
use Inc\DTO\Log\LogPageQueryDTO;
use Inc\Enums\Log\LogChannel;
use Inc\Services\Log\Pages\ManageLogView;
use Inc\Services\Log\Pages\ErrorLogPageProvider;
use Inc\Repositories\WPDBRepositories\Log\LogNameRepository;
use Inc\Services\Course\PassedWorksService;
use Inc\Services\Course\JournalService;
use Inc\Services\Course\GroupAccessGuard;
use Inc\Services\Course\TeacherGroupResolver;
use Inc\Services\Group\ProgramCompositionService;
use Inc\Services\Log\LogEventDispatcher;
use Inc\Services\Profile\DashboardService;
use Inc\Services\Profile\AdminAlertService;
use Inc\Services\Profile\LearnerService;
use Inc\Services\Profile\Learner\LearnerContextBuilder;
use Inc\Services\Profile\Learner\LearnerScheduleSection;
use Inc\Services\Profile\Learner\LearnerPerformanceSection;
use Inc\Services\Profile\Learner\LearnerCoursesSection;
use Inc\Services\Profile\Learner\LearnerRankingSection;
use Inc\Services\Profile\Learner\ExamCountdownSection;
use Inc\Services\Exam\LearnerExamsService;
use Inc\Services\Profile\ProfileViewResolver;
use Inc\Services\Profile\RankingAccessService;
use Inc\Services\Profile\SubjectRankingService;
use Inc\Services\Shared\WpClock;

/** Measures production read paths using a fixed, automatically selected dev cohort. */
final class ProfilePerformanceCheck {
	public function __construct( private readonly wpdb $database ) {}

	private function container(): Container {
		$container = new Container();
		$container->bind( ClockInterface::class, WpClock::class );
		$container->bind( LogEventDispatcherInterface::class, LogEventDispatcher::class );
		return $container;
	}

	/** Remove all literal values before grouping SQL; no SQL text leaves this process. */
	private function fingerprint( string $sql ): string {
		$sql = (string) preg_replace( "/'(?:[^'\\\\]|\\\\.)*'/s", '?', $sql );
		$sql = (string) preg_replace( '/\b\d+(?:\.\d+)?\b/', '?', $sql );
		return (string) preg_replace( '/\s+/', ' ', trim( $sql ) );
	}

	private function measure( string $scenario, string $cache, callable $operation ): array {
		$queryStart = count( $this->database->queries );
		$memory = memory_get_usage();
		memory_reset_peak_usage();
		$started = hrtime( true );
		$result = $operation();
		$elapsed = ( hrtime( true ) - $started ) / 1e6;
		$encodeStarted = hrtime( true );
		$json = (string) wp_json_encode( $result );
		$jsonBytes = strlen( $json );
		$encodeMs = ( hrtime( true ) - $encodeStarted ) / 1e6;
		$queries = array_slice( $this->database->queries, $queryStart );
		$duplicates = array();
		$shapes = array();
		foreach ( $queries as $query ) {
			$key = hash( 'sha256', $this->fingerprint( $query[0] ) );
			$duplicates[ $key ] = ( $duplicates[ $key ] ?? 0 ) + 1;
			preg_match_all( '/\b(?:FROM|JOIN)\s+`?([a-zA-Z0-9_]+)/i', $query[0], $tables );
			$shapes[ $key ] = array( 'tables' => array_values( array_unique( $tables[1] ) ), 'caller' => (string) ( $query[2] ?? '' ) );
		}
		arsort( $duplicates );
		$top = array();
		foreach ( array_slice( $duplicates, 0, 12, true ) as $key => $count ) {
			$top[] = array( 'count' => $count ) + $shapes[ $key ];
		}
		return array(
			'scenario' => $scenario, 'cache' => $cache,
			'ms' => round( $elapsed, 3 ), 'sql_count' => count( $queries ),
			'sql_ms' => round( array_sum( array_column( $queries, 1 ) ) * 1000, 3 ),
			'repeated_shapes' => array_values( array_filter( $duplicates, static fn( int $count ): bool => $count > 1 ) ),
			'query_shapes' => $top,
			'json_bytes' => $jsonBytes, 'gzip_bytes' => strlen( gzencode( $json, 6 ) ), 'encode_ms' => round( $encodeMs, 3 ),
			'peak_extra_bytes' => max( 0, memory_get_peak_usage() - $memory ),
		);
	}

	public function run(): array {
		// Only IDs and cohort sizes are read; names, logins and contact details are never selected.
		$cohort = $this->database->get_results(
			"SELECT p.wp_user_id AS user_id, p.id AS person_id, COUNT(DISTINCT gl.id) AS lessons
			 FROM {$this->database->prefix}fs_lms_persons p
			 JOIN {$this->database->prefix}fs_lms_student_records r ON r.student_person_id = p.id AND r.status = 'active'
			 LEFT JOIN {$this->database->prefix}fs_lms_group_lessons gl ON gl.group_id = r.group_id
			 WHERE p.wp_user_id IS NOT NULL GROUP BY p.id, p.wp_user_id ORDER BY lessons ASC, p.id ASC",
			ARRAY_A
		);
		$cases = array();
		if ( array() !== $cohort ) {
			$cases['learner_small'] = $cohort[0];
			$cases['learner_large'] = $cohort[ count( $cohort ) - 1 ];
		}
		foreach ( array( 'parent' => UserRole::FSParent->value, 'teacher' => UserRole::FSTeacher->value, 'office' => UserRole::FSOffice->value, 'admin' => 'administrator' ) as $label => $role ) {
			$ids = get_users( array( 'role' => $role, 'fields' => 'ID', 'number' => 1, 'orderby' => 'ID' ) );
			if ( array() !== $ids ) {
				$cases[ $label ] = array( 'user_id' => (int) $ids[0] );
			}
		}
		$metrics = array();
		foreach ( $cases as $label => $case ) {
			wp_set_current_user( (int) $case['user_id'] );
			for ( $run = 0; $run < 6; ++$run ) {
				$container = $this->container();
				$resolver = $container->get( ProfileViewResolver::class );
				$ctx = null;
				$cache = 0 === $run ? 'first_in_process' : 'warm_' . $run;
				$metrics[] = $this->measure( $label . ':context', $cache, function() use ( &$ctx, $resolver, $case ) { return $ctx = $resolver->context( (int) $case['user_id'] ); } );
				$metrics[] = $this->measure( $label . ':shell_config', $cache, fn(): array => $resolver->jsConfig( $ctx->wpUserId ) );
				if ( null !== $ctx->subjectPersonId && in_array( $ctx->role, array( UserRole::FSStudent, UserRole::FSParent ), true ) ) {
					$canStart = ! $ctx->readOnly && UserRole::FSStudent === $ctx->role && $ctx->personId === $ctx->subjectPersonId;
					$metrics[] = $this->measure( $label . ':profile', $cache, fn(): array => $container->get( LearnerService::class )->build( $ctx->subjectPersonId, $canStart )->toArray() );
					$metrics = array_merge( $metrics, $this->measureLearnerSections( $container, $label, $cache, $ctx->subjectPersonId, $canStart ) );
					if ( $ctx->readOnly ) {
						foreach ( array_unique( array_column( $ctx->children, 'personId' ) ) as $childId ) {
							if ( (int) $childId !== $ctx->subjectPersonId ) {
								$metrics[] = $this->measure( $label . ':other_child', $cache, fn(): array => $container->get( LearnerService::class )->build( $ctx->resolveSubjectPersonId( (int) $childId ), false )->toArray() );
								break;
							}
						}
					}
					$subjects = $container->get( RankingAccessService::class )->learnerSubjectsFor( $ctx->subjectPersonId );
					if ( UserRole::FSStudent === $ctx->role && array() !== $subjects ) {
						$metrics[] = $this->measure( $label . ':ranking', $cache, fn(): array => $container->get( SubjectRankingService::class )->buildForLearner( $ctx->subjectPersonId, $subjects[0]['key'] ) );
					}
				} elseif ( UserRole::FSOffice === $ctx->role || UserRole::FSTeacher === $ctx->role ) {
					$allGroups = user_can( $ctx->wpUserId, Capability::ManageLmsPlatform->value );
					$metrics[] = $this->measure( $label . ':dashboard', $cache, fn(): array => $container->get( DashboardService::class )->build( $ctx->wpUserId, $allGroups, false ) );
					if ( $allGroups ) {
						$metrics[] = $this->measure( $label . ':admin_alerts_standalone', $cache, fn(): array => $container->get( AdminAlertService::class )->forDashboard() );
					}
					$metrics[] = $this->measure( $label . ':missing_topics', $cache, fn(): array => $container->get( DashboardService::class )->missingTopics( $ctx->wpUserId, $allGroups ) );
					$visible = $container->get( TeacherGroupResolver::class )->idsFor( $ctx->wpUserId, $allGroups );
					if ( $visible ) {
						$groupId = (int) reset( $visible );
						$program = $container->get( ProgramCompositionService::class );
						$metrics[] = $this->measure( $label . ':activity_program_full', $cache, fn(): array => $program->getProgram( $groupId ) );
						$metrics[] = $this->measure( $label . ':activity_program_compact', $cache, fn(): array => $program->activityLessonChoices( $groupId ) );
						$journalGroup = $this->journalGroup( $container, $ctx->wpUserId, $visible );
						if ( null !== $journalGroup ) {
							$journal = $container->get( JournalService::class );
							// Alternate ordering rather than always warming cache with the full response first.
							$probes = array( 'journal_full' => fn(): array => $journal->forGroup( $journalGroup ), 'journal_month' => fn(): array => $journal->forMonth( $journalGroup ) );
							foreach ( $run % 2 ? array_reverse( $probes, true ) : $probes as $name => $operation ) {
								$metrics[] = $this->measure( $label . ':' . $name, $cache, $operation );
							}
						}
					}
					$metrics[] = $this->measure( $label . ':current_journal_group', $cache, fn(): ?int => $container->get( DashboardService::class )->currentJournalGroup( $ctx->wpUserId, $allGroups, $visible ) );
					$metrics[] = $this->measure( $label . ':current_works_group', $cache, fn(): ?int => $container->get( DashboardService::class )->currentWorksGroup( $ctx->wpUserId, $allGroups, $visible ) );
					$metrics[] = $this->measure( $label . ':works', $cache, fn(): array => $container->get( PassedWorksService::class )->feed( $ctx->wpUserId, $allGroups, 0, '', '', '', PassedWorksService::SORT_SUBMISSIONS ) );
				}
			}
		}
		if ( isset( $cases['admin'] ) && user_can( (int) $cases['admin']['user_id'], Capability::ManageLmsPlatform->value ) && user_can( (int) $cases['admin']['user_id'], Capability::Admin->value ) ) {
			wp_set_current_user( (int) $cases['admin']['user_id'] );
			$metrics = array_merge( $metrics, $this->measureLogs() );
		}
		return array( 'cohort_lesson_counts' => array_column( array_intersect_key( $cases, array_flip( array( 'learner_small', 'learner_large' ) ) ), 'lessons' ), 'metrics' => $metrics, 'summary' => $this->summarize( $metrics ) );
	}

	private function journalGroup( Container $container, int $userId, array $visible ): ?int {
		$guard = $container->get( GroupAccessGuard::class );
		$ids = array_values( array_filter( array_map( 'intval', $visible ), static fn( int $id ): bool => ! $guard->isSelfPacedGroup( $id ) && $guard->canManage( $id, $userId ) ) );
		if ( ! $ids ) { return null; }
		sort( $ids, SORT_NUMERIC );
		$placeholders = implode( ', ', array_fill( 0, count( $ids ), '%d' ) );
		// Select the largest authorized journal without loading its rows; same ordering on both copies.
		$largest = $this->database->get_var( $this->database->prepare( "SELECT group_id FROM {$this->database->prefix}fs_lms_group_lessons WHERE group_id IN ($placeholders) GROUP BY group_id ORDER BY COUNT(*) DESC, group_id ASC LIMIT 1", $ids ) );
		return null === $largest ? $ids[0] : (int) $largest;
	}

	/** Stable intersection of old/new APIs; copy this exact script to both isolated versions. */
	public function runComparable(): array {
		$cohort = $this->database->get_results(
			"SELECT p.wp_user_id AS user_id, COUNT(DISTINCT gl.id) AS lessons FROM {$this->database->prefix}fs_lms_persons p JOIN {$this->database->prefix}fs_lms_student_records r ON r.student_person_id = p.id AND r.status = 'active' LEFT JOIN {$this->database->prefix}fs_lms_group_lessons gl ON gl.group_id = r.group_id WHERE p.wp_user_id IS NOT NULL GROUP BY p.id,p.wp_user_id ORDER BY lessons ASC,p.id ASC", ARRAY_A );
		$cases = array();
		if ( $cohort ) { $cases['learner_small'] = $cohort[0]; $cases['learner_large'] = $cohort[ count( $cohort ) - 1 ]; }
		foreach ( array( 'parent' => UserRole::FSParent->value, 'teacher' => UserRole::FSTeacher->value, 'office' => UserRole::FSOffice->value, 'admin' => 'administrator' ) as $label => $role ) {
			$ids = get_users( array( 'role' => $role, 'fields' => 'ID', 'number' => 1, 'orderby' => 'ID' ) );
			if ( $ids ) { $cases[ $label ] = array( 'user_id' => (int) $ids[0] ); }
		}
		$metrics = array();
		$fixtures = array();
		foreach ( $cases as $label => $case ) {
			wp_set_current_user( (int) $case['user_id'] );
			for ( $run = 0; $run < 6; ++$run ) {
				$container = $this->container();
				$resolver = $container->get( ProfileViewResolver::class );
				$ctx = null;
				$cache = 0 === $run ? 'first_in_process' : 'warm_' . $run;
				$metrics[] = $this->measure( $label . ':context', $cache, function() use ( &$ctx, $resolver, $case ) { return $ctx = $resolver->context( (int) $case['user_id'] ); } );
				$fixtures[ $label ] = array( $ctx->wpUserId, $ctx->role->value, $ctx->subjectPersonId );
				$metrics[] = $this->measure( $label . ':shell_config', $cache, fn(): array => $resolver->jsConfig( $ctx->wpUserId ) );
				if ( null !== $ctx->subjectPersonId && in_array( $ctx->role, array( UserRole::FSStudent, UserRole::FSParent ), true ) ) {
					$canStart = ! $ctx->readOnly && UserRole::FSStudent === $ctx->role && $ctx->personId === $ctx->subjectPersonId;
					$metrics[] = $this->measure( $label . ':profile', $cache, fn(): array => $container->get( LearnerService::class )->build( $ctx->subjectPersonId, $canStart )->toArray() );
				} elseif ( UserRole::FSOffice === $ctx->role || UserRole::FSTeacher === $ctx->role ) {
					$allGroups = user_can( $ctx->wpUserId, Capability::ManageLmsPlatform->value );
					// Old DashboardService has no recordAttention flag; both versions allow null attention logger.
					$reflection = new ReflectionClass( DashboardService::class );
					$args = array_map( static fn( ReflectionParameter $param ) => 'attentionLog' === $param->getName() ? null : $container->get( $param->getType()->getName() ), $reflection->getConstructor()->getParameters() );
					$dashboard = $reflection->newInstanceArgs( $args );
					$metrics[] = $this->measure( $label . ':dashboard_without_attention_write', $cache, fn(): array => $dashboard->build( $ctx->wpUserId, $allGroups ) );
					$visible = $container->get( TeacherGroupResolver::class )->idsFor( $ctx->wpUserId, $allGroups );
					$groupId = $this->journalGroup( $container, $ctx->wpUserId, $visible );
					if ( null !== $groupId ) {
						$fixtures[ $label ][] = $groupId;
						$journal = $container->get( JournalService::class );
						$metrics[] = $this->measure( $label . ':journal_default', $cache, fn(): array => method_exists( $journal, 'forMonth' ) ? $journal->forMonth( $groupId ) : $journal->forGroup( $groupId ) );
					}
				}
			}
		}
		if ( isset( $cases['admin'] ) && user_can( (int) $cases['admin']['user_id'], Capability::ManageLmsPlatform->value ) && user_can( (int) $cases['admin']['user_id'], Capability::Admin->value ) ) {
			wp_set_current_user( (int) $cases['admin']['user_id'] );
			$metrics = array_merge( $metrics, $this->measureComparableLogs() );
		}
		// Ephemeral HMAC ensures the same roles, children and journal groups are used without emitting identifiers.
		$key = getenv( 'FS_LMS_BENCHMARK_COHORT_KEY' );
		return array( 'cohort_lesson_counts' => array_column( array_intersect_key( $cases, array_flip( array( 'learner_small', 'learner_large' ) ) ), 'lessons' ), 'cohort_signature' => $key ? hash_hmac( 'sha256', (string) wp_json_encode( $fixtures ), $key ) : null, 'metrics' => $metrics, 'summary' => $this->summarize( $metrics ) );
	}


	/** The old client always requested filter dictionaries, the new one only on entry. */
	private function measureComparableLogs(): array {
		$metrics = array();
		$previous = $_POST;
		$_POST = array();
		try {
			$channels = array( 'auth' => LogChannel::Auth, 'actions' => LogChannel::EntityAudit, 'enrollment' => LogChannel::EnrollmentAudit, 'attention' => null, 'errors' => LogChannel::Errors );
			$supportsOptions = property_exists( LogPageQueryDTO::class, 'includeOptions' );
			foreach ( $channels as $label => $channel ) {
				foreach ( array( 'entry' => 1, 'next_page' => 2 ) as $scenario => $page ) {
					$args = array( $page, 50, 'id', 'DESC', '', '' );
					if ( $supportsOptions ) {
						$args['includeOptions'] = 1 === $page;
					}
					$query = new LogPageQueryDTO( ...$args );
					for ( $run = 0; $run < 6; ++$run ) {
						$container = $this->container();
						$cache = 0 === $run ? 'first_in_process' : 'warm_' . $run;
						$metrics[] = $this->measure( 'log_' . $label . ':' . $scenario, $cache, function() use ( $container, $channel, $query, $supportsOptions, $page ): array {
							if ( LogChannel::Errors === $channel ) {
								// Use the actual row projector from the respective checkout, without terminating via wp_send_json.
								$data = $container->get( ErrorLogPageProvider::class )->data( $query, 'POST' );
								$callback = $container->get( ManageLogsCallbacks::class );
								$project = new ReflectionMethod( $callback, 'row' );
								$batch = 2 === $project->getNumberOfParameters();
								$users = $batch ? $container->get( LogNameRepository::class )->users( array_column( $data['error_rows'], 'userId' ) ) : array();
								return array( 'total' => $data['error_total'], 'codes' => $supportsOptions && 1 !== $page ? null : $data['error_codes'], 'rows' => array_map( static fn( $row ) => $batch ? $project->invoke( $callback, $row, $users ) : $project->invoke( $callback, $row ), $data['error_rows'] ) );
							}
							$view = $container->get( ManageLogView::class );
							$data = null === $channel ? $view->attention( $query ) : $view->data( $channel, $query );
							if ( $supportsOptions && 1 !== $page ) {
								$data['options'] = null;
							}
							return $data;
						} );
					}
				}
			}
		} finally {
			$_POST = $previous;
		}
		return $metrics;
	}

	/** Warm section probes on a shared context, not additive to full profile timings. */
	private function measureLearnerSections( Container $container, string $label, string $cache, int $personId, bool $canStart ): array {
		$ctx = null;
		$facts = array();
		$grades = array();
		$schedule = $container->get( LearnerScheduleSection::class );
		$performance = $container->get( LearnerPerformanceSection::class );
		$metrics = array();
		$metrics[] = $this->measure( $label . ':learner_data', $cache, function() use ( &$ctx, $container, $personId ) {
			return $ctx = $container->get( LearnerContextBuilder::class )->build( $personId );
		} );
		$metrics[] = $this->measure( $label . ':submission_facts', $cache, function() use ( &$facts, $schedule, $ctx, $personId ): array {
			return $facts = $schedule->submissionFacts( $ctx, $personId );
		} );
		$metrics[] = $this->measure( $label . ':grades', $cache, function() use ( &$grades, $performance, $ctx, $personId, $facts ): array {
			return $grades = $performance->grades( $ctx, $personId, $facts );
		} );
		$metrics[] = $this->measure( $label . ':deadlines', $cache, fn(): array => $schedule->deadlines( $ctx, $personId, $facts ) );
		$metrics[] = $this->measure( $label . ':work_overview', $cache, fn(): array => $schedule->workOverview( $ctx, $personId, 4, $facts ) );
		$metrics[] = $this->measure( $label . ':attendance', $cache, fn(): array => $performance->attendance( $ctx, $personId, $grades ) );
		$metrics[] = $this->measure( $label . ':courses', $cache, fn(): array => $container->get( LearnerCoursesSection::class )->buildCourses( $ctx->groups, $ctx->rawRows, $ctx->lessonMap, $ctx->roomNames, $personId, $canStart ) );
		$metrics[] = $this->measure( $label . ':upcoming_exams', $cache, fn(): array => $container->get( LearnerExamsService::class )->upcomingEvents( $personId ) );
		$metrics[] = $this->measure( $label . ':latest_exam_result', $cache, fn(): ?array => $container->get( LearnerExamsService::class )->latestApprovedResultCard( $personId ) );
		$groups = array_filter( $ctx->groups, static fn( array $group ): bool => empty( $group['is_shared'] ) && empty( $group['self_paced_course_id'] ) );
		$metrics[] = $this->measure( $label . ':ranking_tiles', $cache, fn(): array => $container->get( LearnerRankingSection::class )->forGroups( $personId, $groups, $ctx->now ) );
		$metrics[] = $this->measure( $label . ':exam_countdown', $cache, fn(): array => $container->get( ExamCountdownSection::class )->forGroups( $groups, $ctx->now ) );
		return $metrics;
	}

	/** Read the same page both with and without dictionaries, plus the deeper and date-filtered paths. */
	private function measureLogs(): array {
		$metrics = array();
		$previous = $_POST;
		$_POST = array();
		try {
			$channels = array( 'auth' => LogChannel::Auth, 'actions' => LogChannel::EntityAudit, 'enrollment' => LogChannel::EnrollmentAudit, 'attention' => null, 'errors_provider' => LogChannel::Errors );
			$queries = array(
				'page1' => new LogPageQueryDTO( 1, 50, 'id', 'DESC', '', '' ),
				'page2_with_options' => new LogPageQueryDTO( 2, 50, 'id', 'DESC', '', '' ),
				'page2_without_options' => new LogPageQueryDTO( 2, 50, 'id', 'DESC', '', '', includeOptions: false ),
				'deep' => new LogPageQueryDTO( 20, 50, 'created_at', 'DESC', '', '', includeOptions: false ),
				'date_filtered' => new LogPageQueryDTO( 1, 50, 'created_at', 'DESC', gmdate( 'Y-m-d', strtotime( '-30 days' ) ), gmdate( 'Y-m-d' ), includeOptions: false ),
			);
			foreach ( $channels as $label => $channel ) {
				foreach ( $queries as $scenario => $query ) {
					for ( $run = 0; $run < 6; ++$run ) {
						$container = $this->container();
						$cache = 0 === $run ? 'first_in_process' : 'warm_' . $run;
						$metrics[] = $this->measure( 'log_' . $label . ':' . $scenario, $cache, function() use ( $container, $channel, $query ): array {
							if ( LogChannel::Errors === $channel ) {
								// Provider + name projection; its JSON size is not the final AJAX error response.
								$data = $container->get( ErrorLogPageProvider::class )->data( $query, 'POST' );
								$data['names'] = $container->get( LogNameRepository::class )->users( array_column( $data['error_rows'], 'userId' ) );
								return $data;
							}
							$view = $container->get( ManageLogView::class );
							$data = null === $channel ? $view->attention( $query ) : $view->data( $channel, $query );
							if ( ! $query->includeOptions ) {
								$data['options'] = null;
							}
							return $data;
						} );
					}
				}
			}
		} finally {
			$_POST = $previous;
		}
		return $metrics;
	}

	private function summarize( array $metrics ): array {
		$grouped = array();
		foreach ( $metrics as $metric ) {
			$grouped[ $metric['scenario'] ][] = $metric;
		}
		$summary = array();
		foreach ( $grouped as $scenario => $runs ) {
			$warm = array_slice( $runs, 1 );
			$row = array( 'scenario' => $scenario, 'first' => array(), 'warm_median' => array() );
			foreach ( array( 'ms', 'sql_count', 'sql_ms', 'json_bytes', 'gzip_bytes', 'encode_ms', 'peak_extra_bytes' ) as $field ) {
				$row['first'][ $field ] = $runs[0][ $field ];
				$values = array_column( $warm, $field );
				sort( $values );
				$row['warm_median'][ $field ] = count( $values ) === 5 ? $values[2] : null;
			}
			$summary[] = $row;
		}
		return $summary;
	}

}

try {
	$check = new ProfilePerformanceCheck( $GLOBALS['wpdb'] );
	// WordPress leaves the flag null when no external cache drop-in is loaded.
	// Normalize it to a JSON boolean; the comparison still rejects true.
	$report = array( 'bootstrap_ms' => round( ( hrtime( true ) - $bootStarted ) / 1e6, 3 ), 'php_version' => PHP_VERSION, 'plugin_version' => FS_LMS_VERSION, 'external_object_cache' => (bool) wp_using_ext_object_cache() ) + ( $compare ? $check->runComparable() : $check->run() );
	echo wp_json_encode( $report, JSON_PRETTY_PRINT ) . PHP_EOL;
} catch ( Throwable $error ) {
	fwrite( STDERR, get_class( $error ) . PHP_EOL );
	exit( 1 );
}
