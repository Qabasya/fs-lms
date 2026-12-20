<?php

declare( strict_types=1 );

namespace Inc\Services\Settings;

use Inc\Enums\Access\UserRole;
use Inc\Enums\Wp\AjaxHook;
use Inc\Enums\Wp\Nonce;
use Inc\Repositories\OptionsRepositories\UserRepository;

final class StaffRolesView {
	public function __construct( private readonly UserRepository $users ) {}

	public function build(): array {
		$assignable = array();
		foreach ( UserRole::assignableStaff() as $role ) {
			$assignable[ $role->value ] = $role->label();
		}
		$rows = array();
		foreach ( $this->users->staffWithAssignableRoles() as $user ) {
			$admin = in_array( 'administrator', (array) $user->roles, true );
			$rows[] = array(
				'id' => (int) $user->ID, 'name' => (string) $user->display_name, 'email' => (string) $user->user_email,
				'roles' => array_values( $admin ? array_keys( $assignable ) : array_intersect( (array) $user->roles, array_keys( $assignable ) ) ),
				'locked' => $admin || (int) $user->ID === get_current_user_id(),
			);
		}
		return array(
			'assignable' => $assignable, 'rows' => $rows,
			'edit' => array( 'nonce' => Nonce::SaveRoles->create(), 'actions' => array( 'save' => AjaxHook::SaveManageRoles->jsAction() ) ),
		);
	}
}
