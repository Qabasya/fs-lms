<?php

declare(strict_types=1);

namespace Inc\Core;

use Inc\Contracts\ServiceInterface;
use Inc\Core\Assets\AdminAssets;
use Inc\Core\Assets\BundleLoader;
use Inc\Core\Assets\FrontendAssets;
use Inc\Core\Assets\MetrikaAssets;
use Inc\Core\Assets\ProfileAssets;

/**
 * Class Enqueue
 *
 * Фасад подключения скриптов и стилей плагина: регистрирует хуки и делегирует
 * слою Core\Assets (Т14.4). Правило «все wp_localize_script — только в слое
 * Core/Assets (фасад Enqueue)» сохраняется: вызовы живут в AdminAssets /
 * FrontendAssets / BundleLoader, шаблоны глобалов не локализуют.
 *
 * @package Inc\Core
 * @implements ServiceInterface
 *
 * ### Раскладка слоя Assets:
 *
 * - {@see AdminAssets}          — гейт экрана + базовый admin-стек + локализации
 * - {@see Assets\AdminLocalizations} — реестр window-переменных админки
 * - {@see FrontendAssets}       — роутинг SPA/общий стек + публичные локализации
 * - {@see BundleLoader}         — примитивы (шрифты/FA/MathJax) + SPA-бандлы
 *
 * Модалки Confirm/Alert в admin_footer — Controllers\System\AdminFooterModalsController
 * (рендер разметки, не ассеты).
 */
class Enqueue implements ServiceInterface {

	public function __construct( private readonly DeferredCallbacks $deferred ) {}

	/**
	 * Регистрация всех хуков подключения ресурсов.
	 *
	 * @return void
	 */
	public function register(): void {
		// 'admin_enqueue_scripts' — хук для подключения ресурсов в админ-панели
		add_action( 'admin_enqueue_scripts', $this->deferred->callback( AdminAssets::class, 'enqueue' ) );
		// 'wp_enqueue_scripts' — хук для подключения ресурсов на фронтенде
		add_action( 'wp_enqueue_scripts', $this->deferred->callback( FrontendAssets::class, 'enqueue' ) );
		add_action( 'wp_enqueue_scripts', $this->deferred->callback( FrontendAssets::class, 'optimizePublicContent' ), 1000 );
		add_filter( 'RML/Scripts/Skip', $this->deferred->callback( ProfileAssets::class, 'skipMediaLibrary' ), 10, 2 );
		// Some plugins enqueue footer styles very late. Prune again before WP prints them.
		add_action( 'wp_print_footer_scripts', $this->deferred->callback( ProfileAssets::class, 'prune' ), 0 );
		add_action( 'template_redirect', $this->deferred->callback( MetrikaAssets::class, 'start' ), PHP_INT_MAX - 1 );
	}
}
