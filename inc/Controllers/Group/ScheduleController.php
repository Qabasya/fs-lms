<?php

declare( strict_types=1 );

namespace Inc\Controllers\Group;

use Inc\Controllers\System\AjaxController;
use Inc\Core\DeferredCallbacks;

use Inc\Callbacks\Course\GroupRosterCallbacks;
use Inc\Callbacks\Course\IndividualLessonCallbacks;
use Inc\Callbacks\Course\LessonDeliveryCallbacks;
use Inc\Callbacks\Course\LessonScheduleCallbacks;
use Inc\Callbacks\Course\ProgramCallbacks;
use Inc\Enums\Wp\AjaxHook;

/**
 * Регистрация AJAX КТП: состав программы, ручное расписание, индивидуальные
 * занятия, ростер и «доставка» занятия — каждый блок в своём Callbacks-классе.
 */
class ScheduleController extends AjaxController {

	public function __construct( private readonly DeferredCallbacks $deferred ) {
		parent::__construct();
	}

	protected function ajaxActions(): array {
		return array(
			// Состав программы и её публикация
			$this->deferred->ajax( AjaxHook::AssignCourse, ProgramCallbacks::class ),
			$this->deferred->ajax( AjaxHook::GetSubjectCourses, ProgramCallbacks::class ),
			$this->deferred->ajax( AjaxHook::ContinueProgramLesson, ProgramCallbacks::class ),
			$this->deferred->ajax( AjaxHook::ReplaceProgramTopic, ProgramCallbacks::class ),
			$this->deferred->ajax( AjaxHook::RemoveProgramContinuation, ProgramCallbacks::class ),
			$this->deferred->ajax( AjaxHook::GetGroupProgram, ProgramCallbacks::class ),
			$this->deferred->ajax( AjaxHook::GetGroupActivity, ProgramCallbacks::class ),
			$this->deferred->ajax( AjaxHook::PublishProgram, ProgramCallbacks::class ),
			$this->deferred->ajax( AjaxHook::UnpublishProgram, ProgramCallbacks::class ),

			// Ручное управление датами
			$this->deferred->ajax( AjaxHook::PinLesson, LessonScheduleCallbacks::class ),
			$this->deferred->ajax( AjaxHook::UnpinLesson, LessonScheduleCallbacks::class ),
			$this->deferred->ajax( AjaxHook::GetGroupCalendar, LessonScheduleCallbacks::class ),
			$this->deferred->ajax( AjaxHook::GetFreeRooms, LessonScheduleCallbacks::class ),

			// Индивидуальные занятия
			$this->deferred->ajax( AjaxHook::CreateIndividualLesson, IndividualLessonCallbacks::class ),
			$this->deferred->ajax( AjaxHook::UpdateExtraLessons, IndividualLessonCallbacks::class ),
			$this->deferred->ajax( AjaxHook::DeleteExtraLessons, IndividualLessonCallbacks::class ),
			$this->deferred->ajax( AjaxHook::GetIndividualSlots, IndividualLessonCallbacks::class ),
			$this->deferred->ajax( AjaxHook::GetLessonCandidates, IndividualLessonCallbacks::class ),
			$this->deferred->ajax( AjaxHook::AssignIndividualLesson, IndividualLessonCallbacks::class ),
			$this->deferred->ajax( AjaxHook::UpdateIndividualLesson, IndividualLessonCallbacks::class ),

			// Ростер группы
			$this->deferred->ajax( AjaxHook::GetGroupRoster, GroupRosterCallbacks::class ),
			$this->deferred->ajax( AjaxHook::GetStudentSummary, GroupRosterCallbacks::class ),
			$this->deferred->ajax( AjaxHook::GetTeacherStudents, GroupRosterCallbacks::class ),

			// Доставка занятия: работы, дедлайны, запись
			$this->deferred->ajax( AjaxHook::SetLessonExtraWorks, LessonDeliveryCallbacks::class ),
			$this->deferred->ajax( AjaxHook::GetWorkDeadlines, LessonDeliveryCallbacks::class ),
			$this->deferred->ajax( AjaxHook::SaveWorkDeadlines, LessonDeliveryCallbacks::class ),
			$this->deferred->ajax( AjaxHook::SetRecordingUrl, LessonDeliveryCallbacks::class ),
		);
	}
}
