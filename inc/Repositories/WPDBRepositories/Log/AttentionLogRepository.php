<?php

declare( strict_types=1 );

namespace Inc\Repositories\WPDBRepositories\Log;

use Inc\Enums\Settings\TableName;

/** Read-only history of attention events, shared by WP and Manage. */
class AttentionLogRepository {

	private \wpdb $wpdb;

	public function __construct( ?\wpdb $wpdb = null ) {
		$this->wpdb = $wpdb ?? $GLOBALS['wpdb'];
	}

	public function page( array $filters, int $page, int $size ): array {
		$where = array( '1=1' );
		$args = array( TableName::AttentionLog->prefixed() );
		foreach ( array( 'actor_role' => 'role', 'event_type' => 'event_type' ) as $column => $key ) {
			if ( ! empty( $filters[ $key ] ) ) {
				$where[] = $column . ' = %s';
				$args[] = $filters[ $key ];
			}
		}
		if ( ! empty( $filters['actor_name'] ) ) {
			$where[] = 'actor_name LIKE %s';
			$args[] = '%' . $this->wpdb->esc_like( $filters['actor_name'] ) . '%';
		}
		foreach ( array( 'date_from' => '>=', 'date_to' => '<=' ) as $key => $operator ) {
			$date = $filters[ $key ] ?? '';
			if ( preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date ) ) {
				$where[] = 'created_at ' . $operator . ' %s';
				$args[] = get_gmt_from_date( $date . ( '>=' === $operator ? ' 00:00:00' : ' 23:59:59' ) );
			}
		}
		$conditions = implode( ' AND ', $where );
		$total = (int) $this->wpdb->get_var( $this->wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE {$conditions}", ...$args ) );
		$rows = $this->wpdb->get_results( $this->wpdb->prepare(
			"SELECT id, created_at, actor_role, actor_name, event_type, description FROM %i WHERE {$conditions} ORDER BY id DESC LIMIT %d OFFSET %d",
			...array_merge( $args, array( $size, ( $page - 1 ) * $size ) )
		) );
		return array( 'total' => $total, 'rows' => $rows ?? array() );
	}
}
