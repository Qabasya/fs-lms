<?php

declare( strict_types=1 );

namespace Inc\Controllers\Course;

use Inc\Controllers\System\AjaxController;

use Inc\Callbacks\Course\CloneCallbacks;
use Inc\Callbacks\Course\CourseBuilderCallbacks;
use Inc\Callbacks\Course\CourseCallbacks;
use Inc\Callbacks\Course\CourseCollaboratorCallbacks;
use Inc\Enums\Wp\AjaxHook;

/**
 * Class CourseController
 *
 * Регистрирует AJAX-хуки конструктора курса (селектор уроков + Stepik-билдер).
 *
 * @package Inc\Controllers
 */
class CourseController extends AjaxController {

	public function __construct(
		private readonly CourseCallbacks        $callbacks,
		private readonly CourseBuilderCallbacks $builderCallbacks,
		private readonly CloneCallbacks         $cloneCallbacks,
		private readonly CourseCollaboratorCallbacks $collaborators,
	) {
		parent::__construct();
	}

	protected function ajaxActions(): array {
		return array(
			array( AjaxHook::GetCourseLessonCandidates, $this->callbacks ),
			array( AjaxHook::CreateOnlineCourseDraft,   $this->builderCallbacks ),
			array( AjaxHook::CreateCourseDraft,         $this->builderCallbacks ),
			array( AjaxHook::GetCourseBuilder,          $this->builderCallbacks ),
			array( AjaxHook::GetBuilderLessonPreview,   $this->builderCallbacks ),
			array( AjaxHook::GetBuilderCourses,         $this->builderCallbacks ),
			array( AjaxHook::GetCourseCollaborators, $this->collaborators ),
			array( AjaxHook::SearchCourseCollaborators, $this->collaborators ),
			array( AjaxHook::ChangeCourseCollaborator, $this->collaborators ),
			array( AjaxHook::GetBuilderLessons,         $this->builderCallbacks ),
			array( AjaxHook::SaveCourseStructure,       $this->builderCallbacks ),
			array( AjaxHook::CreateLessonInModule,      $this->builderCallbacks ),
			array( AjaxHook::ImportLessonsFromSubject,  $this->builderCallbacks ),
			array( AjaxHook::UpdateLessonMeta,          $this->builderCallbacks ),
			array( AjaxHook::SaveCourseMeta,            $this->builderCallbacks ),
			array( AjaxHook::CloneLesson,               $this->cloneCallbacks ),
			array( AjaxHook::CloneWork,                 $this->cloneCallbacks ),
			array( AjaxHook::CloneAssessment,           $this->cloneCallbacks ),
			array( AjaxHook::CloneCourse,               $this->cloneCallbacks ),
			array( AjaxHook::CloneTask,                 $this->cloneCallbacks ),
			array( AjaxHook::ForkLessonForGroup,        $this->cloneCallbacks ),
		);
	}
}
