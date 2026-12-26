<?php

declare( strict_types=1 );

namespace Inc\Services\Course;

use Inc\DTO\Course\CourseDTO;
use Inc\DTO\Course\LessonDTO;
use Inc\DTO\Course\ModuleDTO;
use Inc\DTO\Course\StepDTO;
use Inc\Enums\Wp\PostMetaName;
use Inc\Enums\Course\StepType;
use Inc\Enums\Course\AccessMode;
use Inc\Enums\Course\WorkType;
use Inc\Managers\Course\CourseManager;
use Inc\Managers\Course\LessonManager;
use Inc\Managers\Wp\PostManager;
use Inc\Repositories\WPDBRepositories\GroupsRepository;
use Inc\Services\Subject\PostTypeResolver;

/**
 * Class CourseBuilderService
 *
 * Read/write-движок Stepik-style конструктора курса (канон — design_handoff_course_builder/).
 * Собирает дерево «курс → модули → уроки → шаги» для JS-приложения и сохраняет структуру.
 * Контент шага правится отдельно (reuse LessonAuthoringService / SaveLessonSteps).
 *
 * @package Inc\Services\Course
 */
class CourseBuilderService {

	public function __construct(
		private readonly CourseManager $courses,
		private readonly LessonManager $lessons,
		private readonly PostManager $posts,
		private readonly ContentCloneService $cloneService,
		private readonly GroupsRepository $groups,
		private readonly OpenCourseValidator $openCourseValidator,
		private readonly ContentUsageService $usage,
		private readonly SelfPacedCourseService $selfPaced,
		private readonly SelfPacedContentGuard $selfPacedGuard,
	) {}

	public function catalog( array $subjectKeys ): array {
		$items = array();
		foreach ( $subjectKeys as $key ) {
			foreach ( $this->posts->search( PostTypeResolver::courses( $key ), array( 'limit' => -1 ) ) as $post ) {
				$items[] = array( 'id' => $post->ID, 'title' => $post->post_title, 'subject' => $key, 'status' => $post->post_status );
			}
		}
		return $items;
	}

	/**
	 * Создаёт черновик курса (для «Новый курс»).
	 *
	 * @param string $subjectKey
	 * @param string $title
	 *
	 * @return int ID нового курса (0 — неудача).
	 */
	public function createCourse( string $subjectKey, string $title ): int {
		$dto = CourseDTO::fromArray(
			array(
				'subject_key' => $subjectKey,
				'title'       => '' !== $title ? $title : 'Новый курс',
				'modules'     => array(),
				'author_id'   => get_current_user_id(),
				'status'      => 'draft',
			)
		);

		return $this->courses->create( $subjectKey, $dto );
	}

	/**
	 * Полное дерево курса для JS-приложения конструктора.
	 *
	 * @param int $courseId
	 *
	 * @return array<string, mixed>|null null — курс не найден.
	 */
	public function buildTree( int $courseId ): ?array {
		$course = $this->courses->get( $courseId );
		if ( null === $course ) {
			return null;
		}

		$sharedRefs = $this->usage->sharedStepRefs( $course->subjectKey );

		$modules = array();
		foreach ( $course->modules as $module ) {
			$lessons = array();
			foreach ( $module->lessonIds as $lessonId ) {
				$lesson = $this->lessons->get( $lessonId );
				if ( null !== $lesson ) {
					$lessons[] = $this->lessonNode( $lesson, $sharedRefs );
				}
			}

			$modules[] = array(
				'id'          => $module->id,
				'title'       => $module->title,
				'description' => $module->description,
				'supplementary' => $module->supplementary,
				'lessons'     => $lessons,
			);
		}

		$author      = get_user_by( 'id', $course->authorId );
		$author_name = $author instanceof \WP_User ? $author->display_name : '';

		return array(
			'id'                    => $course->id,
			'title'                 => $course->title,
			'subject_key'           => $course->subjectKey,
			'status'                => $course->status,
			'self_paced_enabled'    => $course->selfPacedEnabled,
			'audience_subject_keys' => $course->audienceSubjectKeys,
			'service_group_id'      => $course->serviceGroupId,
			'author_id'             => $course->authorId,
			'author_name'           => $author_name,
			'thumbnail'             => get_the_post_thumbnail_url( $course->id, 'medium' ) ?: '',
			'thumbnail_id'          => (int) get_post_thumbnail_id( $course->id ), // аватар курса: 0 — не задан
			'modules'               => $modules,
			// Эпик 15 (follow-up П6): курс уже ведётся открытой группой, но содержит
			// контент без автопроверки — предупреждение автору (новые уроки в открытую
			// группу не дозальются, syncCourseLessons такую группу пропускает).
			'open_warning'          => $this->openGroupWarning( $course ),
		);
	}

	/** @return string|null Текст предупреждения или null, если всё в порядке. */
	private function openGroupWarning( CourseDTO $course ): ?string {
		$hasOpenGroup = false;
		foreach ( $this->groups->findByCourse( $course->id ) as $g ) {
			if ( AccessMode::Open === AccessMode::fromValueOrDefault( (string) ( $g->access_mode ?? '' ) ) ) {
				$hasOpenGroup = true;
				break;
			}
		}
		if ( ! $hasOpenGroup ) {
			return null;
		}

		$problems = $this->openCourseValidator->problems( $course );
		if ( empty( $problems ) ) {
			return null;
		}

		return 'Курс ведётся открытой группой, но содержит контент без автопроверки — '
			. 'эти уроки не попадут ученикам открытой группы: ' . implode( '; ', $problems );
	}

	/**
	 * Сохраняет структуру курса (модули: порядок, заголовки, состав/порядок уроков).
	 * Заголовок/описание/статус курса не трогаются. Чужие уроки отбрасываются.
	 *
	 * @param int                                                                $courseId
	 * @param array<int, array{id?: string, title?: string, lesson_ids?: array}> $rawModules
	 *
	 * @return bool
	 */
	public function saveStructure( int $courseId, array $rawModules ): bool {
		$course = $this->courses->get( $courseId );
		if ( null === $course ) {
			return false;
		}

		$modules = array();
		foreach ( $rawModules as $raw ) {
			if ( ! is_array( $raw ) ) {
				continue;
			}
			$modules[] = ModuleDTO::fromArray(
				array(
					'id'          => (string) ( $raw['id'] ?? '' ) ?: $this->generateId( 'm' ),
					'title'       => (string) ( $raw['title'] ?? '' ),
					'description' => (string) ( $raw['description'] ?? '' ),
					'supplementary' => ! empty( $raw['supplementary'] ),
					'lesson_ids'  => $this->validateLessonIds( $course->subjectKey, (array) ( $raw['lesson_ids'] ?? array() ) ),
				)
			);
		}

		return $this->courses->update( $courseId, $this->withModules( $course, $modules ) );
	}

	/**
	 * Создаёт урок-черновик с одним шагом-лекцией и добавляет его в модуль курса.
	 *
	 * @param int    $courseId
	 * @param string $moduleId
	 * @param string $title
	 * @param int    $afterLessonId Урок модуля, после которого вставить новый; 0 или чужой — в конец.
	 *
	 * @return array<string, mixed>|null Нода урока для дерева, либо null.
	 */
	public function createLessonInModule( int $courseId, string $moduleId, string $title, int $afterLessonId = 0 ): ?array {
		$course = $this->courses->get( $courseId );
		if ( null === $course ) {
			return null;
		}

		$lessonDto = LessonDTO::fromArray(
			array(
				'subject_key' => $course->subjectKey,
				'topic'       => '' !== $title ? $title : 'Новый урок',
				'steps'       => array(
					array(
						'key'     => $this->generateId( 's' ),
						'type'    => StepType::Text->value,
						'payload' => array(
							'title'   => 'Лекция',
							'content' => '',
						),
					),
				),
				'author_id'   => get_current_user_id(),
				'status'      => 'draft',
			)
		);

		$lessonId = $this->lessons->create( $course->subjectKey, $lessonDto );
		if ( $lessonId <= 0 ) {
			return null;
		}

		$modules = array();
		$added   = false;
		foreach ( $course->modules as $module ) {
			$lessonIds = $module->lessonIds;
			if ( $module->id === $moduleId ) {
				$pos = $afterLessonId > 0 ? array_search( $afterLessonId, $lessonIds, true ) : false;
				if ( false === $pos ) {
					$lessonIds[] = $lessonId;
				} else {
					array_splice( $lessonIds, $pos + 1, 0, array( $lessonId ) );
				}
				$added = true;
			}
			$modules[] = $module->withLessonIds( $lessonIds );
		}

		if ( ! $added && ! empty( $modules ) ) {
			$last                                  = $modules[ array_key_last( $modules ) ];
			$modules[ array_key_last( $modules ) ] = $last->withLessonIds( array_merge( $last->lessonIds, array( $lessonId ) ) );
		}

		$this->courses->update( $courseId, $this->withModules( $course, $modules ) );

		$created = $this->lessons->get( $lessonId );
		return null !== $created ? $this->lessonNode( $created ) : null;
	}

	/**
	 * Импорт уроков из других предметов в модуль курса: копии уроков (с их работами и
	 * контрольными, см. {@see ContentCloneService::importLessons()}) вставляются после выбранного
	 * урока модуля в порядке выбора.
	 *
	 * Если какой-то из уроков уже импортировался в предмет курса, без `$force` ничего не создаётся:
	 * возвращается список таких уроков — интерфейс переспрашивает автора и повторяет вызов с `$force`.
	 *
	 * @param int    $courseId
	 * @param string $moduleId
	 * @param int[]  $sourceLessonIds Исходные уроки любых предметов (не уроки и групповые форки отбрасываются)
	 * @param int    $afterLessonId   Урок модуля, после которого вставить; 0 или чужой — в конец
	 * @param bool   $force           Импортировать, даже если урок уже импортировался
	 *
	 * @return array{status: string, duplicates?: array<int, array{id: int, title: string}>, nodes?: array<int, array<string, mixed>>, works?: int, assessments?: int}|null
	 *         null — курса нет или импортировать нечего.
	 */
	public function importLessonsFromSubject( int $courseId, string $moduleId, array $sourceLessonIds, int $afterLessonId = 0, bool $force = false ): ?array {
		$course = $this->courses->get( $courseId );
		if ( null === $course ) {
			return null;
		}

		$sources = $this->importableLessons( $sourceLessonIds );
		if ( array() === $sources ) {
			return null;
		}

		$ids = array_keys( $sources );
		if ( ! $force ) {
			$already = $this->cloneService->importedCopies( $ids, $course->subjectKey );
			if ( array() !== $already ) {
				return array(
					'status'     => 'duplicates',
					'duplicates' => array_values(
						array_map(
							static fn( int $id ): array => array(
								'id'    => $id,
								'title' => $sources[ $id ],
							),
							array_intersect( $ids, array_keys( $already ) )
						)
					),
				);
			}
		}

		$imported = $this->cloneService->importLessons( $ids, $course->subjectKey );
		$newIds   = array_values( $imported['lessons'] );
		if ( array() === $newIds ) {
			return null;
		}

		$modules = array();
		$added   = false;
		foreach ( $course->modules as $module ) {
			$lessonIds = $module->lessonIds;
			if ( $module->id === $moduleId ) {
				$pos = $afterLessonId > 0 ? array_search( $afterLessonId, $lessonIds, true ) : false;
				array_splice( $lessonIds, false === $pos ? count( $lessonIds ) : $pos + 1, 0, $newIds );
				$added = true;
			}
			$modules[] = $module->withLessonIds( $lessonIds );
		}
		if ( ! $added && ! empty( $modules ) ) {
			$last                                  = $modules[ array_key_last( $modules ) ];
			$modules[ array_key_last( $modules ) ] = $last->withLessonIds( array_merge( $last->lessonIds, $newIds ) );
		}

		$this->courses->update( $courseId, $this->withModules( $course, $modules ) );

		$nodes = array();
		foreach ( $newIds as $newId ) {
			$created = $this->lessons->get( $newId );
			if ( null !== $created ) {
				$nodes[] = $this->lessonNode( $created );
			}
		}

		return array(
			'status'      => 'imported',
			'nodes'       => $nodes,
			'works'       => $imported['works'],
			'assessments' => $imported['assessments'],
		);
	}

	/**
	 * Оставляет настоящие уроки (не групповые форки, существующие): ID => название.
	 *
	 * @param int[] $lessonIds
	 *
	 * @return array<int, string>
	 */
	private function importableLessons( array $lessonIds ): array {
		$result = array();
		foreach ( array_unique( array_map( 'intval', $lessonIds ) ) as $id ) {
			$post = $id > 0 ? $this->posts->get( $id ) : null;
			if ( ! $post instanceof \WP_Post || ! PostTypeResolver::isLessonPostType( $post->post_type ) ) {
				continue;
			}
			if ( '' !== (string) $this->posts->getMeta( $id, PostMetaName::ForkedForGroup->value ) ) {
				continue;
			}
			$result[ $id ] = $post->post_title;
		}

		return $result;
	}

	/**
	 * Обновляет заголовок и статус публикации урока (без перезаписи шагов).
	 *
	 * @param int    $lessonId
	 * @param string $title
	 * @param bool   $published
	 *
	 * @return bool
	 */
	public function updateLessonMeta( int $lessonId, string $title, bool $published ): bool {
		$post = $this->posts->get( $lessonId );
		if ( null === $post || ! PostTypeResolver::isLessonPostType( $post->post_type ) ) {
			return false;
		}

		$this->posts->update( $lessonId, array( 'post_title' => '' !== $title ? $title : 'Без названия' ) );
		$this->posts->updateStatus( $lessonId, $published ? 'publish' : 'draft' );

		return true;
	}

	/**
	 * @param int    $courseId
	 * @param string $title
	 * @param bool   $published
	 *
	 * @return bool
	 */
	public function updateCourseMeta( int $courseId, ?string $title, ?string $status, int $authorId = 0, ?int $thumbnailId = null, ?bool $selfPacedEnabled = null, ?array $audienceSubjectKeys = null ): bool {
		$post = $this->posts->get( $courseId );
		if ( null === $post || ! PostTypeResolver::isCoursePostType( $post->post_type ) ) {
			return false;
		}

		$allowed_statuses = array( 'draft', 'publish', 'private' );
		$safe_status      = null === $status ? null : ( in_array( $status, $allowed_statuses, true ) ? $status : 'draft' );

		return $this->selfPaced->save(
			$courseId,
			$selfPacedEnabled,
			$audienceSubjectKeys,
			get_current_user_id(),
			function () use ( $courseId, $title, $safe_status, $authorId, $thumbnailId ): bool {

				if ( null !== $title && ! $this->posts->update( $courseId, array( 'post_title' => '' !== $title ? $title : 'Без названия' ) ) ) {
					return false;
				}
				if ( null !== $safe_status && ! $this->posts->updateStatus( $courseId, $safe_status ) ) {
					return false;
				}

				if ( $authorId > 0 ) {
					if ( ! $this->posts->update( $courseId, array( 'post_author' => $authorId ) ) ) {
						return false;
					}
				}

				// null — не трогать, 0 — снять, >0 — задать (не картинка игнорируется менеджером).
				if ( null !== $thumbnailId ) {
					$this->posts->setThumbnail( $courseId, $thumbnailId );
				}

				if ( 'publish' === $safe_status ) {
					$this->publishCourseLessons( $courseId );
				}

				return true;
			}
		);
	}

	/**
	 * Публикует все уроки курса при переходе курса в статус publish.
	 */
	public function publishCourseLessons( int $courseId ): void {
		$course = $this->courses->get( $courseId );
		if ( null === $course ) {
			return;
		}

		foreach ( $course->modules as $module ) {
			foreach ( $module->lessonIds as $lessonId ) {
				$post = $this->posts->get( $lessonId );
				if ( null !== $post && 'publish' !== $post->post_status ) {
					if ( ! $this->posts->updateStatus( $lessonId, 'publish' ) ) {
						throw new \RuntimeException( 'Не удалось опубликовать урок курса.' );
					}
				}
			}
		}
	}

	/**
	 * Нода урока для дерева конструктора.
	 *
	 * @param LessonDTO            $lesson
	 * @param array<string, int[]> $sharedRefs Индекс {@see ContentUsageService::sharedStepRefs()}; без него шаги не помечаются
	 *
	 * @return array<string, mixed>
	 */
	private function lessonNode( LessonDTO $lesson, array $sharedRefs = array() ): array {
		return array(
			'id'        => $lesson->id,
			'title'     => $lesson->topic,
			'published' => 'publish' === $lesson->status,
			'steps'     => array_map( fn( StepDTO $step ): array => $this->stepNode( $step, $this->isSharedStep( $step, $lesson->id, $sharedRefs ) ), $lesson->steps ),
		);
	}

	/**
	 * Работа или контрольная шага стоит ещё в каком-то уроке: правка её содержимого заденет и тот урок.
	 *
	 * @param array<string, int[]> $sharedRefs
	 */
	private function isSharedStep( StepDTO $step, int $lessonId, array $sharedRefs ): bool {
		if ( StepType::Work !== $step->type && StepType::Assessment !== $step->type ) {
			return false;
		}

		$ref = (int) ( $step->payload['ref'] ?? 0 );

		return $ref > 0 && array() !== array_diff( $sharedRefs[ $step->type->value . ':' . $ref ] ?? array(), array( $lessonId ) );
	}

	/**
	 * Нода шага: {key, type, title}. Заголовок инлайн-шага — из payload.title,
	 * ссылочного — из заголовка связанной сущности.
	 *
	 * @param StepDTO $step
	 * @param bool    $shared Работа или контрольная шага общая с другим уроком
	 *
	 * @return array{key: string, type: string, title: string, payload: array, work_type?: string, shared?: bool}
	 */
	private function stepNode( StepDTO $step, bool $shared = false ): array {
		$title = (string) ( $step->payload['title'] ?? '' );

		if ( '' === $title && $step->type->isRef() ) {
			$refId = (int) ( $step->payload['ref'] ?? 0 );
			$post  = $refId > 0 ? $this->posts->get( $refId ) : null;
			$title = $post instanceof \WP_Post ? $post->post_title : '';
		}

		$node = array(
			'key'     => $step->key,
			'type'    => $step->type->value,
			'title'   => '' !== $title ? $title : $step->type->label(),
			'payload' => $step->payload,
		);

		if ( $shared ) {
			$node['shared'] = true;
		}

		// Тип работы нужен конструктору, чтобы показать у шага значок по типу (практика / СР / ДЗ / опрос).
		if ( StepType::Work === $step->type ) {
			if ( empty( $step->payload['ref'] ) && '' !== $step->workType ) {
				$node['work_type'] = $step->workType;
				return $node;
			}
			$meta              = $this->posts->getMeta( (int) ( $step->payload['ref'] ?? 0 ), PostMetaName::Meta->value );
			$node['work_type'] = WorkType::fromValueOrDefault( is_array( $meta ) ? (string) ( $meta['work_type'] ?? '' ) : '' )->value;
		}

		return $node;
	}

	/**
	 * Оставляет только уроки нужного предмета (защита от подмены ссылок).
	 *
	 * @param string $subjectKey
	 * @param array  $lessonIds
	 *
	 * @return int[]
	 */
	private function validateLessonIds( string $subjectKey, array $lessonIds ): array {
		$post_type = PostTypeResolver::lessons( $subjectKey );
		$result    = array();
		foreach ( $lessonIds as $id ) {
			$id   = (int) $id;
			$post = $id > 0 ? $this->posts->get( $id ) : null;
			if ( $post instanceof \WP_Post && $post->post_type === $post_type ) {
				$result[] = $id;
			}
		}

		return $result;
	}

	/**
	 * Копия CourseDTO с заменёнными модулями (DTO неизменяем).
	 *
	 * @param CourseDTO   $course
	 * @param ModuleDTO[] $modules
	 *
	 * @return CourseDTO
	 */
	private function withModules( CourseDTO $course, array $modules ): CourseDTO {
		$candidate = new CourseDTO(
			id             : $course->id,
			subjectKey     : $course->subjectKey,
			title          : $course->title,
			descriptionHtml: $course->descriptionHtml,
			modules        : $modules,
			authorId       : $course->authorId,
			status         : $course->status,
			selfPacedEnabled: $course->selfPacedEnabled,
			audienceSubjectKeys: $course->audienceSubjectKeys,
			serviceGroupId: $course->serviceGroupId,
		);
		$this->selfPacedGuard->assertCourse( $candidate );
		return $candidate;
	}

	/**
	 * Стабильный course-local идентификатор (модуль/шаг), переживает реордер.
	 */
	private function generateId( string $prefix ): string {
		return $prefix . '_' . bin2hex( random_bytes( 5 ) );
	}
}
