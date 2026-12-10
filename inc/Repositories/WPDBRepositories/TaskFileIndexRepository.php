<?php
/**
 * Database index of public task file copies.
 *
 * @package FS_LMS
 */

declare( strict_types=1 );

namespace Inc\Repositories\WPDBRepositories;

// The repository uses its injected wpdb connection and prepared statements.
// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery

use Inc\Enums\Settings\TableName;

/** Advisory index: all returned paths must be verified on disk. */
class TaskFileIndexRepository {
	/** WordPress database connection.
	 *
	 * @var \wpdb
	 */
	private \wpdb $wpdb;

	/** Resolve the current database connection. */
	public function __construct( ?\wpdb $wpdb = null ) {
		$this->wpdb = $wpdb ?? $GLOBALS['wpdb'];
	}

	/** Find indexed paths for a content hash.
	 *
	 * @return string[]
	 * @throws \RuntimeException If the index cannot be read.
	 */
	public function candidates( string $hash, int $size, int $device ): array {
		$paths = $this->wpdb->get_col(
			$this->wpdb->prepare(
				'SELECT relative_path FROM %i WHERE sha256 = %s AND file_size = %d AND device = %d ORDER BY path_hash',
				TableName::TaskFileIndex->prefixed(),
				$hash,
				$size,
				$device
			)
		);
		if ( ! is_array( $paths ) || '' !== $this->wpdb->last_error ) {
			throw new \RuntimeException( 'Индекс файлов недоступен.' );
		}
		return $paths;
	}

	/** Replace the advisory record for a completed path.
	 *
	 * @throws \RuntimeException If the database write fails.
	 */
	public function remember( string $path, string $hash, array $stat ): void {
		$result = $this->wpdb->replace(
			TableName::TaskFileIndex->prefixed(),
			array(
				'path_hash'     => hash( 'sha256', $path ),
				'relative_path' => $path,
				'sha256'        => $hash,
				'file_size'     => $stat['size'],
				'device'        => $stat['dev'],
				'inode'         => $stat['ino'],
				'mtime'         => $stat['mtime'],
				'ctime'         => $stat['ctime'],
			),
			array( '%s', '%s', '%s', '%d', '%d', '%d', '%d', '%d' )
		);
		if ( false === $result ) {
			throw new \RuntimeException( 'Не удалось обновить индекс файлов.' );
		}
	}

	/** Invalidate a path without touching any underlying file.
	 *
	 * @throws \RuntimeException If the database delete fails.
	 */
	public function forget( string $path ): void {
		if ( false === $this->wpdb->delete( TableName::TaskFileIndex->prefixed(), array( 'path_hash' => hash( 'sha256', $path ) ), array( '%s' ) ) ) {
			throw new \RuntimeException( 'Не удалось удалить запись индекса файлов.' );
		}
	}

	/** Acquire a connection-scoped lock for one content hash. */
	public function acquire( string $hash ): bool {
		return '1' === (string) $this->wpdb->get_var( $this->wpdb->prepare( 'SELECT GET_LOCK(%s, 5)', $this->lockName( $hash ) ) );
	}

	/** Release the content lock on the same connection. */
	public function release( string $hash ): void {
		$this->wpdb->get_var( $this->wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $this->lockName( $hash ) ) );
	}

	/** Bound the lock name to 64 characters and isolate sites. */
	private function lockName( string $hash ): string {
		return hash( 'sha256', $this->wpdb->prefix . ':task-file:' . $hash );
	}
}
