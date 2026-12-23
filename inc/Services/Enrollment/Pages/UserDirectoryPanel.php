<?php

declare( strict_types=1 );

namespace Inc\Services\Enrollment\Pages;

use Inc\Enums\Enrollment\UserDirectoryTab;
use Inc\Enums\Wp\AjaxHook;
use Inc\Enums\Wp\Menu;
use Inc\Enums\Wp\Nonce;
use Inc\Services\Exam\ExamGuestDirectoryService;

/** Transitional server-rendered panels: share the existing table and dialog templates with wp-admin. */
class UserDirectoryPanel {
	public function __construct( private readonly ExamGuestDirectoryService $guests ) {}

	public function render( UserDirectoryTab $tab, array $filters ): array {
		$file = match ( $tab ) {
			UserDirectoryTab::Applications => 'userlist-1-applications.php',
			UserDirectoryTab::Students => 'userlist-2-students.php',
			UserDirectoryTab::Parents => 'userlist-3-parents.php',
			UserDirectoryTab::Archive => 'userlist-5-archive.php',
			UserDirectoryTab::ExamGuests => 'userlist-7-exam-guests.php',
			default => throw new \InvalidArgumentException( 'Unsupported directory panel' ),
		};
		$previous = $_GET;
		$exam_guests = $this->guests;
		$manage_panel = true;
		$base = FS_LMS_PATH . 'templates/admin/components/';
		// These templates read GET on wp-admin. Scope the compatibility query to this render only.
		$_GET = wp_slash( array_intersect_key( $filters, array_flip( $tab->filterKeys() ) ) + array( 'page' => Menu::UserList->value, 'tab' => $tab->value ) );
		$level = ob_get_level();
		ob_start();
		try {
			include $base . 'tabs/userlist-tabs/' . $file;
			include $base . 'modals/confirm-modal.php';
			include $base . 'modals/alert-modal.php';
			if ( UserDirectoryTab::Students === $tab ) {
				include $base . 'modals/enrollment/expel-modal.php';
			}
			$html = (string) ob_get_contents();
		} finally {
			while ( ob_get_level() > $level ) { ob_end_clean(); }
			$_GET = $previous;
		}
		return array( 'html' => $html, 'runtime' => $this->runtime( $tab ) );
	}

	private function runtime( UserDirectoryTab $tab ): array {
		$nonces = match ( $tab ) {
			UserDirectoryTab::Applications => array( 'trash' => Nonce::TrashApplication, 'edit' => Nonce::EditApplication, 'review' => Nonce::ReviewApplication, 'enroll' => Nonce::Enroll, 'manager' => Nonce::Manager, 'selectExistingParent' => Nonce::SelectExistingParent, 'removeParentAssignment' => Nonce::RemoveParentAssignment ),
			UserDirectoryTab::Students, UserDirectoryTab::Parents => array( 'revealPii' => Nonce::RevealPii, 'updatePerson' => Nonce::UpdatePerson, 'deletePii' => Nonce::RequestPiiDeletion, 'manager' => Nonce::Manager ),
			UserDirectoryTab::Archive => array( 'restoreFromArchive' => Nonce::RestoreFromArchive, 'manager' => Nonce::Manager ),
			UserDirectoryTab::ExamGuests => array( 'enroll' => Nonce::Enroll, 'manager' => Nonce::Manager ),
			default => array(),
		};
		$actions = match ( $tab ) {
			UserDirectoryTab::Applications => array( 'touchJoinLink', 'moveApplicationToTrash', 'restoreApplicationFromTrash', 'deleteApplication', 'updateApplicationData', 'updateReviewData', 'startEnrollment', 'getApplicationData', 'getStudentGroups', 'enrollStudent', 'cancelEnrollment', 'grantTrialAccess', 'extendTrialAccess', 'revokeTrialAccess', 'searchParents', 'selectExistingParent', 'removeParentAssignment' ),
			UserDirectoryTab::Students, UserDirectoryTab::Parents => array( 'getPersonData', 'revealAllPersonPii', 'revealUserCredentials', 'regenerateUserPassword', 'updatePerson', 'unlockUserLogin', 'exportStudents', 'exportParents', 'expelStudent', 'transferStudent', 'hardDeleteStudent' ),
			UserDirectoryTab::Archive => array( 'restoreFromArchive', 'bulkRestoreFromArchive', 'exportArchive', 'hardDeleteStudent' ),
			UserDirectoryTab::ExamGuests => array( 'getStudentGroups', 'grantExamGuestTrial', 'extendTrialAccess', 'revokeTrialAccess' ),
			default => array(),
		};
		$global_nonces = array( 'manager' => Nonce::Manager->create() );
		if ( UserDirectoryTab::Students === $tab ) {
			$global_nonces['expulsion'] = Nonce::Expulsion->create();
		}
		if ( in_array( $tab, array( UserDirectoryTab::Students, UserDirectoryTab::Archive ), true ) ) {
			$global_nonces['hardDeleteStudent'] = Nonce::HardDeleteStudent->create();
		}
		return array(
			'app' => array( 'nonces' => array_map( static fn( Nonce $nonce ): string => $nonce->create(), $nonces ) ),
			'global' => array( 'ajaxurl' => admin_url( 'admin-ajax.php' ), 'ajax_actions' => array_intersect_key( AjaxHook::toJsArray(), array_flip( $actions ) ), 'nonces' => $global_nonces ),
		);
	}
}
