<?php

declare( strict_types=1 );

namespace Inc\Controllers\Enrollment;

use Inc\Controllers\System\AjaxController;

use Inc\Callbacks\Enrollment\ApplicationCallbacks;
use Inc\Enums\Wp\AjaxHook;

/**
 * Class ApplicationController
 *
 * Контроллер публичной формы зачисления (/lms/apply, /lms/join/{code}).
 *
 * @package Inc\Controllers
 *
 * ### Основные обязанности:
 *
 * 1. **Маршрутизация** — добавление кастомных rewrite правил для ЧПУ-ссылок.
 * 2. **Регистрация query-переменных** — добавление кастомных параметров в WordPress.
 * 3. **Подмена шаблонов** — перехват запросов и подключение кастомных шаблонов.
 * 4. **AJAX-обработчики** — регистрация публичных AJAX-действий (без авторизации).
 *
 * ### Архитектурная роль:
 *
 * Наследует AjaxController для регистрации публичных AJAX-хуков.
 * Делегирует бизнес-логику ApplicationCallbacks.
 *
 * ### Маршруты:
 *
 * - `/lms/apply` — форма создания заявки (ученик)
 * - `/lms/join/{code}` — форма присоединения родителя (по JOIN-коду)
 */
class ApplicationController extends AjaxController {

	/**
	 * Конструктор контроллера.
	 *
	 * @param ApplicationCallbacks $callbacks Коллбеки для обработки заявок
	 */
	public function __construct(
		private readonly ApplicationCallbacks $callbacks,
	) {
		parent::__construct();
	}

	/**
	 * Регистрирует все компоненты контроллера.
	 *
	 * @return void
	 */
	public function register(): void {
		// 'init' — хук, срабатывающий после загрузки WordPress
		add_action( 'init', array( $this, 'addRewriteRules' ) );
		// 'query_vars' — фильтр для добавления кастомных query-переменных
		add_filter( 'query_vars', array( $this, 'addQueryVars' ) );
		// 'template_include' — фильтр для подмены шаблона темы
		add_filter( 'template_include', array( $this, 'loadTemplate' ) );
		add_filter( 'pre_get_document_title', array( $this, 'filterJoinTitle' ), 20 );
		add_filter( 'rank_math/frontend/title', array( $this, 'filterJoinTitle' ), 20 );

		// Регистрация AJAX-обработчиков (унаследовано из AjaxController)
		parent::register();
	}

	/**
	 * Возвращает список публичных AJAX-действий (доступных без авторизации).
	 *
	 * @return array
	 */
	protected function publicAjaxActions(): array {
		return array(
			// Отправка OTP-кода на email (шаг A)
			array( AjaxHook::SendOtpCode, $this->callbacks ),
			// Метка и nonce из некешируемого AJAX для страницы заявки.
			array( AjaxHook::GetApplySession, $this->callbacks ),
			// Создание заявки после верификации OTP (шаг B)
			array( AjaxHook::CreateApplication, $this->callbacks ),
			// Отправка данных родителя по JOIN-ссылке
			array( AjaxHook::SubmitParentData, $this->callbacks ),
			// Проверка доступности логина (apply-форма)
			array( AjaxHook::CheckUsernameAvailable, $this->callbacks ),
			// Проверка доступности email (join-форма)
			array( AjaxHook::CheckEmailAvailable, $this->callbacks ),
			// События формы родителя — в журнал заявки
			array( AjaxHook::TrackJoinForm, $this->callbacks ),
			// События формы заявки — в журнал «Аутентификация»
			array( AjaxHook::TrackApplyForm, $this->callbacks ),
		);
	}

	/**
	 * Добавляет кастомные rewrite правила для ЧПУ-ссылок.
	 * Вызывается на хуке 'init'.
	 *
	 * @return void
	 */
	public function addRewriteRules(): void {
		// add_rewrite_rule() — добавляет правило перезаписи URL
		// Параметры: regex, соответствие, позиция ('top' — в начало списка)

		// Маршрут: /lms/join/{code} → index.php?fs_lms_page=join&fs_lms_join_code={code}
		add_rewrite_rule(
			'^lms/join/([A-Z0-9\-]+)/?$',
			'index.php?fs_lms_page=join&fs_lms_join_code=$matches[1]',
			'top'
		);
	}

	/**
	 * Добавляет кастомные query-переменные в WordPress.
	 *
	 * @param array $vars Существующие query-переменные
	 *
	 * @return array
	 */
	public function addQueryVars( array $vars ): array {
		// Добавление переменных для идентификации страницы и JOIN-кода
		$vars[] = 'fs_lms_page';
		$vars[] = 'fs_lms_join_code';

		return $vars;
	}

	public function filterJoinTitle( string $title ): string {
		return 'join' === get_query_var( 'fs_lms_page' ) ? __( 'Зачисление: данные родителя', 'fs-lms' ) : $title;
	}

	/**
	 * Подменяет шаблон темы на кастомный для страниц /lms/apply и /lms/join/{code}.
	 *
	 * @param string $template Путь к текущему шаблону темы
	 *
	 * @return string
	 */
	public function loadTemplate( string $template ): string {
		// get_query_var() — получает значение кастомной query-переменной
		$page = get_query_var( 'fs_lms_page' );

		// Страница присоединения родителя (/lms/join/{code})
		if ( 'join' === $page ) {
			if ( ! $this->callbacks->prepareJoinPage() ) {
				status_header( 410 );
				nocache_headers();
				header( 'X-Robots-Tag: noindex, nofollow' );
				header( 'Referrer-Policy: no-referrer' );
				return $this->path( 'templates/frontend/link-unavailable.php' );
			}

			$path = $this->path( 'templates/frontend/join.php' );

			return file_exists( $path ) ? $path : $template;
		}

		return $template;
	}
}
