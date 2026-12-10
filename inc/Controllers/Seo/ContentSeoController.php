<?php

declare( strict_types=1 );

namespace Inc\Controllers\Seo;

use Inc\Callbacks\Seo\ContentSeoCallbacks;
use Inc\Contracts\ServiceInterface;
use Inc\Core\BaseController;

/**
 * Class ContentSeoController
 *
 * Хуки поисковых тегов и XML-карт заданий и статей. Вся логика — в {@see ContentSeoCallbacks}.
 *
 * Фильтры `rank_math/*` срабатывают только при активном Rank Math, без него
 * регистрация безвредна. Микроразметка и robots.txt от плагина не зависят.
 *
 * @package Inc\Controllers\Seo
 */
class ContentSeoController extends BaseController implements ServiceInterface {

	/**
	 * @param ContentSeoCallbacks $callbacks Обработчики поисковых тегов.
	 */
	public function __construct(
		private readonly ContentSeoCallbacks $callbacks,
	) {
		parent::__construct();
	}

	/**
	 * @return void
	 */
	public function register(): void {
		add_filter( 'rank_math/frontend/title', array( $this->callbacks, 'filterTitle' ) );
		add_filter( 'rank_math/frontend/description', array( $this->callbacks, 'filterDescription' ) );
		add_filter( 'rank_math/frontend/robots', array( $this->callbacks, 'filterRobots' ) );
		add_filter( 'rank_math/opengraph/facebook/og_description', array( $this->callbacks, 'filterOpenGraphDescription' ) );
		add_filter( 'rank_math/opengraph/twitter/twitter_description', array( $this->callbacks, 'filterTwitterDescription' ) );
		add_filter( 'rank_math/opengraph/facebook/og_title', array( $this->callbacks, 'filterSocialTitle' ) );
		add_filter( 'rank_math/opengraph/twitter/twitter_title', array( $this->callbacks, 'filterSocialTitle' ) );
		add_filter( 'rank_math/opengraph/facebook/image', array( $this->callbacks, 'filterSocialImage' ) );
		add_filter( 'rank_math/opengraph/twitter/image', array( $this->callbacks, 'filterSocialImage' ) );
		add_filter( 'rank_math/opengraph/facebook/image_array', array( $this->callbacks, 'filterSocialImageData' ), 99 );
		add_filter( 'rank_math/opengraph/twitter/image_array', array( $this->callbacks, 'filterSocialImageData' ), 99 );
		add_filter( 'rank_math/opengraph/type', array( $this->callbacks, 'filterSocialType' ) );
		add_filter( 'rank_math/schema/validated_data', array( $this->callbacks, 'filterSchema' ), 99 );

		add_filter( 'rank_math/sitemap/post_count/where', array( $this->callbacks, 'filterTaskSitemapWhere' ), 10, 2 );
		add_filter( 'rank_math/sitemap/get_posts/where', array( $this->callbacks, 'filterTaskSitemapWhere' ), 10, 2 );
		add_action( 'added_post_meta', array( $this->callbacks, 'invalidateBundleSitemap' ), 10, 3 );
		add_action( 'deleted_post_meta', array( $this->callbacks, 'invalidateBundleSitemap' ), 10, 3 );

		add_action( 'wp_head', array( $this->callbacks, 'printSchema' ), 20 );

		// Приоритет выше, чем у Rank Math и WooCommerce: дописываем в готовый текст.
		add_filter( 'robots_txt', array( $this->callbacks, 'filterRobotsTxt' ), 99, 2 );
	}
}
