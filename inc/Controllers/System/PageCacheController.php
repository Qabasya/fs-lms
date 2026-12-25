<?php

declare( strict_types=1 );

namespace Inc\Controllers\System;

use Inc\Contracts\ServiceInterface;
use Inc\Enums\Wp\PageRoutes;

/** Prevent full-page cache writes, independently of the WordPress object cache. */
final class PageCacheController implements ServiceInterface {

	public function register(): void {
		// The current user is available at init. WordPress supplies no-cache HTTP
		// headers for logged-in frontend requests and admin-ajax.php itself.
		add_action( 'init', array( $this, 'excludeLoggedIn' ), 0 );
		// Conditional page tags are only reliable once the main query is ready.
		add_action( 'template_redirect', array( $this, 'excludePrivateRoutes' ), 0 );
	}

	public function excludeLoggedIn(): void {
		if ( is_user_logged_in() ) {
			$this->disablePageCache();
		}
	}

	public function excludePrivateRoutes(): void {
		if ( PageRoutes::UserProfile->isCurrent() || PageRoutes::SignIn->isCurrent() ) {
			$this->disablePageCache();
		}
	}

	private function disablePageCache(): void {
		// This signals cache plugins reached after WordPress loads, not a bypass
		// of an early advanced-cache.php drop-in or an external reverse proxy.
		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true );
		}
	}
}
