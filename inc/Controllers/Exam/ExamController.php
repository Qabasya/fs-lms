<?php
/**
 * AJAX экзаменов. Основные действия — для вошедших пользователей; гостевые выделены отдельно.
 *
 * @package FS_LMS
 */

declare( strict_types=1 );

namespace Inc\Controllers\Exam;

use Inc\Callbacks\Exam\ExamConductCallbacks;
use Inc\Callbacks\Exam\ExamEventCallbacks;
use Inc\Callbacks\Exam\ExamResultCallbacks;
use Inc\Callbacks\Exam\ExamSourceCallbacks;
use Inc\Callbacks\Exam\ExamStatsCallbacks;
use Inc\Callbacks\Exam\ExamUnregisteredCallbacks;
use Inc\Callbacks\Exam\ExamPaymentQueueCallbacks;
use Inc\Callbacks\Exam\ExamReportCallbacks;
use Inc\Callbacks\Exam\GuestApplicationCallbacks;
use Inc\Callbacks\Exam\GuestEntryCallbacks;
use Inc\Callbacks\Exam\LearnerExamCallbacks;
use Inc\Controllers\System\AjaxController;
use Inc\Core\DeferredCallbacks;
use Inc\Enums\Wp\AjaxHook;

/**
 * AJAX экзаменов. Основные действия — для вошедших пользователей; гостевые выделены отдельно.
 * доступ к данным проверяют сами коллбеки (нонс + владелец данных / право + область).
 */
class ExamController extends AjaxController {

	/** Регистрирует ленивые обработчики по ответственностям; доступ проверяют прежние коллбеки. */
	public function __construct( private readonly DeferredCallbacks $deferred ) {
		parent::__construct();
	}

	/**
	 * Связывает экзаменные AJAX-экшены с обработчиками соответствующей ответственности.
	 */
	protected function ajaxActions(): array {
		return array(
			$this->deferred->ajax( AjaxHook::GetLearnerExams, LearnerExamCallbacks::class ),
			$this->deferred->ajax( AjaxHook::RegisterForExam, LearnerExamCallbacks::class ),
			$this->deferred->ajax( AjaxHook::ChangeExamRegistration, LearnerExamCallbacks::class ),
			$this->deferred->ajax( AjaxHook::CancelExamRegistration, LearnerExamCallbacks::class ),
			$this->deferred->ajax( AjaxHook::GetExamReview, LearnerExamCallbacks::class ),
			$this->deferred->ajax( AjaxHook::DownloadLearnerExamScan, LearnerExamCallbacks::class ),

			$this->deferred->ajax( AjaxHook::GetExamPlan, ExamEventCallbacks::class ),
			$this->deferred->ajax( AjaxHook::SaveExamSession, ExamEventCallbacks::class ),
			$this->deferred->ajax( AjaxHook::DeleteExamSession, ExamEventCallbacks::class ),
			$this->deferred->ajax( AjaxHook::SaveExamEvent, ExamEventCallbacks::class ),
			$this->deferred->ajax( AjaxHook::PublishExamEvent, ExamEventCallbacks::class ),
			$this->deferred->ajax( AjaxHook::MoveExamSession, ExamEventCallbacks::class ),
			$this->deferred->ajax( AjaxHook::CancelExamSession, ExamEventCallbacks::class ),
			$this->deferred->ajax( AjaxHook::CancelExamEvent, ExamEventCallbacks::class ),
			$this->deferred->ajax( AjaxHook::DeleteExamEvent, ExamEventCallbacks::class ),

			$this->deferred->ajax( AjaxHook::GetExamConduct, ExamConductCallbacks::class ),
			$this->deferred->ajax( AjaxHook::CancelExamRegistrationByStaff, ExamConductCallbacks::class ),
			$this->deferred->ajax( AjaxHook::TransferExamRegistration, ExamConductCallbacks::class ),
			$this->deferred->ajax( AjaxHook::ExtendExamAttempt, ExamConductCallbacks::class ),
			$this->deferred->ajax( AjaxHook::MarkExamArrival, ExamConductCallbacks::class ),
			$this->deferred->ajax( AjaxHook::SetExamSeat, ExamConductCallbacks::class ),
			$this->deferred->ajax( AjaxHook::AssignExamPaperVariant, ExamConductCallbacks::class ),
			$this->deferred->ajax( AjaxHook::AddExamGuestOnSite, ExamConductCallbacks::class ),
			$this->deferred->ajax( AjaxHook::AddExamStudent, ExamConductCallbacks::class ),
			$this->deferred->ajax( AjaxHook::IssueExamGuestPayLink, ExamConductCallbacks::class ),
			$this->deferred->ajax( AjaxHook::AcceptExamHoldWithoutPayment, ExamConductCallbacks::class ),
			$this->deferred->ajax( AjaxHook::AdmitExamGuest, ExamConductCallbacks::class ),
			$this->deferred->ajax( AjaxHook::ConfirmExamGuest, ExamConductCallbacks::class ),
			$this->deferred->ajax( AjaxHook::NotifyExamGuest, ExamConductCallbacks::class ),
			$this->deferred->ajax( AjaxHook::DeleteExamRegistration, ExamConductCallbacks::class ),
			$this->deferred->ajax( AjaxHook::IssueExamEntryLink, ExamConductCallbacks::class ),
			$this->deferred->ajax( AjaxHook::GetExamPaymentQueue, ExamPaymentQueueCallbacks::class ),
			$this->deferred->ajax( AjaxHook::ResolveExamPayment, ExamPaymentQueueCallbacks::class ),
			$this->deferred->ajax( AjaxHook::MarkExamLinkPassed, ExamConductCallbacks::class ),
			$this->deferred->ajax( AjaxHook::GetExamReports, ExamReportCallbacks::class ),
			$this->deferred->ajax( AjaxHook::SaveExamReport, ExamReportCallbacks::class ),
			$this->deferred->ajax( AjaxHook::AddExamReportMember, ExamReportCallbacks::class ),
			$this->deferred->ajax( AjaxHook::RemoveExamReportMember, ExamReportCallbacks::class ),
			$this->deferred->ajax( AjaxHook::IssueExamReportLink, ExamReportCallbacks::class ),
			$this->deferred->ajax( AjaxHook::RevokeExamReportLink, ExamReportCallbacks::class ),
			$this->deferred->ajax( AjaxHook::AnonymizeExamGuest, ExamConductCallbacks::class ),
			$this->deferred->ajax( AjaxHook::DeleteExamGuest, ExamConductCallbacks::class ),
			$this->deferred->ajax( AjaxHook::IssueExamResultLink, ExamConductCallbacks::class ),
			$this->deferred->ajax( AjaxHook::RevokeExamResultLink, ExamConductCallbacks::class ),
			$this->deferred->ajax( AjaxHook::ApproveExamAttempts, ExamConductCallbacks::class ),
			$this->deferred->ajax( AjaxHook::CorrectExamResult, ExamConductCallbacks::class ),
			$this->deferred->ajax( AjaxHook::ExportExamParticipants, ExamConductCallbacks::class ),
			$this->deferred->ajax( AjaxHook::GetExamPrintList, ExamConductCallbacks::class ),
			$this->deferred->ajax( AjaxHook::GetExamUnregistered, ExamUnregisteredCallbacks::class ),
			$this->deferred->ajax( AjaxHook::ExportExamUnregistered, ExamUnregisteredCallbacks::class ),
			$this->deferred->ajax( AjaxHook::GetExamUnregisteredPrintList, ExamUnregisteredCallbacks::class ),

			$this->deferred->ajax( AjaxHook::GetExamResults, ExamResultCallbacks::class ),
			$this->deferred->ajax( AjaxHook::GetExamStats, ExamStatsCallbacks::class ),

			$this->deferred->ajax( AjaxHook::GetExamSources, ExamSourceCallbacks::class ),
			$this->deferred->ajax( AjaxHook::SaveExamSource, ExamSourceCallbacks::class ),
			$this->deferred->ajax( AjaxHook::IssueExamSourceLink, ExamSourceCallbacks::class ),
			$this->deferred->ajax( AjaxHook::ReissueExamSourceLink, ExamSourceCallbacks::class ),
			$this->deferred->ajax( AjaxHook::RevokeExamSourceLink, ExamSourceCallbacks::class ),
			$this->deferred->ajax( AjaxHook::ToggleExamSource, ExamSourceCallbacks::class ),
			$this->deferred->ajax( AjaxHook::DeleteExamSource, ExamSourceCallbacks::class ),
			$this->deferred->ajax( AjaxHook::SetExamPublicRegistration, ExamSourceCallbacks::class ),
		);
	}

	/** Гость (и вошедший ученик на публичной форме): запись по ссылке школы и проверка статуса заказа. Защита — nonce `ExamGuest` и ключ заказа. */
	protected function publicAjaxActions(): array {
		return array(
			$this->deferred->ajax( AjaxHook::SubmitExamGuestApplication, GuestApplicationCallbacks::class ),
			$this->deferred->ajax( AjaxHook::TrackExamSignupForm, GuestApplicationCallbacks::class ),
			$this->deferred->ajax( AjaxHook::CheckExamApplicationStatus, GuestApplicationCallbacks::class ),
			$this->deferred->ajax( AjaxHook::EndExamGuestSession, GuestEntryCallbacks::class ),
		);
	}
}
