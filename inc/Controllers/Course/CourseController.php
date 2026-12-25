<?php

declare( strict_types=1 );

namespace Inc\Controllers\Course;

use Inc\Controllers\System\AjaxController;
use Inc\Core\DeferredCallbacks;

use Inc\Callbacks\Course\CloneCallbacks;
use Inc\Callbacks\Course\CourseBuilderCallbacks;
use Inc\Callbacks\Course\CourseCallbacks;
use Inc\Enums\Wp\AjaxHook;

/**
 * Class CourseController
 *
 * Регистрирует AJAX-хуки конструктора курса (селектор уроков + Stepik-билдер).
 *
 * @package Inc\Controllers
 */
class CourseController extends AjaxController {

	public function __construct( private readonly DeferredCallbacks $deferred ) {
		parent::__construct();
	}

	protected function ajaxActions(): array {
		return array(
			$this->deferred->ajax( AjaxHook::GetCourseLessonCandidates, CourseCallbacks::class ),
			$this->deferred->ajax( AjaxHook::CreateCourseDraft, CourseBuilderCallbacks::class ),
			$this->deferred->ajax( AjaxHook::GetCourseBuilder, CourseBuilderCallbacks::class ),
			$this->deferred->ajax( AjaxHook::SaveCourseStructure, CourseBuilderCallbacks::class ),
			$this->deferred->ajax( AjaxHook::CreateLessonInModule, CourseBuilderCallbacks::class ),
			$this->deferred->ajax( AjaxHook::ImportLessonsFromSubject, CourseBuilderCallbacks::class ),
			$this->deferred->ajax( AjaxHook::UpdateLessonMeta, CourseBuilderCallbacks::class ),
			$this->deferred->ajax( AjaxHook::SaveCourseMeta, CourseBuilderCallbacks::class ),
			$this->deferred->ajax( AjaxHook::CloneLesson, CloneCallbacks::class ),
			$this->deferred->ajax( AjaxHook::CloneWork, CloneCallbacks::class ),
			$this->deferred->ajax( AjaxHook::CloneAssessment, CloneCallbacks::class ),
			$this->deferred->ajax( AjaxHook::CloneCourse, CloneCallbacks::class ),
			$this->deferred->ajax( AjaxHook::CloneTask, CloneCallbacks::class ),
			$this->deferred->ajax( AjaxHook::ForkLessonForGroup, CloneCallbacks::class ),
		);
	}
}
