<?php

declare( strict_types=1 );

namespace Unit\Callbacks\Settings;

use Inc\Callbacks\Settings\AvatarCallbacks;
use Inc\DTO\Subject\SubjectDTO;
use Inc\Enums\Settings\AvatarEntity;
use Inc\Repositories\OptionsRepositories\SubjectRepository;
use Inc\Repositories\WPDBRepositories\GroupsRepository;
use Inc\Services\Shared\AvatarService;
use PHPUnit\Framework\TestCase;

class AvatarCallbacksTest extends TestCase {

	private $avatars;
	private $subjects;
	private $groups;
	private AvatarCallbacks $cb;

	protected function setUp(): void {
		parent::setUp();
		fs_test_reset_ajax();
		$this->avatars  = $this->createMock( AvatarService::class );
		$this->subjects = $this->createMock( SubjectRepository::class );
		$this->groups   = $this->createMock( GroupsRepository::class );
		$this->cb       = new AvatarCallbacks( $this->avatars, $this->subjects, $this->groups );

		$this->subjects->method( 'readAll' )->willReturn( array( 'inf' => new SubjectDTO( 'inf', 'Информатика' ) ) );
	}

	public function test_color_accepts_boundary_shades_and_explicit_reset(): void {
		$this->avatars->expects( self::never() )->method( 'set' );
		$this->subjects->expects( self::exactly( 3 ) )->method( 'setColor' )->willReturn( true );
		foreach ( array( 'orange-0', 'gray-9', 'default' ) as $value ) {
			$_POST = array( 'key' => 'inf', 'color' => $value );
			$r = fs_test_capture_json( fn() => $this->cb->ajaxSaveSubjectColor() );
			self::assertTrue( $r->success );
			self::assertSame( 'default' === $value ? null : $value, $r->payload['color'] );
		}
	}

	public function test_invalid_shade_never_changes_subject(): void {
		$this->subjects->expects( self::never() )->method( 'setColor' );
		foreach ( array( 'grey-6', 'red-10', 'orange-6 ', 'blue-1;', '', array() ) as $value ) {
			$_POST = array( 'key' => 'inf', 'color' => $value );
			self::assertFalse( fs_test_capture_json( fn() => $this->cb->ajaxSaveSubjectColor() )->success );
		}
	}

	public function test_subject_color_roundtrip_and_legacy_data(): void {
		$source = new SubjectDTO( 'inf', 'Информатика', true, false, array( 'year' => 2027 ), 'orange-9' );
		self::assertEquals( $source, SubjectDTO::fromArray( $source->toArray() ) );
		self::assertNull( SubjectDTO::fromArray( array( 'key' => 'inf' ) )->color );
		self::assertNull( SubjectDTO::fromArray( array( 'color' => 'bad-1' ) )->color );
	}

	public function test_color_requires_permission(): void {
		$GLOBALS['_fs_test_can'] = false;
		try {
			$this->subjects->expects( self::never() )->method( 'setColor' );
			$_POST = array( 'key' => 'inf', 'color' => 'red-5' );
			self::assertFalse( fs_test_capture_json( fn() => $this->cb->ajaxSaveSubjectColor() )->success );
		} finally {
			fs_test_reset_ajax();
		}
	}

	public function test_color_survives_subject_edits_and_archive(): void {
		$before = $GLOBALS['_test_options'] ?? array();
		$db = $GLOBALS['wpdb'] ?? null;
		try {
			$GLOBALS['wpdb'] = new \wpdb();
			$repo = new SubjectRepository();
			$GLOBALS['_test_options'][ \Inc\Enums\Settings\OptionName::Subjects->value ] = array(
				'inf' => ( new SubjectDTO( 'inf', 'Информатика' ) )->toArray(),
			);
			self::assertFalse( $repo->setColor( 'missing', 'blue-6' ) );
			self::assertTrue( $repo->setColor( 'inf', 'orange-0' ) );
			self::assertTrue( $repo->save( new SubjectDTO( 'inf', 'Информатика ЕГЭ' ) ) );
			self::assertTrue( $repo->setArchived( 'inf', true ) );
			self::assertSame( 'orange-0', $repo->getByKey( 'inf' )->color );
			self::assertTrue( $repo->setColor( 'inf', null ) );
			self::assertNull( $repo->getByKey( 'inf' )->color );
			self::assertTrue( $repo->getByKey( 'inf' )->archived );
			self::assertSame( 'Информатика ЕГЭ', $repo->getByKey( 'inf' )->name );
		} finally {
			$GLOBALS['_test_options'] = $before;
			$GLOBALS['wpdb'] = $db;
		}
	}

	public function test_unknown_entity_is_rejected(): void {
		$this->avatars->expects( $this->never() )->method( 'set' );
		$_POST = array( 'entity' => 'course', 'key' => '1', 'attachment_id' => '5' );

		self::assertFalse( fs_test_capture_json( fn() => $this->cb->ajaxSaveAvatar() )->success );
	}

	public function test_unknown_subject_is_rejected(): void {
		$this->avatars->expects( $this->never() )->method( 'set' );
		$_POST = array( 'entity' => 'subject', 'key' => 'nope', 'attachment_id' => '5' );

		self::assertFalse( fs_test_capture_json( fn() => $this->cb->ajaxSaveAvatar() )->success );
	}

	public function test_unknown_group_is_rejected(): void {
		$this->groups->method( 'findById' )->with( 99 )->willReturn( null );
		$this->avatars->expects( $this->never() )->method( 'set' );
		$_POST = array( 'entity' => 'group', 'key' => '99', 'attachment_id' => '5' );

		self::assertFalse( fs_test_capture_json( fn() => $this->cb->ajaxSaveAvatar() )->success );
	}

	public function test_saves_subject_avatar(): void {
		$this->avatars->expects( $this->once() )->method( 'set' )->with( AvatarEntity::Subject, 'inf', 5 )->willReturn( true );
		$this->avatars->method( 'attachmentUrl' )->with( 5 )->willReturn( 'https://x/a.png' );
		$_POST = array( 'entity' => 'subject', 'key' => 'inf', 'attachment_id' => '5' );

		$r = fs_test_capture_json( fn() => $this->cb->ajaxSaveAvatar() );

		self::assertTrue( $r->success );
		self::assertSame( 'https://x/a.png', $r->payload['url'] );
	}

	public function test_saves_group_avatar(): void {
		$this->groups->method( 'findById' )->with( 7 )->willReturn( (object) array( 'id' => 7 ) );
		$this->avatars->expects( $this->once() )->method( 'set' )->with( AvatarEntity::Group, '7', 0 )->willReturn( true );
		$_POST = array( 'entity' => 'group', 'key' => '7', 'attachment_id' => '0' );

		self::assertTrue( fs_test_capture_json( fn() => $this->cb->ajaxSaveAvatar() )->success );
	}

	public function test_brand_needs_no_key(): void {
		$this->avatars->expects( $this->once() )->method( 'set' )->with( AvatarEntity::Brand, '', 8 )->willReturn( true );
		$_POST = array( 'entity' => 'brand', 'attachment_id' => '8' );

		self::assertTrue( fs_test_capture_json( fn() => $this->cb->ajaxSaveAvatar() )->success );
	}

	public function test_non_image_attachment_is_rejected(): void {
		$this->avatars->method( 'set' )->willReturn( false );
		$_POST = array( 'entity' => 'subject', 'key' => 'inf', 'attachment_id' => '5' );

		self::assertFalse( fs_test_capture_json( fn() => $this->cb->ajaxSaveAvatar() )->success );
	}
}
