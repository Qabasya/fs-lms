<?php

declare( strict_types=1 );

namespace Tests\Unit\Repositories\Log;

use Inc\Repositories\WPDBRepositories\Log\AuthLogRepository;
use Inc\Repositories\WPDBRepositories\Log\LogNameRepository;
use PHPUnit\Framework\TestCase;

final class LogNameRepositoryTest extends TestCase {
	public function test_fifty_distinct_users_are_one_query_and_empty_batch_is_free(): void {
		$db = $this->createMock( \wpdb::class );
		$db->expects( self::once() )->method( 'prepare' )->willReturnCallback( static function ( string $sql, array $bindings ): string {
			self::assertSame( range( 1, 50 ), array_slice( $bindings, 2 ) );
			return $sql;
		} );
		$db->expects( self::once() )->method( 'get_results' )->willReturn( array( array( 'id' => 1, 'name' => 'A' ), array( 'id' => 50, 'name' => '' ) ) );
		$repo = new LogNameRepository( $db );
		self::assertSame( array(), $repo->users( array( 0, null ) ) );
		self::assertSame( array( 1 => 'A', 50 => '' ), $repo->users( array_merge( range( 1, 50 ), array( 1, null ) ) ) );
	}

	public function test_person_names_prefer_linked_wp_name_and_fallback_for_missing_users(): void {
		$db = $this->createMock( \wpdb::class );
		$db->expects( self::exactly( 2 ) )->method( 'get_results' )->willReturnOnConsecutiveCalls(
			array( array( 'id' => '1', 'name' => 'WP name' ), array( 'id' => '2', 'name' => null ), array( 'id' => '4', 'name' => '' ) ),
			array( array( 'id' => '2', 'name' => ' Person  ' ), array( 'id' => '3', 'name' => '  ' ) )
		);
		$db->expects( self::exactly( 2 ) )->method( 'prepare' )->willReturnCallback( static function ( string $sql, array $bindings ): string {
			if ( str_contains( $sql, 'meta_value' ) ) {
				self::assertSame( array( '1', '2', '3', '4' ), array_slice( $bindings, 3 ) );
			} else {
				self::assertSame( array( 2, 3 ), array_slice( $bindings, 1 ) );
			}
			return $sql;
		} );
		self::assertSame( array( 1 => 'WP name', 4 => '', 2 => 'Person' ), ( new LogNameRepository( $db ) )->persons( range( 1, 4 ) ) );
	}

	public function test_fifty_auth_identifiers_are_one_query_and_login_precedes_email(): void {
		$db = $this->createMock( \wpdb::class );
		$db->expects( self::once() )->method( 'prepare' )->willReturnCallback( static function ( string $sql, array $bindings ): string {
			self::assertStringContainsString( 'COALESCE((SELECT display_name FROM %i WHERE user_login', $sql );
			self::assertSame( 49, substr_count( $sql, 'UNION ALL' ) );
			self::assertSame( array( 0, 'wp_users', 'Login1', 'wp_users', 'Login1' ), array_slice( $bindings, 0, 5 ) );
			return $sql;
		} );
		$db->expects( self::once() )->method( 'get_results' )->willReturn( array( array( 'idx' => 0, 'name' => 'Resolved' ), array( 'idx' => 1, 'name' => null ) ) );
		$identifiers = array_map( static fn( int $i ) => 'Login' . $i, range( 1, 50 ) );
		self::assertSame( array( 'Login1' => 'Resolved' ), ( new LogNameRepository( $db ) )->identifiers( array_merge( $identifiers, array( 'Login1', '' ) ), true ) );
	}

	public function test_date_sort_is_stable_and_page_limit_remains_fifty(): void {
		$db = $this->createMock( \wpdb::class );
		$db->expects( self::once() )->method( 'prepare' )->willReturnCallback( static function ( string $sql, array $bindings ): string {
			self::assertStringContainsString( 'ORDER BY created_at DESC, id DESC LIMIT %d OFFSET %d', $sql );
			self::assertSame( array( 50, 100 ), array_slice( $bindings, -2 ) );
			return $sql;
		} );
		$db->expects( self::once() )->method( 'get_results' )->willReturn( array() );
		self::assertSame( array(), ( new AuthLogRepository( $db ) )->list( array(), 3, 50, 'created_at' ) );
	}
}
