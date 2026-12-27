<?php

declare( strict_types=1 );

namespace Inc\Controllers\Course;

use Inc\Contracts\ServiceInterface;
use Inc\Core\BaseController;
use Inc\DTO\Course\StepDTO;
use Inc\Enums\Course\WorkType;
use Inc\Enums\Wp\PostMetaName;
use Inc\Managers\Course\LessonManager;
use Inc\Managers\Wp\PostManager;
use Inc\Registrars\MetaBoxRegistrar;
use Inc\Repositories\OptionsRepositories\SubjectRepository;
use Inc\Services\Subject\PostTypeResolver;
use Inc\Shared\Traits\TidiesCoreMetaBoxes;
use Inc\Shared\Traits\TemplateRenderer;

/**
 * Class LessonMetaBoxController
 *
 * Монтирует конструктор шагов (step-builder, T1.5.4) на все CPT {key}_lessons.
 * Сами шаги сохраняются через AJAX (AjaxHook::SaveLessonSteps), поэтому save_post
 * здесь не используется — метабокс только рендерит точку монтажа с инлайн-JSON шагов.
 *
 * @package Inc\Controllers
 */
class LessonMetaBoxController extends BaseController implements ServiceInterface {

	use TidiesCoreMetaBoxes;
	use TemplateRenderer;

	public function __construct(
		private readonly SubjectRepository $subjects,
		private readonly MetaBoxRegistrar  $registrar,
		private readonly LessonManager     $lessons,
		private readonly PostManager       $posts,
	) {
		parent::__construct();
	}

	public function register(): void {
		add_action( 'add_meta_boxes', array( $this, 'handleAddMetaBoxes' ) );
		// Приоритет 100 — после регистрации ядром коробок «Автор»/«Изображение»/«Атрибуты».
		add_action( 'add_meta_boxes', array( $this, 'tidyLessonMetaBoxes' ), 100 );
		// Регистрируем CPT уроков в WP Bakery, чтобы он загружал свои скрипты
		// (включая Backend Editor) на страницах редактирования уроков.
		add_filter( 'vc_is_valid_backend_editor_enabled', array( $this, 'enableVcOnLessonScreens' ) );
	}

	/**
	 * Разрешает Backend Editor WP Bakery на страницах уроков.
	 */
	public function enableVcOnLessonScreens( bool $enabled ): bool {
		if ( $enabled ) {
			return true;
		}
		$screen = get_current_screen();
		return null !== $screen && PostTypeResolver::isLessonPostType( $screen->post_type ?? '' );
	}

	/**
	 * Чистит экран урока от лишних коробок ядра и уносит «Автор» в правый сайдбар.
	 *
	 * @param string $post_type Тип записи текущего экрана.
	 */
	public function tidyLessonMetaBoxes( string $post_type ): void {
		if ( PostTypeResolver::isLessonPostType( $post_type ) ) {
			$this->tidyCoreMetaBoxes( $post_type );
		}
	}

	public function handleAddMetaBoxes(): void {
		$all_subjects = $this->subjects->readAll();
		if ( empty( $all_subjects ) ) {
			return;
		}

		$lesson_post_types = array_map(
			static fn( $subject ) => PostTypeResolver::lessons( $subject->key ),
			$all_subjects
		);

		$this->registrar->add(
			'fs_lms_lesson_metabox',
			'Конструктор урока',
			array( $this, 'renderMetaboxContent' ),
			$lesson_post_types
		)->register();
	}

	public function renderMetaboxContent( \WP_Post $post ): void {
		$lesson  = $this->lessons->get( $post->ID );
		$subject = PostTypeResolver::subjectFromLessonPostType( $post->post_type );
		$steps   = null !== $lesson ? StepDTO::toList( $lesson->steps ) : array();

		foreach ( $steps as &$step ) {
			$ref_id = (int) ( $step['payload']['ref'] ?? $step['payload']['article_id'] ?? 0 );
			if ( $ref_id > 0 ) {
				$step['_title'] = get_the_title( $ref_id );
			}
			if ( 'work' === ( $step['type'] ?? '' ) && $ref_id > 0 ) {
				$meta              = $this->posts->getMeta( $ref_id, PostMetaName::Meta->value );
				$step['work_type'] = WorkType::fromValueOrDefault( is_array( $meta ) ? (string) ( $meta['work_type'] ?? '' ) : '' )->value;
			}
		}
		unset( $step );

		$json = wp_json_encode(
			$steps,
			JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
		);

		$this->render( 'admin/metaboxes/builder-shell', array(
			'root_class' => 'fs-lms-step-builder',
			'data'       => array( 'lesson-id' => $post->ID, 'subject' => $subject, 'level' => 'lesson', 'steps-revision' => $lesson?->stepsRevision() ?? '' ),
			'json'       => (string) $json,
			'outer_wrap' => false,
		) );
	}
}
