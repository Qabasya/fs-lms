<?php

declare( strict_types=1 );

namespace Inc\Callbacks\Seo;

use Inc\Core\BaseController;
use Inc\Enums\Wp\PostMetaName;
use Inc\Enums\Wp\SubjectPageType;
use Inc\Managers\Wp\PostManager;
use Inc\Repositories\OptionsRepositories\SubjectRepository;
use Inc\Repositories\OptionsRepositories\SubjectPagesRepository;
use Inc\Services\Seo\ContentSeoService;
use Inc\Services\Seo\ContentSeoTextBuilder;
use Inc\Services\Seo\SocialImageService;
use Inc\Services\Subject\PostTypeResolver;

/**
 * Class ContentSeoCallbacks
 *
 * Обработчики поисковых тегов публичных страниц банков. Хуки регистрирует
 * {@see \Inc\Controllers\Seo\ContentSeoController}, тексты и данные собирает
 * {@see ContentSeoService}.
 *
 * @package Inc\Callbacks\Seo
 *
 * ### Что делает
 *
 * - Подменяет `title` и `description` заданий и описание статей, пока редактор не задал свои
 *   в поле SEO-плагина (ручное значение всегда главнее).
 * - Закрывает от индекса страницы разделов с параметрами фильтров: это дубли учебника
 *   и тренажёра с тем же содержимым.
 * - Убирает дочерние записи связок из XML-карт заданий.
 * - Печатает микроразметку заданий и статей.
 * - Добавляет `Clean-param` в robots.txt — директиву Яндекса, которую редактор Rank Math
 *   не принимает при сохранении, а через фильтр она проходит.
 */
class ContentSeoCallbacks extends BaseController {

	/** Параметры адреса, по которым страница раздела превращается в дубль. */
	private const FILTER_PARAMS = array( 'filters', 'task_type' );

	/** Метки, которые не меняют содержимое страницы: Яндекс склеивает такие адреса. */
	private const CLEAN_PARAMS = array( 'task_type', 'utm_source', 'utm_medium', 'utm_campaign', 'utm_term', 'utm_content', 'yclid', 'ysclid' );

	/** Постмета Rank Math: заголовок, заданный редактором вручную. */
	private const MANUAL_TITLE_META = 'rank_math_title';

	/** Постмета Rank Math: описание, заданное редактором вручную. */
	private const MANUAL_DESCRIPTION_META = 'rank_math_description';

	private bool $schema_handled = false;

	/**
	 * @param ContentSeoService $seo   Сервис данных поисковых тегов.
	 * @param PostManager       $posts Менеджер записей.
	 * @param SubjectRepository $subjects Репозиторий предметов.
	 */
	public function __construct(
		private readonly ContentSeoService $seo,
		private readonly PostManager $posts,
		private readonly SubjectRepository $subjects,
		private readonly SubjectPagesRepository $subjectPages,
		private readonly SocialImageService $socialImages,
	) {
		parent::__construct();
	}

	/**
	 * Заголовок задания вместо рабочего имени записи.
	 *
	 * Фильтр Rank Math отдаёт уже собранный заголовок с названием сайта, поэтому
	 * хвост «разделитель + сайт» приклеиваем здесь же.
	 *
	 * @param string $title Заголовок от SEO-плагина.
	 *
	 * @return string
	 */
	public function filterTitle( string $title ): string {
		$post = $this->currentPost();

		if ( null === $post || $this->hasManual( $post, self::MANUAL_TITLE_META ) ) {
			return $title;
		}

		$own = $this->seo->taskTitle( $post );

		return '' === $own ? $title : sprintf( '%s %s %s', $own, $this->separator(), get_bloginfo( 'name' ) );
	}

	/**
	 * Описание задания и статьи.
	 *
	 * @param string $description Описание от SEO-плагина.
	 *
	 * @return string
	 */
	public function filterDescription( string $description ): string {
		$post = $this->currentPost();

		if ( null === $post || $this->hasManual( $post, self::MANUAL_DESCRIPTION_META ) ) {
			return $description;
		}

		$own = $this->seo->taskDescription( $post );

		if ( '' === $own ) {
			$own = $this->seo->articleDescription( $post );
		}

		return '' === $own ? $description : $own;
	}


	/** Социальное описание независимо от поискового сниппета. */
	public function filterOpenGraphDescription( string $description ): string {
		return $this->socialDescription( $description, ContentSeoTextBuilder::SOCIAL_DESCRIPTION_LIMIT );
	}

	public function filterTwitterDescription( string $description ): string {
		return $this->socialDescription( $description, ContentSeoTextBuilder::TWITTER_DESCRIPTION_LIMIT );
	}

	private function socialDescription( string $description, int $limit ): string {
		$post = $this->currentPost();
		if ( null === $post ) {
			if ( '' !== trim( $description ) || ! is_page() ) {
				return $description;
			}
			$location = $this->subjectPages->locate( (int) get_queried_object_id() );
			$subject = $this->subjects->getByKey( $location['key'] ?? '' );
			if ( null === $subject ) {
				return $description;
			}
			return match ( $location['type'] ?? null ) {
				SubjectPageType::Articles => $subject->name . ' — учебник: теория, статьи и разборы заданий.',
				SubjectPageType::Trainer  => $subject->name . ' — тренажёр: задания для практики и подготовки.',
				SubjectPageType::Courses  => $subject->name . ' — каталог курсов.',
				default                   => $description,
			};
		}

		return $this->seo->socialDescription( $post, $limit ) ?: $description;
	}

	public function filterSocialTitle( string $title ): string {
		$post = $this->currentPost();
		if ( null === $post || '' !== trim( $title ) ) {
			return $title;
		}

		return $this->seo->taskTitle( $post ) ?: $post->post_title;
	}

	/** Rank Math обычно передаёт обложку записи или общую картинку. */
	public function filterSocialImage( string $url ): string {
		if ( '' !== $url || ! is_singular() ) {
			return $url;
		}
		$post = get_queried_object();
		if ( ! $post instanceof \WP_Post || 'publish' !== $post->post_status || '' !== $post->post_password ) {
			return $url;
		}

		$image = $this->posts->getThumbnailUrl( $post->ID, 'large' ) ?: (string) get_site_icon_url( 512 );
		if ( '' === $image && function_exists( 'fs_lms_theme_seo_image' ) ) {
			return (string) fs_lms_theme_seo_image();
		}

		return $image;
	}

	/** Для OG и Twitter берём оригинал, сохранённый TheDock, если он совместим. */
	public function filterSocialImageData( mixed $image ): mixed {
		// Rank Math passes an empty string when no image has been selected.
		return is_array( $image ) ? $this->socialImages->preferOriginal( $image ) : $image;
	}

	public function filterSocialType( string $type ): string {
		return is_page() ? 'website' : $type;
	}

	/** Единая цепочка крошек в Rank Math и резервном JSON-LD. */
	public function filterSchema( array $data ): array {
		$post = $this->currentPost();
		if ( null !== $post ) {
			$isTask        = PostTypeResolver::isTaskPostType( $post->post_type );
			$articleFound  = false;
			$resourceFound = false;
			$resourceId    = '';
			$breadcrumbId  = '';
			foreach ( $data as $key => $node ) {
				$types = (array) ( $node['@type'] ?? array() );
				if ( in_array( 'BreadcrumbList', $types, true ) ) {
					unset( $data[ $key ] );
				} elseif ( array_intersect( array( 'Article', 'BlogPosting', 'NewsArticle' ), $types ) ) {
					if ( $isTask ) {
						unset( $data[ $key ] );
					} else {
						$data[ $key ] = $this->seo->enrichArticle( $node, $post );
						$articleFound = true;
						$resourceId   = $node['@id'] ?? '';
					}
				} elseif ( $isTask && in_array( 'LearningResource', $types, true ) ) {
					$data[ $key ]['about'] = $this->seo->topics( $post );
					$resourceFound         = true;
					$resourceId            = $node['@id'] ?? '';
				}
			}

			foreach ( $this->seo->schemaGraph( $post, true ) as $node ) {
				if ( ( 'Article' === $node['@type'] && $articleFound ) || ( 'LearningResource' === $node['@type'] && $resourceFound ) ) {
					continue;
				}
				$data[] = $node;
				if ( 'BreadcrumbList' === $node['@type'] ) {
					$breadcrumbId = $node['@id'];
				} else {
					$resourceId = $node['@id'];
				}
			}

			foreach ( $data as $key => $node ) {
				if ( ! in_array( 'WebPage', (array) ( $node['@type'] ?? array() ), true ) ) {
					continue;
				}
				if ( '' !== $breadcrumbId ) {
					$data[ $key ]['breadcrumb'] = array( '@id' => $breadcrumbId );
				}
				if ( '' !== $resourceId ) {
					$data[ $key ]['mainEntity'] = array( '@id' => $resourceId );
				}
			}

			$this->schema_handled = true;
			return $data;
		}

		$collection = $this->collectionSchema();
		if ( array() === $collection ) {
			return $data;
		}

		$articleIds = array();
		foreach ( $data as $key => $node ) {
			$types = (array) ( $node['@type'] ?? array() );
			if ( array_intersect( array( 'Article', 'BlogPosting', 'NewsArticle' ), $types ) ) {
				$articleIds[] = $node['@id'] ?? '';
				unset( $data[ $key ] );
			}
		}

		foreach ( $data as $key => $node ) {
			if ( ( $node['@id'] ?? '' ) === $collection[0]['@id'] || array_intersect( array( 'WebPage', 'CollectionPage' ), (array) ( $node['@type'] ?? array() ) ) ) {
				if ( in_array( $node['mainEntity']['@id'] ?? null, $articleIds, true ) ) {
					unset( $node['mainEntity'] );
				}
				$collection[0] = array_merge( $node, $collection[0] );
				unset( $data[ $key ] );
				break;
			}
		}

		$this->schema_handled = true;
		return array_merge( $data, $collection );
	}

	/** Схема каталога; карточки передаёт рендер текущего раздела. */
	private function collectionSchema(): array {
		if ( ! is_page() ) {
			return array();
		}
		$post = get_queried_object();
		if ( ! $post instanceof \WP_Post ) {
			return array();
		}
		$location = $this->subjectPages->locate( $post->ID );
		if ( ! in_array( $location['type'] ?? null, array( SubjectPageType::Trainer, SubjectPageType::Articles, SubjectPageType::Courses ), true ) ) {
			return array();
		}
		$payload = $this->isFilteredRequest() ? array() : (array) apply_filters( 'fs_lms_seo_collection_items', array() );
		$url     = (string) ( $payload['canonical'] ?? get_permalink( $post ) );
		$page    = array(
			'@type' => 'CollectionPage',
			'@id'   => $url . '#webpage',
			'url'   => $url,
			'name'  => $post->post_title,
		);
		$items   = array();
		foreach ( $payload['items'] ?? array() as $item ) {
			$items[] = array(
				'@type'    => 'ListItem',
				'position' => count( $items ) + 1,
				'name'     => $item['title'],
				'url'      => $item['url'],
			);
		}
		if ( array() === $items ) {
			return array( $page );
		}
		$list               = array(
			'@type'           => 'ItemList',
			'@id'             => $url . '#items',
			'itemListElement' => $items,
		);
		$page['mainEntity'] = array( '@id' => $list['@id'] );
		return array( $page, $list );
	}

	/**
	 * Страницы с параметрами фильтров — `noindex, follow`.
	 *
	 * @param array<string, string> $robots Директивы SEO-плагина.
	 *
	 * @return array<string, string>
	 */
	public function filterRobots( array $robots ): array {
		if ( $this->isFilteredRequest() ) {
			$robots['index'] = 'noindex';
		}

		return $robots;
	}

	/**
	 * Rank Math использует алиас p в запросах подсчёта и выборки XML-карты.
	 */
	public function filterTaskSitemapWhere( string $where, string $post_type ): string {
		return $this->isTaskSitemapType( $post_type ) ? $where . $this->posts->bundleChildExclusionSql() : $where;
	}

	/**
	 * Метка может быть записана отдельно от save_post. Rank Math сбросит карту
	 * типа записи и индекс карт в конце запроса.
	 */
	public function invalidateBundleSitemap( int|array $meta_ids, int $post_id, string $meta_key ): void {
		if ( PostMetaName::TaskBundleParentId->value !== $meta_key || ! has_action( 'rank_math/sitemap/invalidate_object_type' ) ) {
			return;
		}

		$post = $this->posts->get( $post_id );
		if ( null !== $post && $this->isTaskSitemapType( $post->post_type ) ) {
			do_action( 'rank_math/sitemap/invalidate_object_type', 'post', $post_id );
		}
	}

	private function isTaskSitemapType( string $post_type ): bool {
		$subject = PostTypeResolver::subjectFromTaskPostType( $post_type );

		return '' !== $subject && ( $this->subjects->getByKey( $subject )?->hasBank ?? false );
	}

	/**
	 * Микроразметка задания и статьи в `<head>`.
	 *
	 * Печатаем сами, а не через фильтр SEO-плагина: у типов записей с отключённой схемой
	 * Rank Math не выводит ничего, и фильтр бы не сработал.
	 *
	 * @return void
	 */
	public function printSchema(): void {
		$post = $this->currentPost();

		if ( $this->schema_handled ) {
			return;
		}

		$graph = null === $post ? $this->collectionSchema() : $this->seo->schemaGraph( $post, true );

		if ( array() === $graph ) {
			return;
		}

		printf(
			'<script type="application/ld+json">%s</script>' . "\n",
			wp_json_encode(
				array(
					'@context' => 'https://schema.org',
					'@graph'   => $graph,
				),
				JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG
			)
		);
	}

	/**
	 * `Clean-param` для Яндекса в конец виртуального robots.txt.
	 *
	 * @param string $output Содержимое robots.txt.
	 * @param bool   $is_public Открыт ли сайт для индексации.
	 *
	 * @return string
	 */
	public function filterRobotsTxt( string $output, bool $is_public ): string {
		if ( ! $is_public || str_contains( $output, 'Clean-param' ) ) {
			return $output;
		}

		return rtrim( $output ) . "\n\nClean-param: " . implode( '&', self::CLEAN_PARAMS ) . "\n";
	}

	/**
	 * Открытая запись задания или статьи; null — другая страница.
	 *
	 * @return \WP_Post|null
	 */
	private function currentPost(): ?\WP_Post {
		if ( is_admin() || ! is_singular() ) {
			return null;
		}

		$post = get_queried_object();

		return $post instanceof \WP_Post && 'publish' === $post->post_status && '' === $post->post_password && $this->seo->isManaged( $post ) ? $post : null;
	}

	/**
	 * Задал ли редактор своё значение в поле SEO-плагина.
	 *
	 * @param \WP_Post $post Запись.
	 * @param string   $meta Ключ постметы.
	 *
	 * @return bool
	 */
	private function hasManual( \WP_Post $post, string $meta ): bool {
		$value = $this->posts->getMeta( $post->ID, $meta );

		return is_string( $value ) && '' !== trim( $value );
	}

	/**
	 * Разделитель заголовков из настроек Rank Math.
	 *
	 * @return string
	 */
	private function separator(): string {
		if ( class_exists( '\RankMath\Helper' ) ) {
			$separator = \RankMath\Helper::get_settings( 'titles.title_separator' );

			if ( is_string( $separator ) && '' !== $separator ) {
				return $separator;
			}
		}

		return '-';
	}

	/**
	 * Адрес — дубль страницы раздела из-за параметров фильтров.
	 *
	 * @return bool
	 */
	private function isFilteredRequest(): bool {
		if ( is_admin() ) {
			return false;
		}

		foreach ( self::FILTER_PARAMS as $param ) {
			if ( isset( $_GET[ $param ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- только проверка наличия параметра, значение не читается.
				return true;
			}
		}

		return false;
	}
}
