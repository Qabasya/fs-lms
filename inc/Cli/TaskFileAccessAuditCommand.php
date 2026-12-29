<?php

declare( strict_types=1 );

namespace Inc\Cli;

use Inc\Contracts\ServiceInterface;
use Inc\Services\Task\TaskFileAccessAuditService;
use WP_CLI;

/** Read-only inventory; no file is moved or access policy changed by this command. */
class TaskFileAccessAuditCommand implements ServiceInterface {
	public function __construct( private readonly TaskFileAccessAuditService $audit ) {}

	public function register(): void {
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			WP_CLI::add_command( 'fs-lms task file-access-audit', array( $this, 'run' ) );
		}
	}

	public function run(): void {
		WP_CLI::line( json_encode( $this->audit->audit(), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR ) );
	}
}
