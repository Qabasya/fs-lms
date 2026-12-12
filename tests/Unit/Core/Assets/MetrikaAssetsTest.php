<?php

declare( strict_types=1 );

namespace Unit\Core\Assets;

use Inc\Core\Assets\MetrikaAssets;
use Inc\Core\Assets\PublicContentAssets;
use PHPUnit\Framework\TestCase;

class MetrikaAssetsTest extends TestCase {

	public function test_internal_paths_include_nested_pages_and_query_strings(): void {
		$assets = new MetrikaAssets( new PublicContentAssets() );
		foreach ( array( '/shop', '/shop/?category=math', '/shop/page/2/', '/cart/', '/checkout/order-pay/42/', '/profile/?screen=works', '/profile/lessons/' ) as $path ) {
			self::assertTrue( $assets->isExcludedPath( $path, 'https://future-step.ru/' ), $path );
		}
		foreach ( array( '/', '/shopping/', '/cartoon/', '/profile-info/', '/inf_ege/trainer/', '/?next=/profile/' ) as $path ) {
			self::assertFalse( $assets->isExcludedPath( $path, 'https://future-step.ru/' ), $path );
		}
		self::assertTrue( $assets->isExcludedPath( '/wp/profile/', 'https://example.org/wp/' ) );
		self::assertFalse( $assets->isExcludedPath( '/profile/', 'https://example.org/wp/' ) );
	}

	public function test_filter_removes_counter_even_if_deferred_by_cookie_banner(): void {
		$assets = new MetrikaAssets( new PublicContentAssets() );
		$largeScript = '<script>window.fs_lms_vars=' . str_repeat( 'x', 100000 ) . ';</script>';
		$other = '<script src="/wp-content/plugins/woocommerce/assets/js/cart.js"></script>';
		$stub = '<script>window.ym=window.ym||function(){};</script>';
		$html = '<html><head>' . $largeScript . $stub
			. '<script type="text/plain" data-fs-consent="analytics">(window,document,"script","https://mc.yandex.ru/metrika/tag.js","ym");</script>'
			. '<script id="wp-yandex-metrika_YmEc-js" src="/wp-content/plugins/wp-yandex-metrika/assets/js/YmEc.min.js"></script>'
			. '<script id="wp-yandex-metrika_YmEc-js-after">window.tmpwpym={};</script>'
			. $other . '</head><body><noscript><img src="https://mc.yandex.ru/watch/1234"></noscript>'
			. '<noscript>Включите JavaScript</noscript><script src="https://mc.yandex.ru/metrika/tag.js"></script></body></html>';
		self::assertSame(
			'<html><head>' . $largeScript . $stub . $other . '</head><body><noscript>Включите JavaScript</noscript></body></html>',
			$assets->filter( $html )
		);
	}

	public function test_non_html_response_is_untouched(): void {
		$assets = new MetrikaAssets( new PublicContentAssets() );
		$body = '{"script":"https://mc.yandex.ru/metrika/tag.js"}';
		self::assertSame( $body, $assets->filter( $body ) );
	}
}
