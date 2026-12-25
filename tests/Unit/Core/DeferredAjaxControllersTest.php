<?php

declare(strict_types=1);

use Inc\Core\Container;
use Inc\Core\DeferredCallbacks;
use Inc\Enums\Wp\AjaxHook;
use PHPUnit\Framework\TestCase;

final class DeferredAjaxControllersTest extends TestCase {
	/** The pre-refactor action/target manifest, in registration order. */
	public function testAllOriginalHooksKeepTheirTargetAndVisibility(): void {
		$manifest = [
			\Inc\Controllers\Course\CourseController::class => [
				[AjaxHook::GetCourseLessonCandidates, \Inc\Callbacks\Course\CourseCallbacks::class, false],
				[AjaxHook::CreateCourseDraft, \Inc\Callbacks\Course\CourseBuilderCallbacks::class, false],
				[AjaxHook::GetCourseBuilder, \Inc\Callbacks\Course\CourseBuilderCallbacks::class, false],
				[AjaxHook::SaveCourseStructure, \Inc\Callbacks\Course\CourseBuilderCallbacks::class, false],
				[AjaxHook::CreateLessonInModule, \Inc\Callbacks\Course\CourseBuilderCallbacks::class, false],
				[AjaxHook::ImportLessonsFromSubject, \Inc\Callbacks\Course\CourseBuilderCallbacks::class, false],
				[AjaxHook::UpdateLessonMeta, \Inc\Callbacks\Course\CourseBuilderCallbacks::class, false],
				[AjaxHook::SaveCourseMeta, \Inc\Callbacks\Course\CourseBuilderCallbacks::class, false],
				[AjaxHook::CloneLesson, \Inc\Callbacks\Course\CloneCallbacks::class, false],
				[AjaxHook::CloneWork, \Inc\Callbacks\Course\CloneCallbacks::class, false],
				[AjaxHook::CloneAssessment, \Inc\Callbacks\Course\CloneCallbacks::class, false],
				[AjaxHook::CloneCourse, \Inc\Callbacks\Course\CloneCallbacks::class, false],
				[AjaxHook::CloneTask, \Inc\Callbacks\Course\CloneCallbacks::class, false],
				[AjaxHook::ForkLessonForGroup, \Inc\Callbacks\Course\CloneCallbacks::class, false],
			],
			\Inc\Controllers\Log\LogsController::class => [
				[AjaxHook::ExportGroups, \Inc\Callbacks\Log\LogsCallbacks::class, false],
				[AjaxHook::ExportStudents, \Inc\Callbacks\Log\LogsCallbacks::class, false],
				[AjaxHook::ExportParents, \Inc\Callbacks\Log\LogsCallbacks::class, false],
				[AjaxHook::ExportArchive, \Inc\Callbacks\Log\LogsCallbacks::class, false],
				[AjaxHook::ExportEntityAuditLog, \Inc\Callbacks\Log\LogsCallbacks::class, false],
				[AjaxHook::ExportEnrollmentLog, \Inc\Callbacks\Log\LogsCallbacks::class, false],
				[AjaxHook::ExportPiiLog, \Inc\Callbacks\Log\LogsCallbacks::class, false],
				[AjaxHook::ExportExportLog, \Inc\Callbacks\Log\LogsCallbacks::class, false],
				[AjaxHook::ExportDataChangeLog, \Inc\Callbacks\Log\LogsCallbacks::class, false],
				[AjaxHook::ExportConsentChangeLog, \Inc\Callbacks\Log\LogsCallbacks::class, false],
				[AjaxHook::ExportEmailLog, \Inc\Callbacks\Log\LogsCallbacks::class, false],
				[AjaxHook::ExportAuthLog, \Inc\Callbacks\Log\LogsCallbacks::class, false],
				[AjaxHook::UnlockLoginIp, \Inc\Callbacks\Log\LoginSecurityCallbacks::class, false],
				[AjaxHook::GetManageLog, \Inc\Callbacks\Log\ManageLogsCallbacks::class, false],
				[AjaxHook::GetManageErrorLog, \Inc\Callbacks\Log\ManageLogsCallbacks::class, false],
				[AjaxHook::ExportErrorLog, \Inc\Callbacks\Log\LogsCallbacks::class, false],
				[AjaxHook::GetLogArchiveStatus, \Inc\Callbacks\Log\LogArchiveCallbacks::class, false],
				[AjaxHook::ExportLogArchive, \Inc\Callbacks\Log\LogArchiveCallbacks::class, false],
				[AjaxHook::PurgeLogArchive, \Inc\Callbacks\Log\LogArchiveCallbacks::class, false],
			],
			\Inc\Controllers\Exam\ExamController::class => [
				[AjaxHook::GetLearnerExams, \Inc\Callbacks\Exam\LearnerExamCallbacks::class, false],
				[AjaxHook::RegisterForExam, \Inc\Callbacks\Exam\LearnerExamCallbacks::class, false],
				[AjaxHook::ChangeExamRegistration, \Inc\Callbacks\Exam\LearnerExamCallbacks::class, false],
				[AjaxHook::CancelExamRegistration, \Inc\Callbacks\Exam\LearnerExamCallbacks::class, false],
				[AjaxHook::GetExamReview, \Inc\Callbacks\Exam\LearnerExamCallbacks::class, false],
				[AjaxHook::DownloadLearnerExamScan, \Inc\Callbacks\Exam\LearnerExamCallbacks::class, false],
				[AjaxHook::GetExamPlan, \Inc\Callbacks\Exam\ExamEventCallbacks::class, false],
				[AjaxHook::SaveExamSession, \Inc\Callbacks\Exam\ExamEventCallbacks::class, false],
				[AjaxHook::DeleteExamSession, \Inc\Callbacks\Exam\ExamEventCallbacks::class, false],
				[AjaxHook::SaveExamEvent, \Inc\Callbacks\Exam\ExamEventCallbacks::class, false],
				[AjaxHook::PublishExamEvent, \Inc\Callbacks\Exam\ExamEventCallbacks::class, false],
				[AjaxHook::MoveExamSession, \Inc\Callbacks\Exam\ExamEventCallbacks::class, false],
				[AjaxHook::CancelExamSession, \Inc\Callbacks\Exam\ExamEventCallbacks::class, false],
				[AjaxHook::CancelExamEvent, \Inc\Callbacks\Exam\ExamEventCallbacks::class, false],
				[AjaxHook::DeleteExamEvent, \Inc\Callbacks\Exam\ExamEventCallbacks::class, false],
				[AjaxHook::GetExamConduct, \Inc\Callbacks\Exam\ExamConductCallbacks::class, false],
				[AjaxHook::CancelExamRegistrationByStaff, \Inc\Callbacks\Exam\ExamConductCallbacks::class, false],
				[AjaxHook::TransferExamRegistration, \Inc\Callbacks\Exam\ExamConductCallbacks::class, false],
				[AjaxHook::ExtendExamAttempt, \Inc\Callbacks\Exam\ExamConductCallbacks::class, false],
				[AjaxHook::MarkExamArrival, \Inc\Callbacks\Exam\ExamConductCallbacks::class, false],
				[AjaxHook::SetExamSeat, \Inc\Callbacks\Exam\ExamConductCallbacks::class, false],
				[AjaxHook::AssignExamPaperVariant, \Inc\Callbacks\Exam\ExamConductCallbacks::class, false],
				[AjaxHook::AddExamGuestOnSite, \Inc\Callbacks\Exam\ExamConductCallbacks::class, false],
				[AjaxHook::AddExamStudent, \Inc\Callbacks\Exam\ExamConductCallbacks::class, false],
				[AjaxHook::IssueExamGuestPayLink, \Inc\Callbacks\Exam\ExamConductCallbacks::class, false],
				[AjaxHook::AcceptExamHoldWithoutPayment, \Inc\Callbacks\Exam\ExamConductCallbacks::class, false],
				[AjaxHook::AdmitExamGuest, \Inc\Callbacks\Exam\ExamConductCallbacks::class, false],
				[AjaxHook::ConfirmExamGuest, \Inc\Callbacks\Exam\ExamConductCallbacks::class, false],
				[AjaxHook::NotifyExamGuest, \Inc\Callbacks\Exam\ExamConductCallbacks::class, false],
				[AjaxHook::DeleteExamRegistration, \Inc\Callbacks\Exam\ExamConductCallbacks::class, false],
				[AjaxHook::IssueExamEntryLink, \Inc\Callbacks\Exam\ExamConductCallbacks::class, false],
				[AjaxHook::GetExamPaymentQueue, \Inc\Callbacks\Exam\ExamPaymentQueueCallbacks::class, false],
				[AjaxHook::ResolveExamPayment, \Inc\Callbacks\Exam\ExamPaymentQueueCallbacks::class, false],
				[AjaxHook::MarkExamLinkPassed, \Inc\Callbacks\Exam\ExamConductCallbacks::class, false],
				[AjaxHook::GetExamReports, \Inc\Callbacks\Exam\ExamReportCallbacks::class, false],
				[AjaxHook::SaveExamReport, \Inc\Callbacks\Exam\ExamReportCallbacks::class, false],
				[AjaxHook::AddExamReportMember, \Inc\Callbacks\Exam\ExamReportCallbacks::class, false],
				[AjaxHook::RemoveExamReportMember, \Inc\Callbacks\Exam\ExamReportCallbacks::class, false],
				[AjaxHook::IssueExamReportLink, \Inc\Callbacks\Exam\ExamReportCallbacks::class, false],
				[AjaxHook::RevokeExamReportLink, \Inc\Callbacks\Exam\ExamReportCallbacks::class, false],
				[AjaxHook::AnonymizeExamGuest, \Inc\Callbacks\Exam\ExamConductCallbacks::class, false],
				[AjaxHook::DeleteExamGuest, \Inc\Callbacks\Exam\ExamConductCallbacks::class, false],
				[AjaxHook::IssueExamResultLink, \Inc\Callbacks\Exam\ExamConductCallbacks::class, false],
				[AjaxHook::RevokeExamResultLink, \Inc\Callbacks\Exam\ExamConductCallbacks::class, false],
				[AjaxHook::ApproveExamAttempts, \Inc\Callbacks\Exam\ExamConductCallbacks::class, false],
				[AjaxHook::CorrectExamResult, \Inc\Callbacks\Exam\ExamConductCallbacks::class, false],
				[AjaxHook::ExportExamParticipants, \Inc\Callbacks\Exam\ExamConductCallbacks::class, false],
				[AjaxHook::GetExamPrintList, \Inc\Callbacks\Exam\ExamConductCallbacks::class, false],
				[AjaxHook::GetExamUnregistered, \Inc\Callbacks\Exam\ExamUnregisteredCallbacks::class, false],
				[AjaxHook::ExportExamUnregistered, \Inc\Callbacks\Exam\ExamUnregisteredCallbacks::class, false],
				[AjaxHook::GetExamUnregisteredPrintList, \Inc\Callbacks\Exam\ExamUnregisteredCallbacks::class, false],
				[AjaxHook::GetExamResults, \Inc\Callbacks\Exam\ExamResultCallbacks::class, false],
				[AjaxHook::GetExamStats, \Inc\Callbacks\Exam\ExamStatsCallbacks::class, false],
				[AjaxHook::GetExamSources, \Inc\Callbacks\Exam\ExamSourceCallbacks::class, false],
				[AjaxHook::SaveExamSource, \Inc\Callbacks\Exam\ExamSourceCallbacks::class, false],
				[AjaxHook::IssueExamSourceLink, \Inc\Callbacks\Exam\ExamSourceCallbacks::class, false],
				[AjaxHook::ReissueExamSourceLink, \Inc\Callbacks\Exam\ExamSourceCallbacks::class, false],
				[AjaxHook::RevokeExamSourceLink, \Inc\Callbacks\Exam\ExamSourceCallbacks::class, false],
				[AjaxHook::ToggleExamSource, \Inc\Callbacks\Exam\ExamSourceCallbacks::class, false],
				[AjaxHook::DeleteExamSource, \Inc\Callbacks\Exam\ExamSourceCallbacks::class, false],
				[AjaxHook::SetExamPublicRegistration, \Inc\Callbacks\Exam\ExamSourceCallbacks::class, false],
				[AjaxHook::SubmitExamGuestApplication, \Inc\Callbacks\Exam\GuestApplicationCallbacks::class, true],
				[AjaxHook::TrackExamSignupForm, \Inc\Callbacks\Exam\GuestApplicationCallbacks::class, true],
				[AjaxHook::CheckExamApplicationStatus, \Inc\Callbacks\Exam\GuestApplicationCallbacks::class, true],
				[AjaxHook::EndExamGuestSession, \Inc\Callbacks\Exam\GuestEntryCallbacks::class, true],
			],
			\Inc\Controllers\Profile\LearnerProfileController::class => [
				[AjaxHook::GetLearnerProfile, \Inc\Callbacks\Profile\LearnerCallbacks::class, false],
				[AjaxHook::VisitLearnerProfile, \Inc\Callbacks\Profile\LearnerCallbacks::class, false],
				[AjaxHook::StartSelfPacedCourse, \Inc\Callbacks\Profile\SelfPacedEnrollmentCallbacks::class, false],
				[AjaxHook::SaveHomeLayout, \Inc\Callbacks\Profile\LearnerCallbacks::class, false],
				[AjaxHook::LogLearnerActivity, \Inc\Callbacks\Profile\LearnerActivityCallbacks::class, false],
			],
			\Inc\Controllers\Group\ScheduleController::class => [
				[AjaxHook::AssignCourse, \Inc\Callbacks\Course\ProgramCallbacks::class, false],
				[AjaxHook::GetSubjectCourses, \Inc\Callbacks\Course\ProgramCallbacks::class, false],
				[AjaxHook::ContinueProgramLesson, \Inc\Callbacks\Course\ProgramCallbacks::class, false],
				[AjaxHook::ReplaceProgramTopic, \Inc\Callbacks\Course\ProgramCallbacks::class, false],
				[AjaxHook::RemoveProgramContinuation, \Inc\Callbacks\Course\ProgramCallbacks::class, false],
				[AjaxHook::GetGroupProgram, \Inc\Callbacks\Course\ProgramCallbacks::class, false],
				[AjaxHook::GetGroupActivity, \Inc\Callbacks\Course\ProgramCallbacks::class, false],
				[AjaxHook::PublishProgram, \Inc\Callbacks\Course\ProgramCallbacks::class, false],
				[AjaxHook::UnpublishProgram, \Inc\Callbacks\Course\ProgramCallbacks::class, false],
				[AjaxHook::PinLesson, \Inc\Callbacks\Course\LessonScheduleCallbacks::class, false],
				[AjaxHook::UnpinLesson, \Inc\Callbacks\Course\LessonScheduleCallbacks::class, false],
				[AjaxHook::GetGroupCalendar, \Inc\Callbacks\Course\LessonScheduleCallbacks::class, false],
				[AjaxHook::GetFreeRooms, \Inc\Callbacks\Course\LessonScheduleCallbacks::class, false],
				[AjaxHook::CreateIndividualLesson, \Inc\Callbacks\Course\IndividualLessonCallbacks::class, false],
				[AjaxHook::UpdateExtraLessons, \Inc\Callbacks\Course\IndividualLessonCallbacks::class, false],
				[AjaxHook::DeleteExtraLessons, \Inc\Callbacks\Course\IndividualLessonCallbacks::class, false],
				[AjaxHook::GetIndividualSlots, \Inc\Callbacks\Course\IndividualLessonCallbacks::class, false],
				[AjaxHook::GetLessonCandidates, \Inc\Callbacks\Course\IndividualLessonCallbacks::class, false],
				[AjaxHook::AssignIndividualLesson, \Inc\Callbacks\Course\IndividualLessonCallbacks::class, false],
				[AjaxHook::UpdateIndividualLesson, \Inc\Callbacks\Course\IndividualLessonCallbacks::class, false],
				[AjaxHook::GetGroupRoster, \Inc\Callbacks\Course\GroupRosterCallbacks::class, false],
				[AjaxHook::GetStudentSummary, \Inc\Callbacks\Course\GroupRosterCallbacks::class, false],
				[AjaxHook::GetTeacherStudents, \Inc\Callbacks\Course\GroupRosterCallbacks::class, false],
				[AjaxHook::SetLessonExtraWorks, \Inc\Callbacks\Course\LessonDeliveryCallbacks::class, false],
				[AjaxHook::GetWorkDeadlines, \Inc\Callbacks\Course\LessonDeliveryCallbacks::class, false],
				[AjaxHook::SaveWorkDeadlines, \Inc\Callbacks\Course\LessonDeliveryCallbacks::class, false],
				[AjaxHook::SetRecordingUrl, \Inc\Callbacks\Course\LessonDeliveryCallbacks::class, false],
			],
			\Inc\Controllers\Group\SubstitutionController::class => [
				[AjaxHook::AssignSubstitute, \Inc\Callbacks\Course\SubstitutionCallbacks::class, false],
				[AjaxHook::RevokeSubstitute, \Inc\Callbacks\Course\SubstitutionCallbacks::class, false],
				[AjaxHook::GetGroupSubstitutions, \Inc\Callbacks\Course\SubstitutionCallbacks::class, false],
				[AjaxHook::GetSubstitutionsData, \Inc\Callbacks\Course\SubstitutionCallbacks::class, false],
				[AjaxHook::SetRoomOverride, \Inc\Callbacks\Course\SubstitutionCallbacks::class, false],
			],
			\Inc\Controllers\Group\JournalController::class => [
				[AjaxHook::GetGroupJournal, \Inc\Callbacks\Course\JournalCallbacks::class, false],
				[AjaxHook::SaveAttendance, \Inc\Callbacks\Course\JournalCallbacks::class, false],
				[AjaxHook::BulkAttendance, \Inc\Callbacks\Course\JournalCallbacks::class, false],
				[AjaxHook::ClearAttendance, \Inc\Callbacks\Course\JournalCallbacks::class, false],
			],
			\Inc\Controllers\Group\RoomController::class => [
				[AjaxHook::GetRooms, \Inc\Callbacks\Course\RoomCallbacks::class, false],
				[AjaxHook::SaveRoom, \Inc\Callbacks\Course\RoomCallbacks::class, false],
				[AjaxHook::DeleteRoom, \Inc\Callbacks\Course\RoomCallbacks::class, false],
				[AjaxHook::AssignGroupRoom, \Inc\Callbacks\Course\RoomCallbacks::class, false],
			],
			\Inc\Controllers\Profile\NotificationController::class => [
				[AjaxHook::GetNotifications, \Inc\Callbacks\Profile\NotificationCallbacks::class, false],
				[AjaxHook::GetNotificationsCount, \Inc\Callbacks\Profile\NotificationCallbacks::class, false],
				[AjaxHook::MarkNotificationRead, \Inc\Callbacks\Profile\NotificationCallbacks::class, false],
				[AjaxHook::MarkAllNotificationsRead, \Inc\Callbacks\Profile\NotificationCallbacks::class, false],
			],
			\Inc\Controllers\Profile\ProfileDashboardController::class => [
				[AjaxHook::GetProfileDashboard, \Inc\Callbacks\Profile\DashboardCallbacks::class, false],
				[AjaxHook::GetSubjectRanking, \Inc\Callbacks\Profile\RankingCallbacks::class, false],
				[AjaxHook::GetTaughtCourseProgram, \Inc\Callbacks\Profile\TeacherCoursesCallbacks::class, false],
			],
		];
		foreach ($manifest as $controller => $actions) {
			$container = new Container();
			$registrar = $container->get($controller);
			$GLOBALS['_fs_test_hook_registrations'] = [];
			try {
				$registrar->register();
				$actual = $GLOBALS['_fs_test_hook_registrations'];
				$expected = [];
				foreach ($actions as [$hook, $class, $public]) {
					$expected[] = [$hook->action(), $class, $hook->callbackMethod()];
					if ($public) $expected[] = [$hook->noPrivAction(), $class, $hook->callbackMethod()];
				}
				self::assertCount(count($expected), $actual, $controller);
				foreach ($actual as $index => $entry) {
					$target = (new ReflectionFunction($entry['callback']))->getStaticVariables();
					self::assertSame($expected[$index], [$entry['hook'], $target['class'], $target['method']]);
					self::assertTrue((new ReflectionMethod($target['class'], $target['method']))->isPublic());
					self::assertSame(10, $entry['priority']);
					self::assertSame(1, $entry['args']);
				}
				$instances = (new ReflectionProperty(Container::class, 'instances'))->getValue($container);
				self::assertSame([DeferredCallbacks::class, $controller], array_keys($instances));
			} finally {
				unset($GLOBALS['_fs_test_hook_registrations']);
			}
		}
	}

	public function testInvokingRegisteredActionResolvesOnlyItsOriginalCallback(): void {
		$target = $this->createMock(Inc\Callbacks\Log\LogsCallbacks::class);
		$target->expects(self::once())->method('ajaxExportGroups');
		$container = new class($target) extends Container {
			public array $requested = [];
			public function __construct(private object $target) {}
			public function get(string $class): object {
				$this->requested[] = $class;
				return $this->target;
			}
		};
		$controller = new Inc\Controllers\Log\LogsController(new DeferredCallbacks($container));
		$GLOBALS['_fs_test_hook_registrations'] = [];
		try {
			$controller->register();
			self::assertSame([], $container->requested);
			foreach ($GLOBALS['_fs_test_hook_registrations'] as $entry) {
				if ($entry['hook'] === AjaxHook::ExportGroups->action()) {
					$entry['callback']();
				}
			}
			self::assertSame([Inc\Callbacks\Log\LogsCallbacks::class], $container->requested);
		} finally {
			unset($GLOBALS['_fs_test_hook_registrations']);
		}
	}
}
