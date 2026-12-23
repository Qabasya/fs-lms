<?php

declare( strict_types=1 );

namespace Inc\Callbacks\Enrollment;

use Inc\Core\BaseController;
use Inc\Enums\Access\Capability;
use Inc\Enums\Enrollment\UserDirectoryTab;
use Inc\Enums\Wp\Nonce;
use Inc\Services\Enrollment\Pages\ManageUsersView;
use Inc\Services\Enrollment\Pages\UserDirectoryPanel;
use Inc\Shared\Traits\Authorizer;
use Inc\Shared\Traits\Sanitizer;

final class ManageUsersCallbacks extends BaseController {
	use Authorizer;
	use Sanitizer;

	public function __construct( private readonly ManageUsersView $view, private readonly UserDirectoryPanel $panels ) {
		parent::__construct();
	}

	public function ajaxGetManageUsers(): void {
		$this->authorize( Nonce::ManageUsers, Capability::ManageLmsPlatform );
		$tab = UserDirectoryTab::tryFrom( $this->sanitizeKey( 'tab' ) );
		if ( null === $tab || ! $tab->native() || ! current_user_can( $tab->capability()->value ) ) {
			$this->error( 'Вкладка недоступна.' );
			return;
		}
		$page = max( 1, $this->sanitizeInt( 'paged' ) );
		$filters = array();
		foreach ( $tab->filterKeys() as $key ) {
			$filters[ $key ] = $this->sanitizeText( $key );
		}
		if ( isset( $filters['paged'] ) ) { $filters['paged'] = (string) $page; }
		$data = match ( $tab ) {
			UserDirectoryTab::Teachers => $this->view->teachers( $page ),
			UserDirectoryTab::Leads => $this->view->leads( $page, array( 'lead_verdict' => $this->sanitizeKey( 'lead_verdict' ), 'lead_reason' => $this->sanitizeKey( 'lead_reason' ), 'subnet' => $this->sanitizeText( 'subnet' ) ) ),
			default => $this->panels->render( $tab, $filters ),
		};
		$this->success( $data );
	}
}
