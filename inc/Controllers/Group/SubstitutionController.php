<?php

declare( strict_types=1 );

namespace Inc\Controllers\Group;

use Inc\Controllers\System\AjaxController;
use Inc\Core\DeferredCallbacks;
use Inc\Callbacks\Course\SubstitutionCallbacks;
use Inc\Enums\Wp\AjaxHook;

/**
 * Регистрирует AJAX-хуки замен преподавателя (офис, Эпик 5).
 *
 * @package Inc\Controllers\Group
 */
class SubstitutionController extends AjaxController {

	public function __construct( private readonly DeferredCallbacks $deferred ) {
		parent::__construct();
	}

	protected function ajaxActions(): array {
		return array(
			$this->deferred->ajax( AjaxHook::AssignSubstitute, SubstitutionCallbacks::class ),
			$this->deferred->ajax( AjaxHook::RevokeSubstitute, SubstitutionCallbacks::class ),
			$this->deferred->ajax( AjaxHook::GetGroupSubstitutions, SubstitutionCallbacks::class ),
			$this->deferred->ajax( AjaxHook::GetSubstitutionsData, SubstitutionCallbacks::class ),
			$this->deferred->ajax( AjaxHook::SetRoomOverride, SubstitutionCallbacks::class ),
		);
	}
}
