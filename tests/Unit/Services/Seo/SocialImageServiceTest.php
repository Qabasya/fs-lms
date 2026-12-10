<?php

declare( strict_types=1 );

namespace Unit\Services\Seo;

use Inc\Services\Seo\SocialImageService;
use PHPUnit\Framework\TestCase;

class SocialImageServiceTest extends TestCase {

	private string $file;
	private SocialImageService $service;

	protected function setUp(): void {
		$this->service = new SocialImageService();
		$this->file = tempnam( sys_get_temp_dir(), 'fs-og-' );
		file_put_contents( $this->file, base64_decode( 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+/f9sAAAAASUVORK5CYII=' ) );
		$GLOBALS['_fs_test_original_image_paths'][7] = $this->file;
		$GLOBALS['_fs_test_original_image_urls'][7] = 'https://site.test/uploads/actual-original.png';
	}

	protected function tearDown(): void {
		unlink( $this->file );
		unset( $GLOBALS['_fs_test_original_image_paths'], $GLOBALS['_fs_test_original_image_urls'], $GLOBALS['_fs_test_url_to_attachment'] );
		parent::tearDown();
	}

	public function test_existing_original_replaces_url_and_metadata(): void {
		$image = array( 'id' => 7, 'url' => 'https://site.test/uploads/optimized.avif', 'width' => 300, 'height' => 200, 'type' => 'image/avif', 'alt' => 'Caption' );
		$this->assertSame(
			array( 'id' => 7, 'url' => 'https://site.test/uploads/actual-original.png', 'width' => 1, 'height' => 1, 'type' => 'image/png', 'alt' => 'Caption' ),
			$this->service->preferOriginal( $image )
		);
	}

	public function test_image_without_attachment_id_can_resolve_url(): void {
		$url = 'https://site.test/uploads/optimized.webp';
		$GLOBALS['_fs_test_url_to_attachment'][ $url ] = 7;
		$this->assertSame( 'https://site.test/uploads/actual-original.png', $this->service->preferOriginal( array( 'url' => $url ) )['url'] );
	}

	public function test_missing_or_unsupported_original_keeps_optimized_image(): void {
		$image = array( 'id' => 7, 'url' => 'https://site.test/uploads/optimized.avif' );
		$GLOBALS['_fs_test_original_image_paths'][7] = $this->file . '-missing';
		$this->assertSame( $image, $this->service->preferOriginal( $image ) );
		$GLOBALS['_fs_test_original_image_paths'][7] = $this->file;
		file_put_contents( $this->file, '<svg xmlns="http://www.w3.org/2000/svg"/>' );
		$this->assertSame( $image, $this->service->preferOriginal( $image ) );
	}

	public function test_compatible_custom_image_is_not_replaced(): void {
		$image = array( 'id' => 7, 'url' => 'https://site.test/uploads/custom.jpg' );
		$this->assertSame( $image, $this->service->preferOriginal( $image ) );
	}
}
