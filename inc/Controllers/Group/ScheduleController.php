<?php

declare( strict_types=1 );

namespace Inc\Controllers\Group;

use Inc\Controllers\System\AjaxController;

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

	public function __construct(
		private readonly ProgramCallbacks          $program,
		private readonly LessonScheduleCallbacks   $schedule,
		private readonly IndividualLessonCallbacks $individual,
		private readonly GroupRosterCallbacks      $roster,
		private readonly LessonDeliveryCallbacks   $delivery,
	) {
		parent::__construct();
	}

	protected function ajaxActions(): array {
		return array(
			// Состав программы и её публикация
			array( AjaxHook::AssignCourse,            $this->program ),
			array( AjaxHook::GetSubjectCourses,       $this->program ),
			array( AjaxHook::ReplaceProgramTopic,     $this->program ),
			array( AjaxHook::RemoveProgramContinuation, $this->program ),
			array( AjaxHook::GetGroupProgram,         $this->program ),
			array( AjaxHook::GetGroupActivity,        $this->program ),
			array( AjaxHook::PublishProgram,          $this->program ),
			array( AjaxHook::UnpublishProgram,        $this->program ),

			// Ручное управление датами
			array( AjaxHook::GetScheduledLessonContext, $this->schedule ),
			array( AjaxHook::CreateScheduledLessonDraft, $this->schedule ),
			array( AjaxHook::GetScheduledLessonDraft, $this->schedule ),
			array( AjaxHook::FinishScheduledLessonDraft, $this->schedule ),
			array( AjaxHook::PinLesson,               $this->schedule ),
			array( AjaxHook::UnpinLesson,             $this->schedule ),
			array( AjaxHook::GetGroupCalendar,        $this->schedule ),
			array( AjaxHook::GetFreeRooms,            $this->schedule ),

			// Индивидуальные занятия
			array( AjaxHook::CreateIndividualLesson,  $this->individual ),
			array( AjaxHook::UpdateExtraLessons,      $this->individual ),
			array( AjaxHook::DeleteExtraLessons,      $this->individual ),
			array( AjaxHook::GetIndividualSlots,      $this->individual ),
			array( AjaxHook::GetLessonCandidates,     $this->individual ),
			array( AjaxHook::AssignIndividualLesson,  $this->individual ),
			array( AjaxHook::UpdateIndividualLesson,  $this->individual ),

			// Ростер группы
			array( AjaxHook::GetGroupRoster,          $this->roster ),
			array( AjaxHook::GetStudentSummary,       $this->roster ),
			array( AjaxHook::GetGroupWorkStudent,     $this->roster ),
			array( AjaxHook::GetTeacherStudents,      $this->roster ),

			// Доставка занятия: работы, дедлайны, запись
			array( AjaxHook::SetLessonExtraWorks,     $this->delivery ),
			array( AjaxHook::GetWorkDeadlines,        $this->delivery ),
			array( AjaxHook::SaveWorkDeadlines,       $this->delivery ),
			array( AjaxHook::SetRecordingUrl,         $this->delivery ),
			array( AjaxHook::SetLessonBroadcast,      $this->delivery ),
		);
	}
}
