<?php

declare( strict_types=1 );

namespace Inc\Controllers\System;

use Inc\Callbacks\System\ManageOperationalCallbacks;
use Inc\Enums\Wp\AjaxHook;

final class ManageOperationalController extends AjaxController {
	public function __construct( private readonly ManageOperationalCallbacks $callbacks ) {
		parent::__construct();
	}

	protected function ajaxActions(): array {
		return array(
			array( AjaxHook::GetManageGroups, $this->callbacks ),
			array( AjaxHook::GetManagePrint, $this->callbacks ),
		);
	}
}
