<?php

declare( strict_types=1 );

namespace Unit\Core\Assets;

use Inc\Core\Assets\PublicContentAssets;
use PHPUnit\Framework\TestCase;

class PublicContentAssetsTest extends TestCase {
	public function test_plain_turtle_problem_does_not_need_math_or_store(): void {
		$assets = new PublicContentAssets();
		$html = '<p>Исполнитель Черепаха движется по плоскости.</p><p>Определите периметр.</p>';

		self::assertFalse( $assets->needsMathJax( $html ) );
		self::assertFalse( $assets->needsKatex( $html ) );
		self::assertFalse( $assets->needsQuickLatex( $html ) );
		self::assertFalse( $assets->needsWooCommerce( $html ) );
	}

	public function test_formula_formats_are_distinguished(): void {
		$assets = new PublicContentAssets();

		self::assertTrue( $assets->needsMathJax( '<p>\\(F(n)=n\\)</p>' ) );
		self::assertTrue( $assets->needsMathJax( '<p>\\[x^2\\]</p>' ) );
		self::assertTrue( $assets->needsKatex( '<span class="katex-eq" data-katex-display="false">x^2</span>' ) );
		self::assertTrue( $assets->needsKatex( '<span class="katex">...</span>' ) );
		self::assertTrue( $assets->needsQuickLatex( '<img class="ql-img" src="/quicklatex/formula.png">' ) );
		self::assertTrue( $assets->needsQuickLatex( '[latexpage]' ) );
		self::assertFalse( $assets->needsMathJax( '<span class="katex">x</span>' ) );
	}

	public function test_woocommerce_embeds_remain_enabled(): void {
		$assets = new PublicContentAssets();
		self::assertTrue( $assets->needsWooCommerce( '<div class="wp-block-woocommerce-product-button"></div>' ) );
		self::assertTrue( $assets->needsWooCommerce( '<a class="add_to_cart_button" data-product_id="7">Купить</a>' ) );
	}

	public function test_author_can_force_either_engine_with_a_css_class(): void {
		$assets = new PublicContentAssets();
		self::assertTrue( $assets->needsMathJax( '<p class="fs-mathjax">Формула</p>' ) );
		self::assertFalse( $assets->needsKatex( '<p class="fs-mathjax">Формула</p>' ) );
		self::assertTrue( $assets->needsKatex( '<p class="fs-katex">Формула</p>' ) );
		self::assertFalse( $assets->needsMathJax( '<p class="fs-katex">Формула</p>' ) );
	}
}
