<?php

declare( strict_types=1 );

namespace Inc\Controllers\Enrollment;

use Inc\Callbacks\Enrollment\ManageUsersCallbacks;
use Inc\Controllers\System\AjaxController;
use Inc\Enums\Wp\AjaxHook;

final class ManageUsersController extends AjaxController {
	public function __construct( private readonly ManageUsersCallbacks $callbacks ) {
		parent::__construct();
	}

	protected function ajaxActions(): array {
		return array( array( AjaxHook::GetManageUsers, $this->callbacks ) );
	}
}
