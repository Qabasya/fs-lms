<?php

declare( strict_types=1 );

namespace Inc\Controllers\Course;

use Inc\Controllers\System\AjaxController;

use Inc\Callbacks\Course\BatchSubmissionCallbacks;
use Inc\Callbacks\Course\GradingCallbacks;
use Inc\Callbacks\Course\PassedWorksCallbacks;
use Inc\Callbacks\Course\SubmissionCallbacks;
use Inc\Enums\Wp\AjaxHook;

class SubmissionController extends AjaxController {

	public function __construct(
		private readonly SubmissionCallbacks      $submissionCallbacks,
		private readonly GradingCallbacks         $gradingCallbacks,
		private readonly BatchSubmissionCallbacks $batchCallbacks,
		private readonly PassedWorksCallbacks     $passedWorksCallbacks,
	) {
		parent::__construct();
	}

	protected function ajaxActions(): array {
		return array(
			array( AjaxHook::SaveGrade,             $this->gradingCallbacks ),
			array( AjaxHook::ReturnSubmission,      $this->gradingCallbacks ),
			array( AjaxHook::CompleteReview,        $this->gradingCallbacks ),
			array( AjaxHook::GetWorkDetail,         $this->gradingCallbacks ),
			array( AjaxHook::GetWorkAttemptHistory, $this->gradingCallbacks ),
			array( AjaxHook::ResetAttempts,         $this->gradingCallbacks ),
			array( AjaxHook::SubmitBatchWork,       $this->batchCallbacks ),
			array( AjaxHook::PreparePractice, $this->batchCallbacks ),
			array( AjaxHook::SubmitPracticeTask, $this->batchCallbacks ),
			array( AjaxHook::SavePracticeCode, $this->batchCallbacks ),
			array( AjaxHook::CheckWorkTask,         $this->batchCallbacks ),
			array( AjaxHook::GradeBatchTask,        $this->batchCallbacks ),
			array( AjaxHook::GetGroupLessonMatrix, $this->passedWorksCallbacks ),
			array( AjaxHook::GetGroupLessonTaskPreview, $this->passedWorksCallbacks ),
			array( AjaxHook::GetPassedWorks,        $this->passedWorksCallbacks ),
			array( AjaxHook::GetPassedWorkStudents, $this->passedWorksCallbacks ),
			array( AjaxHook::CreditWork,            $this->passedWorksCallbacks ),
			array( AjaxHook::UncreditWork,          $this->passedWorksCallbacks ),
		);
	}

	/** Файл ответа ОГЭ у гостя экзамена: владелец файла — его попытка (проверяется по гостевой сессии). */
	protected function publicAjaxActions(): array {
		return array(
			array( AjaxHook::UploadAnswerFile, $this->submissionCallbacks ),
		);
	}
}
