<?php

declare( strict_types=1 );

namespace Unit\Controllers\Exam;

use Inc\Controllers\Exam\ExamController;
use Inc\Core\Container;
use Inc\Core\DeferredCallbacks;
use Inc\Enums\Wp\AjaxHook;
use PHPUnit\Framework\TestCase;

/**
 * Гостевая сессия — не вход в WordPress: запись, перенос и отмена записи ученика, а также действия сотрудника публичными не бывают.
 */
class ExamControllerPublicActionsTest extends TestCase {

	public function test_guest_session_cannot_register_change_or_cancel(): void {
		$controller = new ExamController( new DeferredCallbacks( new Container() ) );
		$method = new \ReflectionMethod( $controller, 'publicAjaxActions' );
		$method->setAccessible( true );
		$public = array_map( static fn ( array $pair ): AjaxHook => $pair[0], $method->invoke( $controller ) );

		self::assertSame( array( AjaxHook::SubmitExamGuestApplication, AjaxHook::TrackExamSignupForm, AjaxHook::CheckExamApplicationStatus, AjaxHook::EndExamGuestSession ), $public );
		foreach ( array( AjaxHook::RegisterForExam, AjaxHook::ChangeExamRegistration, AjaxHook::CancelExamRegistration, AjaxHook::IssueExamEntryLink, AjaxHook::AdmitExamGuest ) as $hook ) {
			self::assertNotContains( $hook, $public );
		}
	}
}
