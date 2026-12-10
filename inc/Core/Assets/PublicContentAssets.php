<?php

declare( strict_types=1 );

namespace Inc\Core\Assets;

use Inc\DTO\Article\ArticlePageDTO;
use Inc\DTO\Task\TaskPageDTO;
use Inc\Enums\Wp\PageRoutes;

/**
 * Ограничивает тяжёлые внешние ресурсы на уже подготовленных страницах банка.
 * Изолированные плееры, контрольные, магазин и неизвестные шаблоны не затрагиваются.
 */
class PublicContentAssets {

	/** HTML со всем доступным на странице содержимым, включая скрытые вкладки. */
	public function renderedContent(): ?string {
		$task = get_query_var( 'fs_task_data' );
		if ( $task instanceof TaskPageDTO && null !== $task->post ) {
			$parts = array( $task->content->condition, $task->content->answer, $task->content->text );
			foreach ( $task->tabs as $tab ) {
				if ( ! $tab->is_code ) {
					$parts[] = $tab->content;
				}
			}
			return implode( "\n", $parts );
		}

		$article = get_query_var( 'fs_article_data' );
		if ( $article instanceof ArticlePageDTO && null !== $article->post ) {
			return $article->content->html;
		}
		return null;
	}

	public function needsMathJax( string $html ): bool {
		return str_contains( $html, '\\(' ) || str_contains( $html, '\\[' )
			|| str_contains( $html, '\\begin{' ) || str_contains( $html, '[latexpage]' )
			|| (bool) preg_match( '/\bfs-mathjax\b/i', $html );
	}

	public function needsKatex( string $html ): bool {
		return (bool) preg_match( '/katex|\\[latex(?:\\s|\\])/i', $html );
	}

	public function needsQuickLatex( string $html ): bool {
		return (bool) preg_match( '/quicklatex|\\bql-|\\[latex(?:page|\\s|\\])/i', $html );
	}

	public function needsWooCommerce( string $html ): bool {
		return (bool) preg_match( '/woocommerce|wc-block|add[_-]to[_-]cart|shop_table|data-product_id/i', $html );
	}

	/** KaTeX может быть настроен на условную загрузку; его очереди уже зарегистрированы в init. */
	public function enqueueKatex(): void {
		if ( wp_script_is( 'katex', 'registered' ) ) {
			wp_enqueue_style( 'katex' );
			wp_enqueue_script( 'katex' );
			wp_enqueue_script( 'katex-render' );
		}
	}

	public function isPrivateRoute(): bool {
		return PageRoutes::UserProfile->isCurrent()
			|| apply_filters( 'fs_lms_is_player_route', false )
			|| apply_filters( 'fs_lms_is_kege_route', false )
			|| apply_filters( 'fs_lms_is_assessment_route', false );
	}

	/** Убираем только глобальные очереди плагинов, когда их разметка отсутствует. */
	public function optimize(): void {
		if ( $this->isPrivateRoute() ) {
			return;
		}
		$html = $this->renderedContent();
		if ( null === $html ) {
			// Формулы в динамическом тренажёре могут появиться после AJAX.
			// Статические ресурсы WooCommerce не нужны секциям банка без виджетов магазина.
			$section = get_query_var( 'fs_subject_section' );
			if ( is_string( $section ) && '' !== $section ) {
				$this->optimizeWooCommerce( $section );
			}
			return;
		}

		if ( $this->needsKatex( $html ) ) {
			$this->enqueueKatex();
		} else {
			wp_dequeue_script( 'katex-render' );
			wp_dequeue_script( 'katex' );
			wp_dequeue_style( 'katex' );
			// KaTeX добавляет render.js ещё раз непосредственно в wp_footer.
			remove_action( 'wp_footer', 'katex_enable' );
			remove_action( 'loop_end', 'katex_resources_enqueue_conditionally' );
		}

		if ( ! $this->needsQuickLatex( $html ) ) {
			wp_dequeue_style( 'wp-quicklatex-format' );
			wp_dequeue_script( 'wp-quicklatex-frontend' );
			remove_action( 'wp_print_scripts', 'quicklatex_frontend_scripts' );
		}

		$this->optimizeWooCommerce( $html );
	}

	private function optimizeWooCommerce( string $html ): void {
		// В собственной теме шапка содержит обычную ссылку на корзину.
		// В других темах мини-корзина может требовать Woo на всех страницах.
		if ( 'fs-lms-theme' !== get_template() || $this->needsWooCommerce( $html ) ) {
			return;
		}

		foreach ( array( 'woocommerce-general', 'woocommerce-layout', 'woocommerce-smallscreen', 'woocommerce-blocktheme', 'wc-blocks-style', 'woocommerce-inline', 'brands-styles' ) as $handle ) {
			wp_dequeue_style( $handle );
		}
		foreach ( array( 'vc_woocommerce-add-to-cart-js', 'wc-add-to-cart', 'woocommerce', 'wc-cart-fragments', 'wc-order-attribution', 'sourcebuster-js' ) as $handle ) {
			wp_dequeue_script( $handle );
		}
	}
}
