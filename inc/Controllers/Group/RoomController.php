<?php

declare( strict_types=1 );

namespace Inc\Controllers\Group;

use Inc\Controllers\System\AjaxController;
use Inc\Core\DeferredCallbacks;
use Inc\Callbacks\Course\RoomCallbacks;
use Inc\Enums\Wp\AjaxHook;

/**
 * Регистрирует AJAX справочника кабинетов (офис, Эпик 9).
 *
 * @package Inc\Controllers\Group
 */
class RoomController extends AjaxController {

	public function __construct( private readonly DeferredCallbacks $deferred ) {
		parent::__construct();
	}

	protected function ajaxActions(): array {
		return array(
			$this->deferred->ajax( AjaxHook::GetRooms, RoomCallbacks::class ),
			$this->deferred->ajax( AjaxHook::SaveRoom, RoomCallbacks::class ),
			$this->deferred->ajax( AjaxHook::DeleteRoom, RoomCallbacks::class ),
			$this->deferred->ajax( AjaxHook::AssignGroupRoom, RoomCallbacks::class ),
		);
	}
}
