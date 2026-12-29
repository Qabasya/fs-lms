<?php

declare( strict_types=1 );

namespace Inc\Callbacks\Profile;

use Inc\Core\BaseController;
use Inc\Enums\Access\Capability;
use Inc\Enums\Access\UserRole;
use Inc\Enums\Profile\NotificationType;
use Inc\Enums\Wp\Nonce;
use Inc\Services\Profile\DashboardService;
use Inc\Services\Profile\HomeLayoutService;
use Inc\Shared\Traits\AjaxResponse;
use Inc\Shared\Traits\Authorizer;
use Inc\Shared\Traits\Sanitizer;

/**
 * AJAX «Главной» кабинета (Эпик 6): кросс-групповой агрегат текущего пользователя.
 *
 * @package Inc\Callbacks\Profile
 */
class DashboardCallbacks extends BaseController {

	use AjaxResponse;
	use Authorizer;
	use Sanitizer;

	public function __construct(
		private readonly DashboardService $service,
		private readonly HomeLayoutService $layouts,
	) {
		parent::__construct();
	}

	public function ajaxGetProfileDashboard(): void {
		$this->authorize( Nonce::SaveSchedule, Capability::ManageLmsTeaching );

		$userId   = get_current_user_id();
		$isOffice = ! $this->sanitizeBool( 'teacher_view' ) && user_can( $userId, Capability::ManageLmsPlatform->value );

		$data = $this->service->build( $userId, $isOffice );

		$roles = get_userdata( $userId )->roles ?? array();
		if ( $isOffice && ! in_array( UserRole::FSOffice->value, $roles, true ) ) {
			$alerts = array_filter(
				$data['worklist']['alerts'],
				static fn( array $alert ): bool => NotificationType::MissingTopic->value !== $alert['kind']
			);
			$data['worklist']['alerts'] = array_values( $alerts );
		}
		$this->success( $data + array( 'home_layout' => $this->layouts->get( $userId, $isOffice ? UserRole::FSOffice : UserRole::FSTeacher ) ) );
	}
}
