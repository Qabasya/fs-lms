<?php

declare( strict_types=1 );

namespace Inc\Controllers\Profile;

use Inc\Controllers\System\AjaxController;
use Inc\Core\DeferredCallbacks;
use Inc\Callbacks\Profile\DashboardCallbacks;
use Inc\Callbacks\Profile\RankingCallbacks;
use Inc\Callbacks\Profile\TeacherCoursesCallbacks;
use Inc\Enums\Wp\AjaxHook;

/**
 * Регистрирует AJAX «Главной» кабинета (Эпик 6) и страницы курса преподавателя (Tasks.md З4).
 *
 * @package Inc\Controllers\Profile
 */
class ProfileDashboardController extends AjaxController {

	public function __construct( private readonly DeferredCallbacks $deferred ) {
		parent::__construct();
	}

	protected function ajaxActions(): array {
		return array(
			$this->deferred->ajax( AjaxHook::GetProfileDashboard, DashboardCallbacks::class ),
			$this->deferred->ajax( AjaxHook::GetSubjectRanking, RankingCallbacks::class ),
			$this->deferred->ajax( AjaxHook::GetTaughtCourseProgram, TeacherCoursesCallbacks::class ),
		);
	}
}
