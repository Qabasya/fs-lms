<?php

declare( strict_types=1 );

namespace Inc\Repositories\WPDBRepositories\Log;

use Inc\Enums\Settings\TableName;
use Inc\Enums\Wp\MetaKeys;

/** Read only the display fields needed by the current log page or filter dictionary. */
class LogNameRepository {

	private \wpdb $wpdb;

	public function __construct( ?\wpdb $wpdb = null ) {
		$this->wpdb = $wpdb ?? $GLOBALS['wpdb'];
	}

	/** @return array<int,string> */
	public function users( array $ids ): array {
		return $this->idNames( $ids, $this->wpdb->users, 'display_name' );
	}

	/** @return array<int,string> */
	public function groups( array $ids ): array {
		return $this->idNames( $ids, TableName::Groups->prefixed(), 'name' );
	}

	/** Full names for filter labels, without loading complete person DTOs or linked accounts. */
	public function personOptions( array $ids ): array {
		$result = array();
		foreach ( array_chunk( $this->ids( $ids ), 500 ) as $chunk ) {
			$in = implode( ',', array_fill( 0, count( $chunk ), '%d' ) );
			$rows = $this->wpdb->get_results( $this->wpdb->prepare( "SELECT id, CONCAT(COALESCE(last_name,''), ' ', COALESCE(first_name,''), ' ', COALESCE(middle_name,'')) AS name FROM %i WHERE id IN ($in)", array_merge( array( TableName::Persons->prefixed() ), $chunk ) ), ARRAY_A );
			foreach ( $rows ?: array() as $row ) {
				$result[ (int) $row['id'] ] = trim( (string) $row['name'] );
			}
		}
		return $result;
	}

	/** Preserve the legacy priority of the WP account linked via person meta over the person name. */
	public function persons( array $ids ): array {
		$result = array();
		foreach ( array_chunk( $this->ids( $ids ), 500 ) as $chunk ) {
			$in = implode( ',', array_fill( 0, count( $chunk ), '%s' ) );
			// The meta lookup remains string-based, matching the old per-person query.
			$linked = $this->wpdb->get_results( $this->wpdb->prepare(
				"SELECT m.meta_value AS id, u.display_name AS name FROM %i m LEFT JOIN %i u ON u.ID = m.user_id WHERE m.meta_key = %s AND m.meta_value IN ($in) ORDER BY m.umeta_id ASC",
				array_merge( array( $this->wpdb->usermeta, $this->wpdb->users, MetaKeys::PersonID->value ), array_map( 'strval', $chunk ) )
			), ARRAY_A );
			$seen = array();
			foreach ( $linked ?: array() as $row ) {
				$id = (int) $row['id'];
				if ( isset( $seen[ $id ] ) ) {
					continue;
				}
				$seen[ $id ] = true;
				if ( null !== $row['name'] ) {
					$result[ $id ] = (string) $row['name'];
				}
			}
			$missing = array_diff( $chunk, array_keys( $result ) );
			if ( array() === $missing ) {
				continue;
			}
			$in = implode( ',', array_fill( 0, count( $missing ), '%d' ) );
			$rows = $this->wpdb->get_results( $this->wpdb->prepare(
				"SELECT id, CONCAT_WS(' ', last_name, first_name, middle_name) AS name FROM %i WHERE id IN ($in)",
				array_merge( array( TableName::Persons->prefixed() ), $missing )
			), ARRAY_A );
			foreach ( $rows ?: array() as $row ) {
				$name = trim( (string) $row['name'] );
				if ( '' !== $name && '0' !== $name ) {
					$result[ (int) $row['id'] ] = $name;
				}
			}
		}
		return $result;
	}

	/**
	 * Login/email resolution with the DB's own collation (including case-insensitive matches).
	 * Each result is keyed by input position; comparisons use the existing column collation.
	 * @return array<string,string>
	 */
	public function identifiers( array $identifiers, bool $loginFirst ): array {
		$result = array();
		$identifiers = array_values( array_unique( array_filter( $identifiers ) ) );
		foreach ( array_chunk( $identifiers, 100 ) as $chunk ) {
			$parts = $bindings = array();
			foreach ( $chunk as $index => $identifier ) {
				$email = "(SELECT display_name FROM %i WHERE user_email = NULLIF(%s, '') LIMIT 1)";
				$login = "(SELECT display_name FROM %i WHERE user_login = NULLIF(%s, '') LIMIT 1)";
				$name = $loginFirst ? "COALESCE($login, $email)" : $email;
				$parts[] = "SELECT %d AS idx, $name AS name";
				$bindings[] = $index;
				if ( $loginFirst ) {
					array_push( $bindings, $this->wpdb->users, trim( sanitize_user( (string) $identifier ) ) );
				}
				array_push( $bindings, $this->wpdb->users, trim( (string) $identifier ) );
			}
			$rows = $this->wpdb->get_results( $this->wpdb->prepare( implode( ' UNION ALL ', $parts ), $bindings ), ARRAY_A );
			foreach ( $rows ?: array() as $row ) {
				if ( null !== $row['name'] && isset( $chunk[ (int) $row['idx'] ] ) ) {
					$result[ $chunk[ (int) $row['idx'] ] ] = (string) $row['name'];
				}
			}
		}
		return $result;
	}

	/** Export previews use the original person names or archived snapshots, not WP account names. */
	public function exportTargets( string $type, array $ids ): array {
		if ( 'groups' === $type ) {
			return $this->groups( $ids );
		}
		if ( ! in_array( $type, array( 'students', 'parents', 'archive' ), true ) ) {
			return array();
		}
		$table = ( 'archive' === $type ? TableName::StudentRecords : TableName::Persons )->prefixed();
		$columns = 'archive' === $type ? 'snapshot_last_name, snapshot_first_name, snapshot_middle_name' : 'last_name, first_name, middle_name';
		$result = array();
		foreach ( array_chunk( $this->ids( $ids ), 500 ) as $chunk ) {
			$in = implode( ',', array_fill( 0, count( $chunk ), '%d' ) );
			$rows = $this->wpdb->get_results( $this->wpdb->prepare( "SELECT id, CONCAT_WS(' ', $columns) AS name FROM %i WHERE id IN ($in)", array_merge( array( $table ), $chunk ) ), ARRAY_A );
			foreach ( $rows ?: array() as $row ) {
				$result[ (int) $row['id'] ] = trim( (string) $row['name'] );
			}
		}
		return $result;
	}

	private function ids( array $ids ): array {
		return array_values( array_unique( array_filter( array_map( 'intval', $ids ), static fn( int $id ): bool => $id > 0 ) ) );
	}

	private function idNames( array $ids, string $table, string $column ): array {
		$result = array();
		foreach ( array_chunk( $this->ids( $ids ), 500 ) as $chunk ) {
			$in = implode( ',', array_fill( 0, count( $chunk ), '%d' ) );
			$rows = $this->wpdb->get_results( $this->wpdb->prepare( "SELECT id AS id, %i AS name FROM %i WHERE id IN ($in)", array_merge( array( $column, $table ), $chunk ) ), ARRAY_A );
			foreach ( $rows ?: array() as $row ) {
				$result[ (int) $row['id'] ] = (string) $row['name'];
			}
		}
		return $result;
	}
}
