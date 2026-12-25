<?php

declare( strict_types=1 );

namespace Unit\Repositories\Log;

use Inc\Repositories\WPDBRepositories\Log\AttentionLogRepository;
use PHPUnit\Framework\TestCase;

final class AttentionLogRepositoryTest extends TestCase {

	private function event( string $type = 'queue' ): array {
		return array( 'actor_role' => 'staff', 'actor_id' => 99, 'actor_name' => 'Test', 'event_type' => $type, 'description' => 'Группа: Test' );
	}

	/** Mock the physical storage, including historical rows with a null active key. */
	private function storage( array &$history, array &$writes, array &$reads ): \wpdb {
		$db = $this->createMock( \wpdb::class );
		$params = array();
		$db->method( 'prepare' )->willReturnCallback( static function ( string $sql, ...$args ) use ( &$params ): string {
			$params = is_array( $args[0] ?? null ) ? $args[0] : $args;
			return $sql;
		} );
		$db->expects( self::any() )->method( 'get_var' )->willReturnCallback( static function ( string $sql ) use ( &$reads ): string {
			$reads[] = $sql;
			return '1';
		} );
		$db->method( 'get_results' )->willReturnCallback( static function ( string $sql ) use ( &$history, &$reads, &$params ): array {
			$reads[] = $sql;
			self::assertStringContainsString( 'active_key IS NOT NULL', $sql );
			self::assertSame( 'Группа: %', $params[0] );
			$active = array();
			foreach ( $history as $row ) {
				if ( null === $row['active_key'] || ( isset( $params[2] ) && $params[2] !== $row['event_type'] ) ) {
					continue;
				}
				$active[] = array( 'active_key' => $row['active_key'], 'has_group' => str_starts_with( $row['description'], 'Группа: ' ) ? '1' : '0' );
			}
			return $active;
		} );
		$db->method( 'query' )->willReturnCallback( static function ( string $sql ) use ( &$history, &$writes, &$params ): int {
			$writes[] = $sql;
			if ( str_starts_with( $sql, 'INSERT' ) ) {
				self::assertStringContainsString( 'ON DUPLICATE KEY UPDATE description = IF', $sql );
				foreach ( array_chunk( array_slice( $params, 1, -1 ), 7 ) as $values ) {
					[ $created, $key, $role, $id, $name, $type, $description ] = $values;
					foreach ( $history as &$row ) {
						if ( $row['active_key'] === $key ) {
							if ( ! str_starts_with( $row['description'], 'Группа: ' ) ) {
								$row['description'] = $description;
							}
							unset( $row );
							continue 2;
						}
					}
					unset( $row );
					$history[] = array( 'active_key' => $key, 'event_type' => $type, 'description' => $description, 'actor_name' => $name, 'created_at' => $created );
				}
			} else {
				self::assertStringContainsString( 'SET active_key = NULL WHERE active_key IN', $sql );
				foreach ( $history as &$row ) {
					if ( in_array( $row['active_key'], array_slice( $params, 1 ), true ) ) {
						$row['active_key'] = null;
					}
				}
				unset( $row );
			}
			return 1;
		} );
		return $db;
	}

	public function test_unchanged_snapshot_performs_no_writes_and_recurrence_creates_new_history(): void {
		$history = $writes = $reads = array();
		$repo = new AttentionLogRepository( $this->storage( $history, $writes, $reads ) );
		$events = array_fill_keys( array_map( static fn( int $i ) => hash( 'sha256', (string) $i ), range( 1, 250 ) ), $this->event() );
		$repo->synchronize( $events, false );
		self::assertCount( 3, $writes ); // 100 + 100 + 50
		self::assertCount( 250, $history );
		$writes = $reads = array();
		$repo->synchronize( $events, false );
		self::assertSame( array(), $writes );
		self::assertCount( 3, $reads ); // lock, select, release
		$repo->synchronize( array(), false );
		self::assertCount( 1, $writes ); // close all in one query
		self::assertSame( array_fill( 0, 250, null ), array_column( $history, 'active_key' ) );
		$repo->synchronize( $events, false );
		self::assertCount( 500, $history );
		self::assertSame( array_keys( $events ), array_column( array_slice( $history, 250 ), 'active_key' ) );
	}

	public function test_missing_only_does_not_close_other_kinds_and_upgrades_legacy_once(): void {
		$history = array(
			array( 'active_key' => 'legacy', 'event_type' => 'missing_topic', 'description' => 'old', 'actor_name' => 'Original', 'created_at' => 'old' ),
			array( 'active_key' => 'queue', 'event_type' => 'queue', 'description' => 'Группа: Old' ),
			array( 'active_key' => 'gone', 'event_type' => 'missing_topic', 'description' => 'Группа: Old' ),
		);
		$writes = $reads = array();
		$repo = new AttentionLogRepository( $this->storage( $history, $writes, $reads ) );
		$repo->synchronize( array( 'legacy' => $this->event( 'missing_topic' ) ), true );
		self::assertCount( 2, $writes );
		self::assertSame( array( 'legacy', 'queue', null ), array_column( $history, 'active_key' ) );
		self::assertSame( 'Группа: Test', $history[0]['description'] );
		self::assertSame( 'Original', $history[0]['actor_name'] );
		self::assertSame( 'old', $history[0]['created_at'] );
		$writes = array();
		$repo->synchronize( array( 'legacy' => array( 'description' => 'Группа: New' ) + $this->event( 'missing_topic' ) ), true );
		self::assertSame( array(), $writes );
		self::assertSame( 'Группа: Test', $history[0]['description'] );
	}

	public function test_busy_lock_does_not_read_or_write(): void {
		$db = $this->createMock( \wpdb::class );
		$db->expects( self::once() )->method( 'get_var' )->willReturn( '0' );
		$db->expects( self::never() )->method( 'get_results' );
		$db->expects( self::never() )->method( 'query' );
		( new AttentionLogRepository( $db ) )->synchronize( array(), false );
	}

	public function test_failed_snapshot_read_does_not_close_and_releases_lock(): void {
		$db = $this->createMock( \wpdb::class );
		$db->last_error = 'read failed';
		$db->expects( self::exactly( 2 ) )->method( 'get_var' )->willReturn( '1' );
		$db->expects( self::once() )->method( 'get_results' )->willReturn( array() );
		$db->expects( self::never() )->method( 'query' );
		( new AttentionLogRepository( $db ) )->synchronize( array(), false );
	}

	public function test_failed_insert_does_not_close_old_events_and_releases_lock(): void {
		$db = $this->createMock( \wpdb::class );
		$db->method( 'prepare' )->willReturnCallback( static fn( string $sql ): string => $sql );
		$db->expects( self::exactly( 2 ) )->method( 'get_var' )->willReturn( '1' );
		$db->method( 'get_results' )->willReturn( array( array( 'active_key' => 'old', 'has_group' => '1' ) ) );
		$db->expects( self::once() )->method( 'query' )->with( self::stringStartsWith( 'INSERT' ) )->willReturn( false );
		( new AttentionLogRepository( $db ) )->synchronize( array( 'new' => $this->event() ), false );
	}
}
