<?php

declare( strict_types=1 );

namespace Inc\Controllers\Course;

use Inc\Controllers\System\AjaxController;

use Inc\Callbacks\Course\LessonPlayerCallbacks;
use Inc\Enums\Wp\AjaxHook;

/**
 * Class LessonProgressController
 *
 * Регистрирует AJAX-хуки пошагового плеера урока и сдачи интерактивных заданий.
 *
 * @package Inc\Controllers
 */
class LessonProgressController extends AjaxController {

	public function __construct(
		private readonly LessonPlayerCallbacks      $callbacks,
	) {
		parent::__construct();
	}

	protected function ajaxActions(): array {
		return array(
			array( AjaxHook::MarkStepProgress, $this->callbacks ),
		);
	}
}
