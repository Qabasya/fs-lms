<?php

declare( strict_types=1 );

namespace Unit\Services\Log;

use Inc\DTO\Log\LogPageQueryDTO;
use Inc\Repositories\WPDBRepositories\Log\AttentionLogRepository;
use Inc\Services\Log\Pages\AttentionLogPageProvider;
use PHPUnit\Framework\TestCase;

final class AttentionLogPageProviderTest extends TestCase {

	public function test_legacy_and_manage_use_identical_filters_and_local_time(): void {
		$wpdb = $this->createMock( \wpdb::class );
		$wpdb->expects( self::exactly( 4 ) )->method( 'prepare' )->willReturnCallback( static function ( $sql, ...$args ) {
			self::assertStringContainsString( 'actor_role = %s', $sql );
			self::assertStringContainsString( 'actor_name LIKE %s', $sql );
			self::assertStringContainsString( 'created_at >= %s', $sql );
			self::assertStringContainsString( 'created_at <= %s', $sql );
			self::assertSame( array( 'student', 'absence', '%Test%', '2026-12-21 22:00:00', '2026-12-22 21:59:59' ), array_slice( $args, 1, 5 ) );
			if ( str_contains( $sql, 'LIMIT' ) ) {
				self::assertSame( array( 50, 50 ), array_slice( $args, -2 ) );
			}
			return $sql;
		} );
		$wpdb->method( 'esc_like' )->willReturnArgument( 0 );
		$wpdb->method( 'get_var' )->willReturn( 51 );
		$wpdb->method( 'get_results' )->willReturn( array( (object) array(
			'id' => 1, 'created_at' => '2026-12-22 12:00:00', 'actor_role' => 'student', 'actor_name' => 'Test', 'event_type' => 'absence', 'description' => 'Test — Пропущено: 3',
		) ) );
		$provider = new AttentionLogPageProvider( new AttentionLogRepository( $wpdb ) );
		$oldGet = $_GET;
		$oldPost = $_POST;
		$oldTimezone = $GLOBALS['_fs_test_timezone'] ?? null;
		try {
			$GLOBALS['_fs_test_timezone'] = 'Europe/Kaliningrad';
			$_GET = array( 'attention_page' => '2', 'role' => 'student', 'event_type' => 'absence', 'actor_name' => 'Test', 'from' => '2026-12-22', 'to' => '2026-12-22' );
			$legacy = $provider->data( new LogPageQueryDTO( 1, 50, 'id', 'DESC', '', '' ) );
			$_POST = array( 'role' => 'student', 'event_type' => 'absence', 'actor_name' => 'Test' );
			$manage = $provider->data( new LogPageQueryDTO( 2, 50, 'id', 'DESC', '2026-12-22', '2026-12-22' ), 'POST' );
			self::assertEquals( $legacy, $manage );
			self::assertSame( '22.12.2026 14:00:00', $manage['rows'][0]['date'] );
			self::assertSame( 'Пропущено: 3', $manage['rows'][0]['description'] );
			self::assertSame( 51, $manage['total'] );
		} finally {
			$_GET = $oldGet;
			$_POST = $oldPost;
			if ( null === $oldTimezone ) {
				unset( $GLOBALS['_fs_test_timezone'] );
			} else {
				$GLOBALS['_fs_test_timezone'] = $oldTimezone;
			}
		}
	}
}
