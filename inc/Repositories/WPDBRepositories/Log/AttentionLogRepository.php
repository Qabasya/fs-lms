<?php

declare( strict_types=1 );

namespace Inc\Repositories\WPDBRepositories\Log;

use Inc\Enums\Settings\TableName;

/** History and active-event synchronization, shared by WP and Manage. */
class AttentionLogRepository {

	private \wpdb $wpdb;

	public function __construct( ?\wpdb $wpdb = null ) {
		$this->wpdb = $wpdb ?? $GLOBALS['wpdb'];
	}

	/**
	 * Synchronize a complete snapshot under the same advisory lock as before.
	 * Active modern descriptions are immutable; legacy descriptions are upgraded once.
	 * Closed rows retain their history (active_key = NULL); a recurrence inserts a new row.
	 *
	 * @param array<string,array{actor_role:string,actor_id:int,actor_name:string,event_type:string,description:string}> $events
	 */
	public function synchronize( array $events, bool $missingOnly ): void {
		$table = $this->wpdb->prefix . TableName::AttentionLog->value;
		$lock = 'fs_attention_' . md5( $table );
		if ( '1' !== (string) $this->wpdb->get_var( $this->wpdb->prepare( 'SELECT GET_LOCK(%s, 0)', $lock ) ) ) {
			return;
		}

		try {
			$sql = 'SELECT active_key, description LIKE %s AS has_group FROM %i WHERE active_key IS NOT NULL';
			$args = array( 'Группа: %', $table );
			if ( $missingOnly ) {
				$sql .= ' AND event_type = %s';
				$args[] = 'missing_topic';
			}
			$rows = $this->wpdb->get_results( $this->wpdb->prepare( $sql, $args ), ARRAY_A );
			if ( ! is_array( $rows ) || '' !== $this->wpdb->last_error ) {
				return;
			}
			$active = array();
			foreach ( $rows as $row ) {
				$active[ $row['active_key'] ] = (bool) $row['has_group'];
			}

			$pending = array();
			foreach ( $events as $key => $event ) {
				if ( empty( $active[ $key ] ) ) {
					$pending[ $key ] = $event;
				}
			}
			$createdAt = gmdate( 'Y-m-d H:i:s' );
			foreach ( array_chunk( $pending, 100, true ) as $batch ) {
				$values = implode( ',', array_fill( 0, count( $batch ), '(%s,%s,%s,%d,%s,%s,%s)' ) );
				$args = array( $table );
				foreach ( $batch as $key => $event ) {
					array_push( $args, $createdAt, $key, $event['actor_role'], $event['actor_id'], $event['actor_name'], $event['event_type'], $event['description'] );
				}
				$args[] = 'Группа: %';
				if ( false === $this->wpdb->query( $this->wpdb->prepare(
					"INSERT INTO %i (created_at, active_key, actor_role, actor_id, actor_name, event_type, description)
					VALUES {$values} ON DUPLICATE KEY UPDATE description = IF( description LIKE %s, description, VALUES(description) )",
					$args
				) ) ) {
					// Never close old events if the new snapshot could not be written.
					return;
				}
			}

			foreach ( array_chunk( array_keys( array_diff_key( $active, $events ) ), 500 ) as $expired ) {
				$in = implode( ',', array_fill( 0, count( $expired ), '%s' ) );
				if ( false === $this->wpdb->query( $this->wpdb->prepare(
					"UPDATE %i SET active_key = NULL WHERE active_key IN ({$in})",
					array_merge( array( $table ), $expired )
				) ) ) {
					return;
				}
			}
		} finally {
			$this->wpdb->get_var( $this->wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
		}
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
