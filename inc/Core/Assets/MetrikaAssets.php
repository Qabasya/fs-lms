<?php

declare( strict_types=1 );

namespace Inc\Core\Assets;

use Inc\Enums\Wp\PageRoutes;

/**
 * На внутренних страницах счётчик не выводится даже при согласии на cookie.
 * Не зависит от порядка подключения wp-yandex-metrika и баннера темы.
 */
class MetrikaAssets {

	public function __construct( private readonly PublicContentAssets $contentAssets ) {}

	/** Сопоставляем целый сегмент URL, включая вложенные страницы и query string. */
	public function isExcludedPath( string $uri, string $homeUrl ): bool {
		$path = trim( (string) wp_parse_url( $uri, PHP_URL_PATH ), '/' );
		$base = trim( (string) wp_parse_url( $homeUrl, PHP_URL_PATH ), '/' );
		if ( '' !== $base ) {
			if ( ! str_starts_with( $path, $base . '/' ) ) {
				return false;
			}
			$path = substr( $path, strlen( $base ) + 1 );
		}

		$segment = explode( '/', $path, 2 )[0];
		return in_array( $segment, array( 'shop', 'cart', 'checkout', PageRoutes::UserProfile->value ), true );
	}

	public function start(): void {
		if ( is_admin() || wp_doing_ajax() || wp_is_json_request() || is_feed() || is_robots() || is_embed() || is_trackback() ) {
			return;
		}
		if ( ! $this->isExcludedPath( (string) ( $_SERVER['REQUEST_URI'] ?? '' ), home_url() )
			&& ! $this->contentAssets->isPrivateRoute()
			&& ! ( function_exists( 'is_shop' ) && ( is_shop() || is_cart() || is_checkout() || is_account_page() ) ) ) {
			return;
		}

		// Буфер целой страницы, поверх которого тема может отложить счётчик до
		// согласия. Убираем и отложенный счётчик, и скрипты e-commerce плагина.
		ob_start( array( $this, 'filter' ) );
	}

	public function filter( string $html ): string {
		if ( false === stripos( substr( $html, 0, 1024 ), '<html' ) ) {
			return $html;
		}

		// Ищем открывающие/закрывающие теги по отдельности: длинные inline-
		// скрипты SPA не должны попадать под ограничения стека PCRE.
		$result = '';
		$offset = 0;
		while ( preg_match( '~<(script|noscript)\b[^>]*>~i', $html, $match, PREG_OFFSET_CAPTURE, $offset ) ) {
			$start = $match[0][1];
			$tag   = strtolower( $match[1][0] );
			$end   = stripos( $html, '</' . $tag . '>', $start + strlen( $match[0][0] ) );
			if ( false === $end ) {
				break;
			}
			$end += strlen( $tag ) + 3;
			$element = substr( $html, $start, $end - $start );

			$result .= substr( $html, $offset, $start - $offset );
			if ( ! $this->isMetrikaElement( $element, $match[0][0] ) ) {
				$result .= $element;
			}
			$offset = $end;
		}
		return $result . substr( $html, $offset );
	}

	private function isMetrikaElement( string $element, string $openingTag ): bool {
		return (bool) preg_match( '~mc\.yandex\.(?:ru|com)/(?:metrika/|watch/)~i', $element )
			|| (bool) preg_match( '~\b(?:id|src)\s*=\s*["\'][^"\']*wp-yandex-metrika[_/]~i', $openingTag );
	}
}
