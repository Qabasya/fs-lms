<?php

declare(strict_types=1);

namespace Inc\Core\Assets;

use Inc\Enums\Access\Capability;
use Inc\Enums\Wp\PageRoutes;
use Inc\Shared\Traits\Sanitizer;

/** Resource policy for the bare profile SPA only; other frontend routes and wp-admin are untouched. */
final class ProfileAssets {
	use Sanitizer;

	public function isProfile(): bool {
		return is_user_logged_in() && PageRoutes::UserProfile->isCurrent();
	}

	/** The explicit avatar deep link is the only profile screen that opens wp.media. */
	public function needsManageMedia(): bool {
		if ( ! $this->isProfile() ) {
			return false;
		}
		$tab = $this->sanitizeKey( 'tab', 'GET' );
		$avatar = $this->sanitizeKey( 'avatar', 'GET' );
		return 'manage' === $this->sanitizeKey( 'zone', 'GET' )
			&& 'manage-settings' === $this->sanitizeKey( 'screen', 'GET' )
			&& ( ( in_array( $tab, array( 'directories', 'learning' ), true ) && '' !== $avatar ) || ( in_array( $tab, array( 'avatars', 'appearance' ), true ) && ( 'brand' === $avatar || ctype_digit( $avatar ) || str_starts_with( $avatar, 'subject-' ) ) ) )
			&& current_user_can( Capability::ManageLmsPlatform->value )
			&& current_user_can( Capability::UploadFiles->value );
	}

	/** RML's documented asset filter avoids the entire media/React dependency tree at its source. */
	public function skipMediaLibrary( bool $skip, string $context ): bool {
		return $skip || ( 'wp_enqueue_scripts' === $context && $this->isProfile() && ! $this->needsManageMedia() );
	}

	/**
	 * The profile has no storefront, theme header, carousel or theme AJAX forms.
	 * Dequeue only audited handles, not WP dependencies or unknown extension assets.
	 * Keep consent, admin bar, Rank Math and both formula engines: SPA screens may
	 * need them after navigation. A retained dependent can still resolve a dequeued handle.
	 */
	public function prune(): void {
		if ( ! $this->isProfile() ) {
			return;
		}
		foreach ( array( 'wc-add-to-cart', 'woocommerce', 'wc-cart-fragments', 'wc-order-attribution', 'sourcebuster-js', 'fs-lms-theme' ) as $handle ) {
			wp_dequeue_script( $handle );
		}
		foreach ( array( 'woocommerce-layout', 'woocommerce-general', 'woocommerce-smallscreen', 'woocommerce-blocktheme', 'woocommerce-inline', 'wc-blocks-style', 'brands-styles', 'fs-lms-theme-splide', 'fs-lms-theme-woocommerce', 'fs-lms-theme', 'fs-lms-theme-fonts' ) as $handle ) {
			wp_dequeue_style( $handle );
		}
	}
}
