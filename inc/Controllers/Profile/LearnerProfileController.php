<?php

declare( strict_types=1 );

namespace Inc\Controllers\Profile;

use Inc\Controllers\System\AjaxController;
use Inc\Core\DeferredCallbacks;
use Inc\Callbacks\Profile\LearnerActivityCallbacks;
use Inc\Callbacks\Profile\LearnerCallbacks;
use Inc\Callbacks\Profile\SelfPacedEnrollmentCallbacks;
use Inc\Enums\Wp\AjaxHook;

/**
 * Регистрирует AJAX профиля учащегося/родителя (Эпик 7).
 *
 * @package Inc\Controllers\Profile
 */
class LearnerProfileController extends AjaxController {

	public function __construct( private readonly DeferredCallbacks $deferred ) {
		parent::__construct();
	}

	protected function ajaxActions(): array {
		return array(
			$this->deferred->ajax( AjaxHook::GetLearnerProfile, LearnerCallbacks::class ),
			$this->deferred->ajax( AjaxHook::VisitLearnerProfile, LearnerCallbacks::class ),
			$this->deferred->ajax( AjaxHook::StartSelfPacedCourse, SelfPacedEnrollmentCallbacks::class ),
			$this->deferred->ajax( AjaxHook::SaveHomeLayout, LearnerCallbacks::class ),
			$this->deferred->ajax( AjaxHook::LogLearnerActivity, LearnerActivityCallbacks::class ),
		);
	}
}
