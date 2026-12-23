<?php

declare( strict_types=1 );

namespace Inc\Callbacks\System;

use Inc\Core\BaseController;
use Inc\Enums\Access\Capability;
use Inc\Enums\Wp\AjaxHook;
use Inc\Enums\Wp\Nonce;
use Inc\Services\Group\GroupAdminView;
use Inc\Services\Print\PrintCenterView;
use Inc\Shared\Traits\Authorizer;
use Inc\Shared\Traits\Sanitizer;
use Inc\Shared\Traits\TemplateRenderer;

final class ManageOperationalCallbacks extends BaseController {
	use Authorizer;
	use Sanitizer;
	use TemplateRenderer;

	public function __construct( private readonly GroupAdminView $groups, private readonly PrintCenterView $print ) {
		parent::__construct();
	}

	public function ajaxGetManageGroups(): void {
		$this->authorize( Nonce::ManageGroups, Capability::ManageLmsPlatform );
		$can_edit = $this->hasCapability( Capability::Admin );
		$filters = array(
			'period_filter' => $this->sanitizeKey( 'period_filter' ),
			'subject_key' => $this->sanitizeKey( 'subject_key' ),
			'group_type' => $this->sanitizeKey( 'group_type' ),
			'teacher_id' => $this->sanitizeInt( 'teacher_id' ),
			'room_id' => $this->sanitizeInt( 'room_id' ),
		);
		$actions = array( 'exportGroups' );
		if ( $can_edit ) {
			$actions = array_merge( $actions, array( 'saveStudentGroup', 'updateStudentGroup', 'getGroupStudentsDetail', 'getStudentsByGroup', 'checkGroupDeletion', 'deleteGroup', 'assignGroupRoom' ) );
		}
		if ( $can_edit && $this->hasCapability( Capability::EnrollStudent ) ) {
			$actions = array_merge( $actions, array( 'searchStudentsForGroup', 'addStudentsToOpenGroup', 'planSubjectStudentsForGroup' ) );
		}
		$nonces = array( 'manager' => Nonce::Manager->create() );
		if ( $can_edit ) {
			$nonces['room'] = Nonce::Room->create();
			$nonces['deleteGroup'] = Nonce::DeleteGroup->create();
		}
		$this->success( array(
			'html' => $this->fragment( 'admin/groups', $this->groups->data( $filters ) + array( 'manage_panel' => true, 'can_edit_groups' => $can_edit, 'can_enroll_groups' => $can_edit && $this->hasCapability( Capability::EnrollStudent ) ), true ),
			'runtime' => $this->runtime( $actions, $nonces ),
		) );
	}

	public function ajaxGetManagePrint(): void {
		$this->authorize( Nonce::ManagePrint, Capability::ManageLmsPlatform );
		$actions = array( 'searchPrintStudents', 'getPrintStudentRecords', 'savePrintProgram' );
		if ( $this->hasCapability( Capability::ExportPII ) ) {
			$actions[] = 'generatePrintDocument';
		}
		$this->success( array(
			'html' => $this->fragment( 'admin/print-center', $this->print->data() ),
			'runtime' => $this->runtime( $actions, array( 'manager' => Nonce::Manager->create() ) ),
		) );
	}

	private function runtime( array $actions, array $nonces ): array {
		return array( 'global' => array(
			'ajaxurl' => admin_url( 'admin-ajax.php' ),
			'ajax_actions' => array_intersect_key( AjaxHook::toJsArray(), array_flip( $actions ) ),
			'nonces' => $nonces,
		), 'app' => array() );
	}

	private function fragment( string $template, array $data, bool $dialogs = false ): string {
		$level = ob_get_level();
		ob_start();
		try {
			$this->render( $template, $data );
			if ( $dialogs ) {
				$this->render( 'admin/components/modals/confirm-modal' );
				$this->render( 'admin/components/modals/alert-modal' );
			}
			return (string) ob_get_contents();
		} finally {
			while ( ob_get_level() > $level ) { ob_end_clean(); }
		}
	}
}
