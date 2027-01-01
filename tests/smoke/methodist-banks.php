<?php
/**
 * Read-only bank acceptance on the local, explicitly prepared QA fixtures.
 * PowerShell: Get-Content -Raw tests/smoke/methodist-banks.php | docker exec -i wp_app php
 */
declare( strict_types=1 );

use Inc\Contracts\ClockInterface;
use Inc\Contracts\LogEventDispatcherInterface;
use Inc\Core\Container;
use Inc\Services\Course\CourseBuilderService;
use Inc\Services\Log\LogEventDispatcher;
use Inc\Services\Shared\WpClock;

require '/var/www/html/wp-load.php';

if ( PHP_SAPI !== 'cli' || 'http://localhost:8080' !== home_url() ) {
	throw new RuntimeException( 'Local QA stand only.' );
}
$course_id = (int) ( getenv( 'FS_LMS_QA_COURSE' ) ?: 786 );
$shared_id = (int) ( getenv( 'FS_LMS_QA_SHARED_COURSE' ) ?: 783 );
$legacy_id = (int) ( getenv( 'FS_LMS_QA_LEGACY_LESSON' ) ?: 784 );
$other_id  = (int) ( getenv( 'FS_LMS_QA_OTHER_LESSON' ) ?: 785 );
$assert = static function ( bool $ok, string $test ): void {
	if ( ! $ok ) {
		throw new RuntimeException( 'FAIL: ' . $test );
	}
	echo 'PASS: ' . $test . PHP_EOL;
};
foreach ( array( $course_id, $shared_id, $legacy_id, $other_id ) as $id ) {
	$post = get_post( $id );
	if ( ! $post || 'draft' !== $post->post_status || ! str_starts_with( $post->post_title, 'QA ' ) ) {
		throw new RuntimeException( 'Explicit QA draft fixtures are required.' );
	}
}

$container = new Container();
$container->bind( ClockInterface::class, WpClock::class );
$container->bind( LogEventDispatcherInterface::class, LogEventDispatcher::class );
$builder = $container->get( CourseBuilderService::class );
wp_set_current_user( (int) get_post( $course_id )->post_author );
$tree = $builder->buildTree( $course_id );
$shared = $builder->buildTree( $shared_id );
$lesson = $tree['modules'][0]['lessons'][0];
$lesson_id = (int) $lesson['id'];
$work_id = (int) $lesson['steps'][1]['payload']['ref'];
$subject = $tree['subject_key'];
$other_subject = Inc\Services\Subject\PostTypeResolver::subjectFromLessonPostType( get_post( $other_id )->post_type );
$assert( $shared['subject_key'] === $subject && $other_subject !== $subject && $lesson['title'] === get_post( $other_id )->post_title, 'same-title materials have different subjects' );

$bank = static function ( string $kind, string $key, string $search = '', string $status = '', int $page = 1, array $filters = array(), string $type = '' ) use ( $builder, $subject, $other_subject ): array {
	$started = microtime( true );
	$result = $builder->bankCatalog( $kind, $key, $search, $status, $page, $filters, $type, array( $subject, $other_subject ) );
	printf( 'TIME: %s %s page %d %.3fs (%d rows)%s', $kind, $key, $page, microtime( true ) - $started, count( $result['rows'] ), PHP_EOL );
	return $result;
};
$lookup = static fn( array $result, int $id ): ?array => array_column( $result['rows'], null, 'id' )[ $id ] ?? null;

$lessons = $bank( 'lesson', '__all__', $lesson['title'], 'draft' );
$assert( 2 === $lessons['total'] && null !== $lookup( $lessons, $other_id ), 'all-subject search finds both same-title lessons' );
$assert( array( $lesson_id ) === array_column( $bank( 'lesson', $subject, $lesson['title'], 'draft', 1, array( 'course' => $shared_id ) )['rows'], 'id' ), 'course filter uses actual shared lesson identity' );
$assert( 0 === $bank( 'lesson', $subject, $lesson['title'], 'publish' )['total'], 'status filter excludes the draft' );
$assert( 0 === $bank( 'lesson', $subject, 'QA no matching lesson 31.12' )['total'], 'empty search result' );
$row = $lookup( $lessons, $lesson_id );
$assert( 3 === count( $row['origins'] ) && 2 === count( array_filter( $row['origins'], static fn( array $path ): bool => $shared_id === $path['course_id'] ) ), 'three lesson origins include two modules of the shared course' );
$assert( empty( $lookup( $lessons, $other_id )['origins'][0]['course_id'] ), 'detached lesson has no fabricated course' );

$works = $bank( 'work', $subject, '', '', 1, array( 'course' => $shared_id, 'lesson' => $lesson_id ), 'practice' );
$assert( array( $work_id ) === array_column( $works['rows'], 'id' ) && 3 === count( $works['rows'][0]['origins'] ), 'work filters retain every usage path' );
$assert( 0 === $bank( 'work', $subject, '', '', 1, array( 'course' => $shared_id, 'lesson' => $lesson_id ), 'homework' )['total'], 'work type filter excludes different types' );
$tasks = $bank( 'task', $subject, '', '', 1, array( 'course' => $shared_id, 'lesson' => $lesson_id, 'work' => $work_id ) );
$assert( 1 === $tasks['total'], 'dependent task filters identify one QA task' );
$task_id = (int) $tasks['rows'][0]['id'];
$legacy = array_values( array_filter( $tasks['rows'][0]['origins'], static fn( array $path ): bool => $legacy_id === (int) ( $path['lesson_id'] ?? 0 ) ) );
$assert( 1 === count( $legacy ) && empty( $legacy[0]['work_id'] ), 'historic direct reference has a lesson path without a fabricated work' );
$assert( 0 === $bank( 'task', $subject, '', '', 1, array( 'course' => $shared_id, 'lesson' => $legacy_id, 'work' => $work_id ) )['total'], 'filters must match a single path, not two different usages' );
$assert( null === $lookup( $bank( 'task', $other_subject, get_post( $task_id )->post_title ), $task_id ), 'subject filter excludes tagged foreign task' );

$first = $bank( 'task', $other_subject, '', 'publish' );
$second = $bank( 'task', $other_subject, '', 'publish', 2 );
$assert( $first['total'] > 50 && $first['has_more'] && $first['total'] === $second['total'] && 50 === count( $first['rows'] ), 'real bank paginates after counting filtered records' );
$assert( array() === array_intersect( array_column( $first['rows'], 'id' ), array_column( $second['rows'], 'id' ) ), 'consecutive pages contain distinct task IDs' );
