<?php

declare( strict_types=1 );

namespace Inc\Controllers\Group;

use Inc\Controllers\System\AjaxController;
use Inc\Core\DeferredCallbacks;
use Inc\Callbacks\Course\JournalCallbacks;
use Inc\Enums\Wp\AjaxHook;

/**
 * Class JournalController
 *
 * Регистрирует AJAX журнала/посещаемости (ЛК, Эпик 2).
 *
 * @package Inc\Controllers\Group
 */
class JournalController extends AjaxController {

	public function __construct( private readonly DeferredCallbacks $deferred ) {
		parent::__construct();
	}

	protected function ajaxActions(): array {
		return array(
			$this->deferred->ajax( AjaxHook::GetGroupJournal, JournalCallbacks::class ),
			$this->deferred->ajax( AjaxHook::SaveAttendance, JournalCallbacks::class ),
			$this->deferred->ajax( AjaxHook::BulkAttendance, JournalCallbacks::class ),
			$this->deferred->ajax( AjaxHook::ClearAttendance, JournalCallbacks::class ),
		);
	}
}
