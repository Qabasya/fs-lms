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
		add_action( 'pre_get_posts', array( $this->access, 'filterNativeList' ), 100 );
		add_filter( 'wp_count_posts', array( $this->access, 'filterNativeCounts' ), 100, 2 );
		add_filter( 'ajax_query_attachments_args', array( $this->access, 'filterMediaList' ), 100 );
		add_filter( 'rest_attachment_query', array( $this->access, 'filterMediaList' ), 100 );
		add_action( 'rest_api_init', array( $this, 'registerRestFilters' ) );
	}

	public function registerRestFilters(): void {
		foreach ( get_post_types( array( 'show_in_rest' => true ) ) as $type ) {
			if ( ! $this->access->isAuthoringType( $type ) ) {
				continue;
			}
			add_filter( 'rest_' . $type . '_query', fn( array $args, \WP_REST_Request $request ): array => $this->access->filterRestList( $args, $request, $type ), 100, 2 );
		}
	}
}
