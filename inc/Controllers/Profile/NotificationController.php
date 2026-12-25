<?php

declare( strict_types=1 );

namespace Inc\Controllers\Profile;

use Inc\Callbacks\Profile\NotificationCallbacks;
use Inc\Controllers\System\AjaxController;
use Inc\Core\DeferredCallbacks;
use Inc\Enums\Wp\AjaxHook;

/**
 * Class NotificationController
 *
 * Регистрирует AJAX-хуки уведомлений кабинета.
 *
 * @package Inc\Controllers\Profile
 *
 * Следует паттерну Template Method базового {@see AjaxController}: только
 * `ajaxActions()` (кабинет всегда залогинен — nopriv не нужен), регистрация — в родителе.
 */
class NotificationController extends AjaxController {

	public function __construct( private readonly DeferredCallbacks $deferred ) {
		parent::__construct();
	}

	/**
	 * @return list<array{AjaxHook, object}>
	 */
	protected function ajaxActions(): array {
		return array(
			$this->deferred->ajax( AjaxHook::GetNotifications, NotificationCallbacks::class ),
			$this->deferred->ajax( AjaxHook::GetNotificationsCount, NotificationCallbacks::class ),
			$this->deferred->ajax( AjaxHook::MarkNotificationRead, NotificationCallbacks::class ),
			$this->deferred->ajax( AjaxHook::MarkAllNotificationsRead, NotificationCallbacks::class ),
		);
	}
}
