<?php
/** Isolated CLI bootstrap timeline; use profile-performance-compare.py --bootstrap. */
declare(strict_types=1);

if ( PHP_SAPI !== 'cli' || '1' !== getenv( 'FS_LMS_BENCHMARK_ISOLATED' ) ) {
	fwrite( STDERR, "Bootstrap timing requires an isolated disposable CLI copy.\n" );
	exit( 1 );
}
$mode = $argv[1] ?? 'front';
if ( ! in_array( $mode, array( 'front', 'ajax' ), true ) ) {
	fwrite( STDERR, "Expected front or ajax mode.\n" );
	exit( 1 );
}
// Only bootstrap, not the actual page/handler. Do not impersonate a logged-in user.
$_SERVER['REQUEST_METHOD'] = 'ajax' === $mode ? 'POST' : 'GET';
$_SERVER['REQUEST_URI'] = 'ajax' === $mode ? '/wp-admin/admin-ajax.php' : '/profile/';
$_SERVER['HTTP_HOST'] = 'localhost:8080';
$_SERVER['SERVER_NAME'] = 'localhost';
$_SERVER['SERVER_PORT'] = '8080';
if ( 'ajax' === $mode ) {
	define( 'DOING_AJAX', true );
	define( 'WP_ADMIN', true );
	$_POST['action'] = $_REQUEST['action'] = 'get_profile_dashboard';
}
define( 'FS_LMS_BOOTSTRAP_PROFILE', true );
// Query count via wpdb::num_queries, without SAVEQUERIES backtrace cost.
final class BootstrapTimeline {
	private int $started;
	private int $last;
	private int $queries = 0;
	private array $intervals = array();
	private array $details = array();
	private int $httpAttempts = 0;

	public function __construct() {
		$this->started = $this->last = hrtime( true );
	}

	/** The interval since the previous marker, not exclusive execution of the named hook/plugin. */
	public function mark( string $name ): void {
		$now = hrtime( true );
		$count = (int) ( $GLOBALS['wpdb']->num_queries ?? 0 );
		$this->intervals[] = array( 'marker' => $name, 'ms' => round( ( $now - $this->last ) / 1e6, 3 ), 'sql_count' => max( 0, $count - $this->queries ) );
		$this->last = $now;
		$this->queries = $count;
	}

	public function detail( string $kind, string $name, float $resolve, float $run ): void {
		$this->details[] = array( 'kind' => $kind, 'name' => $name, 'resolve_ms' => round( $resolve, 3 ), 'run_ms' => round( $run, 3 ), 'total_ms' => round( $resolve + $run, 3 ) );
	}

	public function httpAttempt( mixed $preempt ): mixed {
		++$this->httpAttempts;
		return $preempt;
	}

	public function report(): array {
		return array( 'total_ms' => round( ( $this->last - $this->started ) / 1e6, 3 ), 'sql_count' => $this->queries,
			'http_attempts' => $this->httpAttempts, 'intervals' => $this->intervals, 'fs_lms_details' => $this->details );
	}
}

// WordPress converts these preinitialized hooks when wp-includes/plugin.php loads.
// This lets us measure plugin loading itself without editing the WordPress core.
function bootstrap_add_hook( string $hook, int $priority, callable $fn, int $args = 0 ): void {
	$GLOBALS['wp_filter'][ $hook ][ $priority ][] = array( 'function' => $fn, 'accepted_args' => $args );
}
$timeline = new BootstrapTimeline();
foreach ( array( 'mu_plugin_loaded', 'network_plugin_loaded', 'plugin_loaded' ) as $hook ) {
	bootstrap_add_hook( $hook, PHP_INT_MIN, static function ( string $path ) use ( $timeline, $hook ): void {
		// Relative plugin identifier only; never output full file paths.
		$normalized = str_replace( '\\', '/', $path );
		$relative = preg_replace( '~^.*?/(?:plugins|mu-plugins)/~', '', $normalized );
		$timeline->mark( $hook . ':' . ( $relative === $normalized ? basename( $normalized ) : $relative ) );
	}, 1 );
}
foreach ( array( 'muplugins_loaded', 'plugins_loaded', 'setup_theme', 'after_setup_theme', 'init', 'wp_loaded' ) as $hook ) {
	bootstrap_add_hook( $hook, PHP_INT_MIN, static fn() => $timeline->mark( $hook . ':start' ) );
	bootstrap_add_hook( $hook, PHP_INT_MAX, static fn() => $timeline->mark( $hook . ':end' ) );
}
bootstrap_add_hook( 'fs_lms_bootstrap_timing', 10, $timeline->detail(...), 4 );
bootstrap_add_hook( 'pre_http_request', PHP_INT_MIN, $timeline->httpAttempt(...), 1 );

/** CPU time excludes time blocked on filesystem, DB, scheduling etc. */
function bootstrap_cpu_ms( array $usage ): float {
	return ( ( $usage['ru_utime.tv_sec'] ?? 0 ) + ( $usage['ru_stime.tv_sec'] ?? 0 ) ) * 1000
		+ ( ( $usage['ru_utime.tv_usec'] ?? 0 ) + ( $usage['ru_stime.tv_usec'] ?? 0 ) ) / 1000;
}

try {
	$cpuStart = bootstrap_cpu_ms( getrusage() );
	$filesStart = count( get_included_files() );
	require $argv[2] ?? '/var/www/html/wp-load.php';
	$timeline->mark( 'wp-load:return' );
	$cpuMs = bootstrap_cpu_ms( getrusage() ) - $cpuStart;
	$files = get_included_files();
	$fsFiles = count( array_filter( $files, static fn( string $path ): bool => str_contains( str_replace( '\\', '/', $path ), '/plugins/fs-lms/' ) ) );
	$peakBytes = memory_get_peak_usage();
	if ( ! defined( 'FS_LMS_VERSION' ) || (bool) wp_using_ext_object_cache() ) {
		throw new RuntimeException( 'Unexpected benchmark setup.' );
	}
	$report = array( 'mode' => $mode, 'php_version' => PHP_VERSION, 'wp_version' => get_bloginfo( 'version' ), 'plugin_version' => FS_LMS_VERSION,
		'external_object_cache' => (bool) wp_using_ext_object_cache(), 'opcache_cli' => (bool) ini_get( 'opcache.enable_cli' ),
		'cpu_ms' => round( max( 0, $cpuMs ), 3 ), 'included_files' => count( $files ) - $filesStart, 'fs_lms_files' => $fsFiles, 'peak_bytes' => $peakBytes ) + $timeline->report();
	echo wp_json_encode( $report, JSON_PRETTY_PRINT ) . PHP_EOL;
} catch ( Throwable $error ) {
	fwrite( STDERR, get_class( $error ) . PHP_EOL );
	exit( 1 );
}
