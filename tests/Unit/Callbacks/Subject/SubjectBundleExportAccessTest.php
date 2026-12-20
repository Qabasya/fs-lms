<?php

declare( strict_types=1 );

namespace Unit\Callbacks\Subject;

use Inc\Callbacks\Subject\SubjectBundleCallbacks;
use Inc\DTO\Subject\BundleOptionsDTO;
use Inc\Enums\Access\Capability;
use Inc\Services\Log\ExportLogWriter;
use Inc\Services\Subject\Bundle\SubjectBundlePackager;
use PHPUnit\Framework\TestCase;

final class SubjectBundleExportAccessTest extends TestCase {

	protected function tearDown(): void {
		unset( $GLOBALS['_fs_test_can_callback'] );
		fs_test_reset_ajax();
		parent::tearDown();
	}

	public function test_student_bundle_requires_both_platform_and_personal_data_permissions(): void {
		$packager = $this->createMock( SubjectBundlePackager::class );
		$packager->expects( self::never() )->method( 'pack' );
		$callback = new SubjectBundleCallbacks( $packager, $this->createStub( ExportLogWriter::class ) );
		foreach ( [ Capability::ManageLmsPlatform, Capability::ExportPII ] as $missing ) {
			$GLOBALS['_fs_test_can_callback'] = static fn( string $cap ): bool => $cap !== $missing->value;
			$_POST = [ 'key' => 'inf', 'include_students' => 'on' ];
			self::assertFalse( fs_test_capture_json( $callback->ajaxExportSubjectBundle( ... ) )->success );
		}
	}

	public function test_content_only_bundle_keeps_subject_permission(): void {
		$GLOBALS['_fs_test_can_callback'] = static fn( string $cap ): bool => Capability::ManageSubjects->value === $cap;
		$packager = $this->createMock( SubjectBundlePackager::class );
		$packager->expects( self::once() )->method( 'pack' )->with( 'inf', self::callback(
			static fn( BundleOptionsDTO $scope ): bool => ! $scope->includeStudents,
		) )->willReturn( [ 'counts' => [], 'url' => '/bundle.zip' ] );
		$callback = new SubjectBundleCallbacks( $packager, $this->createStub( ExportLogWriter::class ) );
		$_POST = [ 'key' => 'inf', 'include_students' => '0' ];
		self::assertTrue( fs_test_capture_json( $callback->ajaxExportSubjectBundle( ... ) )->success );
	}
}
