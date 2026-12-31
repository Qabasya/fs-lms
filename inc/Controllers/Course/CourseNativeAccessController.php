<?php

declare( strict_types=1 );

namespace Inc\Controllers\Course;

use Inc\Contracts\ServiceInterface;
use Inc\Enums\Wp\PostMetaName;
use Inc\Services\Course\CourseNativeAccessService;
use Inc\Services\Course\TeacherSubjectsService;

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
		add_action( 'load-post-new.php', array( $this, 'guardNewPost' ) );
		add_action( 'load-post.php', array( $this, 'guardNewPostSubmission' ) );
	}

	public function guardNewPost(): void {
		$type = sanitize_key( (string) ( $_GET['post_type'] ?? 'post' ) );
		if ( $this->access->isAuthoringType( $type ) && ! TeacherSubjectsService::allowsPostType( get_current_user_id(), $type, sanitize_key( (string) ( $_GET['fs_lms_subject'] ?? '' ) ) ) ) {
			wp_die( 'Нет доступа к предмету.', '', array( 'response' => 403 ) );
		}
	}

	/** The classic editor also accepts direct new-post submissions without a draft ID. */
	public function guardNewPostSubmission(): void {
		if ( 'post' !== ( $_POST['action'] ?? '' ) ) {
			return;
		}
		$type = sanitize_key( (string) ( $_POST['post_type'] ?? 'post' ) );
		if ( $this->access->isAuthoringType( $type ) && ! TeacherSubjectsService::allowsPostType( get_current_user_id(), $type, sanitize_key( (string) ( $_POST[PostMetaName::BankTaskSubject->value] ?? '' ) ) ) ) {
			wp_die( 'Нет доступа к предмету.', '', array( 'response' => 403 ) );
		}
	}

	public function registerRestFilters(): void {
		foreach ( get_post_types( array( 'show_in_rest' => true ) ) as $type ) {
			if ( ! $this->access->isAuthoringType( $type ) ) {
				continue;
			}
			add_filter( 'rest_' . $type . '_query', fn( array $args, \WP_REST_Request $request ): array => $this->access->filterRestList( $args, $request, $type ), 100, 2 );
			add_filter( 'rest_pre_insert_' . $type, static function ( $prepared, \WP_REST_Request $request ) use ( $type ) {
				if ( ! $request->get_param( 'id' ) && ! TeacherSubjectsService::allowsPostType( get_current_user_id(), $type ) ) {
					return new \WP_Error( 'fs_lms_subject_access', 'Нет доступа к предмету.', array( 'status' => 403 ) );
				}
				return $prepared;
			}, 100, 2 );
		}
	}
}
