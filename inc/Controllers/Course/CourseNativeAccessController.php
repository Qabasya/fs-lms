<?php

declare( strict_types=1 );

namespace Inc\Controllers\Course;

use Inc\Contracts\ServiceInterface;
use Inc\Services\Course\CourseNativeAccessService;

class CourseNativeAccessController implements ServiceInterface {
	public function __construct( private readonly CourseNativeAccessService $access ) {}

	public function register(): void {
		add_filter( 'map_meta_cap', array( $this->access, 'mapCapabilities' ), 20, 4 );
		add_filter( 'wp_insert_post_data', array( $this->access, 'preserveOwner' ), 20, 2 );
	}
}
