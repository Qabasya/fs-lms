<?php
/**
 * Invalidate advisory public task file index entries on WordPress deletion.
 *
 * @package FS_LMS
 */

declare( strict_types=1 );

namespace Inc\Controllers\Task;

use Inc\Contracts\ServiceInterface;
use Inc\Services\Task\TaskFileDeduplicationService;

/** Hooks for external WordPress file deletion. */
class TaskFileIndexController implements ServiceInterface {
	/** Inject the index lifecycle service. */
	public function __construct( private readonly TaskFileDeduplicationService $files ) {}

	/** A deletion can be vetoed later; a missing cache entry is harmless. */
	public function register(): void {
		add_filter( 'wp_delete_file', array( $this, 'onDelete' ) );
	}

	/** Never change the path handed to WordPress or prevent deletion. */
	public function onDelete( string $path ): string {
		$this->files->forget( $path );
		return $path;
	}
}
