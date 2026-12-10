<?php
/**
 * WP-CLI public archive deduplication command.
 *
 * @package FS_LMS
 */

declare( strict_types=1 );

namespace Inc\Cli;

use Inc\Contracts\ServiceInterface;
use Inc\Services\Task\TaskFileDeduplicationScan;
use WP_CLI;

/** Expose explicit read-only and maintenance modes. */
class TaskFileDeduplicateCommand implements ServiceInterface {
	/** Inject the scan service. */
	public function __construct( private readonly TaskFileDeduplicationScan $scan ) {}

	/** Register the command only in WP-CLI. */
	public function register(): void {
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			WP_CLI::add_command( 'fs-lms files deduplicate', array( $this, 'run' ) );
		}
	}

	/**
	 * ## OPTIONS
	 * [--dry-run]
	 * : Read-only preview.
	 * [--apply]
	 * : Deduplicate and rebuild the index (maintenance window required).
	 * [--stats]
	 * : Read-only statistics.
	 * [--subject=<key>]
	 * : Limit to a subject directory.
	 * [--batch-size=<count>]
	 * : Maximum replacements per apply run. Zero means unlimited.
	 */
	public function run( array $args, array $options ): void {
		$modes     = array_intersect_key( $options, array_flip( array( 'dry-run', 'apply', 'stats' ) ) );
		$subject   = isset( $options['subject'] ) ? (string) $options['subject'] : null;
		$batchSize = filter_var( $options['batch-size'] ?? 0, FILTER_VALIDATE_INT );
		if ( false === $batchSize || $batchSize < 0 || count( $modes ) > 1 || ( null !== $subject && ! preg_match( '/^[a-z0-9_-]+$/D', $subject ) ) ) {
			WP_CLI::error( 'Укажите один режим и корректный ключ предмета.' );
		}
		if ( isset( $options['apply'] ) ) {
			WP_CLI::warning( 'Режим записи: убедитесь, что загрузки, импорт и внешние файловые операции остановлены.' );
		}
		try {
			$stats = $this->scan->run(
				isset( $options['apply'] ),
				$subject,
				static function ( string $message ): void {
					WP_CLI::line( $message );
				},
				$batchSize
			);
		} catch ( \Throwable $error ) {
			WP_CLI::error( $error->getMessage() );
			return;
		}
		foreach ( $stats as $key => $value ) {
			WP_CLI::line( $key . ': ' . $value );
		}
		if ( $stats['errors'] > 0 ) {
			WP_CLI::error( 'Некоторые файлы не обработаны.' );
		}
	}
}
