<?php

declare( strict_types=1 );

namespace Unit\Callbacks\Seo;

use Inc\Callbacks\Seo\ContentSeoCallbacks;
use Inc\Managers\Wp\PostManager;
use Inc\Repositories\OptionsRepositories\SubjectRepository;
use Inc\Repositories\OptionsRepositories\SubjectPagesRepository;
use Inc\Services\Seo\ContentSeoService;
use Inc\Services\Seo\SocialImageService;
use PHPUnit\Framework\TestCase;

class ContentSeoCallbacksTest extends TestCase {

	private function callbacks( SocialImageService $images ): ContentSeoCallbacks {
		return new ContentSeoCallbacks(
			$this->createStub( ContentSeoService::class ),
			$this->createStub( PostManager::class ),
			$this->createStub( SubjectRepository::class ),
			$this->createStub( SubjectPagesRepository::class ),
			$images
		);
	}

	public function test_missing_image_is_passed_through_without_calling_image_service(): void {
		$images = $this->createMock( SocialImageService::class );
		$images->expects( self::never() )->method( 'preferOriginal' );
		$callbacks = $this->callbacks( $images );

		self::assertSame( '', $callbacks->filterSocialImageData( '' ) );
		self::assertNull( $callbacks->filterSocialImageData( null ) );
		self::assertFalse( $callbacks->filterSocialImageData( false ) );
	}

	public function test_image_array_still_uses_original_image_service(): void {
		$image = array( 'url' => 'https://site.test/uploads/optimized.avif' );
		$original = array( 'url' => 'https://site.test/uploads/original.png' );
		$images = $this->createMock( SocialImageService::class );
		$images->expects( self::once() )->method( 'preferOriginal' )->with( $image )->willReturn( $original );

		self::assertSame( $original, $this->callbacks( $images )->filterSocialImageData( $image ) );
	}
}
