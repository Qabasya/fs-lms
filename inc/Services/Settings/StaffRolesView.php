<?php

declare( strict_types=1 );

namespace Inc\Services\Settings;

use Inc\Enums\Access\UserRole;
use Inc\Enums\Wp\AjaxHook;
use Inc\Enums\Wp\Nonce;
use Inc\Repositories\OptionsRepositories\UserRepository;
use Inc\Services\Course\TeacherSubjectsService;

final class StaffRolesView {
	public function __construct( private readonly UserRepository $users, private readonly TeacherSubjectsService $subjects ) {}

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
				'subject_access' => TeacherSubjectsService::assignmentMode( (array) $user->roles ),
				'subjects' => $this->subjects->assignedSubjectKeys( (int) $user->ID ),
			);
		}
		return array(
			'assignable' => $assignable, 'rows' => $rows,
			'subjects' => $this->subjects->activeSubjectOptions(),
			'subject_access_enabled' => TeacherSubjectsService::enforcementEnabled(),
			'edit' => array( 'nonce' => Nonce::SaveRoles->create(), 'actions' => array( 'save' => AjaxHook::SaveManageRoles->jsAction(), 'saveSubjects' => AjaxHook::SaveStaffSubjects->jsAction() ) ),
		);
	}
}
