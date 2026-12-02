<?php

declare( strict_types=1 );

namespace Inc\Repositories\WPDBRepositories;

/** Serialize a transfer with student writes that choose a group lesson before saving. */
class StudentProgressLock {

	public function run( int $person, callable $operation ): mixed {
		global $wpdb;
		$key = 'fs_student_' . substr( hash( 'sha256', "$wpdb->prefix:$person" ), 0, 40 );
		if ( 1 !== (int) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 10)', $key ) ) ) {
			throw new \RuntimeException( 'Уже сохраняются результаты ученика. Повторите действие.' );
		}
		try {
			return $operation();
		} finally {
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $key ) );
		}
	}
}
