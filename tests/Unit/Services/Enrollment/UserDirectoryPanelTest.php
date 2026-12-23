<?php

declare( strict_types=1 );

namespace Unit\Services\Enrollment;

use Inc\Enums\Enrollment\UserDirectoryTab;
use Inc\Services\Enrollment\Pages\UserDirectoryPanel;
use Inc\Services\Exam\ExamGuestDirectoryService;
use PHPUnit\Framework\TestCase;

final class UserDirectoryPanelTest extends TestCase {
	public function test_fragments_include_only_selected_tab_and_restore_query(): void {
		if ( ! defined( 'FS_LMS_PATH' ) ) { define( 'FS_LMS_PATH', dirname( __DIR__, 4 ) . '/' ); }
		$previous = $_GET;
		$GLOBALS['_fs_test_can_callback'] = static fn(): bool => true;
		$guests = $this->createMock( ExamGuestDirectoryService::class );
		$guests->expects( self::once() )->method( 'filterOptions' )->with( 4 )->willReturn( array( 'events' => array( 4 => 'Экзамен' ), 'sessions' => array(), 'schools' => array() ) );
		$guests->expects( self::once() )->method( 'page' )->willReturn( array( 'rows' => array(), 'total' => 0 ) );
		$panel = new UserDirectoryPanel( $guests );
		try {
			$_GET = array( 'unrelated' => 'keep' );
			foreach ( array(
				UserDirectoryTab::Applications->value => 'fs-lms-applications',
				UserDirectoryTab::Students->value => 'fs-lms-students',
				UserDirectoryTab::Parents->value => 'fs-lms-parents',
				UserDirectoryTab::Archive->value => 'fs-lms-archive',
				UserDirectoryTab::ExamGuests->value => 'fs-lms-exam-guests',
			) as $id => $selector ) {
				$data = $panel->render( UserDirectoryTab::from( $id ), array( 'event_id' => '4', 'page' => 'untrusted' ) );
				self::assertStringContainsString( 'class="' . $selector, $data['html'] );
				self::assertSame( 1, substr_count( $data['html'], 'id="fs-lms-confirm-modal"' ) );
				self::assertStringNotContainsString( 'untrusted', $data['html'] );
				self::assertSame( array( 'unrelated' => 'keep' ), $_GET );
			}
		} finally {
			$_GET = $previous;
			unset( $GLOBALS['_fs_test_can_callback'] );
		}
	}
}
