<?php

declare( strict_types=1 );

namespace Inc\Services\Course;

use Inc\DTO\Course\CourseDTO;
use Inc\DTO\Course\LessonDTO;
use Inc\DTO\Course\ModuleDTO;
use Inc\DTO\Course\StepDTO;
use Inc\Enums\Wp\PostMetaName;
use Inc\Enums\Course\StepType;
use Inc\Enums\Course\CourseAuthorAccess;
use Inc\Enums\Course\AccessMode;
use Inc\Enums\Course\WorkType;
use Inc\Managers\Course\CourseManager;
use Inc\Managers\Course\LessonManager;
use Inc\Managers\Wp\PostManager;
use Inc\Repositories\WPDBRepositories\GroupsRepository;
use Inc\Services\Subject\PostTypeResolver;
use Inc\Services\Template\TemplateResolver;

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
		private readonly CourseAuthorAccessService $authorAccess,
		private readonly CourseMaterialAccessService $materialAccess,
		private readonly TemplateResolver $templates,
	) {}

	/** Paginated lesson bank; group forks are excluded by LessonManager. */
	public function lessonCatalog( string $subject, string $search = '', string $status = '', int $page = 1 ): array {
		$limit = 50;
		$allowed = array( 'publish', 'draft', 'private' );
		$actor = get_current_user_id();
		if ( ! TeacherSubjectsService::allowsSubject( $actor, $subject ) ) {
			return array( 'rows' => array(), 'has_more' => false );
		}
		$index = $this->usage->lessonCourseIndex( $subject );
		$offset = ( max( 1, $page ) - 1 ) * $limit;
		$lessons = array();
		$batchSize = 100;
		for ( $scan = 0; count( $lessons ) <= $offset + $limit; $scan += $batchSize ) {
			$batch = $this->lessons->getBankBySubject( $subject, array(
				'status' => in_array( $status, $allowed, true ) ? array( $status ) : $allowed,
				'search' => $search,
				'limit' => $batchSize,
				'offset' => $scan,
				'orderby' => array( 'title' => 'ASC', 'ID' => 'ASC' ),
			) );
			foreach ( $batch as $lesson ) {
				if ( $this->materialAccess->lessonAccess( $lesson->id, $actor, false, $index[ $lesson->id ] ?? array() ) ) {
					$lessons[] = $lesson;
				}
			}
			if ( count( $batch ) < $batchSize ) {
				break;
			}
		}
		$rows = array();
		foreach ( array_slice( $lessons, $offset, $limit ) as $lesson ) {
			$error = CoursePublishValidator::lessonContentError( $lesson );
			$courses = array_values( array_filter( $index[ $lesson->id ] ?? array(), fn( array $course ): bool => null !== $this->authorAccess->forCourse( (int) $course['id'], $actor ) ) );
			$rows[] = array(
				'id' => $lesson->id,
				'title' => $lesson->topic,
				'status' => $lesson->status,
				'steps_count' => count( $lesson->steps ),
				'ready' => null === $error,
				'readiness_error' => $error,
				'courses' => $courses,
			);
		}
		return array( 'rows' => $rows, 'has_more' => count( $lessons ) > $offset + $limit );
	}

	/** Standalone methodist bank. Filters are applied before pagination, never to a partial page. */
	public function bankCatalog( string $kind, string $subject, string $search, string $status, int $page, array $filters, string $materialType = '', array $allSubjects = array() ): array {
		return $this->usage->withBankConsumerSnapshot( fn(): array => $this->buildBankCatalog( $kind, $subject, $search, $status, $page, $filters, $materialType, $allSubjects ) );
	}

	private function buildBankCatalog( string $kind, string $subject, string $search, string $status, int $page, array $filters, string $materialType, array $allSubjects ): array {
		$actor = get_current_user_id();
		$read = array();
		$canRead = function ( int $id ) use ( $actor, &$read ): bool {
			return $read[ $id ] ??= $this->materialAccess->canReadMaterial( $id, $actor );
		};
		$canReadLesson = function ( int $id, array $parents ) use ( $actor, &$read ): bool {
			return $read[ $id ] ??= $this->materialAccess->lessonAccess( $id, $actor, false, $parents );
		};
		$index = $this->usage->bankPaths( $canRead, fn( int $id ): bool => null !== $this->authorAccess->forCourse( $id, $actor ), $kind, $canReadLesson )[ $kind ];
		$types = array();
		foreach ( TeacherSubjectsService::filterKeys( $actor, '__all__' === $subject ? $allSubjects : array( $subject ) ) as $key ) {
			foreach ( match ( $kind ) {
				'lesson' => array( PostTypeResolver::lessons( $key ) ),
				'work' => array( PostTypeResolver::works( $key ), PostTypeResolver::assessments( $key ) ),
				'task' => array( PostTypeResolver::tasks( $key ) ),
			} as $type ) {
				$types[ $type ] = $key;
			}
		}
		if ( 'task' === $kind ) {
			$types[ PostTypeResolver::problems() ] = '';
		}
		$statuses = array( 'publish', 'draft', 'private' );
		$rows = array();
		$options = array( 'course' => array(), 'lesson' => array(), 'work' => array(), 'type' => array() );
		$active = array_filter( $filters );
		foreach ( $types as $type => $key ) {
			foreach ( $this->posts->search( $type, array( 'limit' => -1, 'status' => in_array( $status, $statuses, true ) ? array( $status ) : $statuses, 'search' => $search ) ) as $post ) {
				$id = $post->ID;
				$origins = $index[ $id ] ?? array();
				$source = $key;
				if ( PostTypeResolver::isProblemPostType( $type ) ) {
					$source = (string) $this->posts->getMeta( $id, PostMetaName::BankTaskSubject->value );
					if ( '__all__' !== $subject && '' !== $source && $source !== $subject && ! in_array( $subject, array_column( $origins, 'subject_key' ), true ) ) {
						continue;
					}
				}
				if ( ( 'lesson' === $kind && $this->posts->getMeta( $id, PostMetaName::ForkedForGroup->value ) ) || ! $canRead( $id ) ) {
					continue;
				}
				$typeKey = '';
				$typeLabel = '';
				if ( 'work' === $kind ) {
					$meta = $this->posts->getMeta( $id, PostMetaName::Meta->value );
					$workType = WorkType::fromValueOrDefault( (string) ( $meta['work_type'] ?? '' ) );
					$typeKey = PostTypeResolver::isAssessmentPostType( $type ) ? 'assessment' : $workType->value;
					$typeLabel = 'assessment' === $typeKey ? 'Контрольная' : $workType->label();
				} elseif ( 'task' === $kind ) {
					$template = $this->templates->resolveEnum( $post );
					$typeKey = $template->value;
					$typeLabel = $template->label();
				}
				$typeMatches = '' === $materialType || $typeKey === $materialType;
				foreach ( $typeMatches ? $origins : array() as $origin ) {
					foreach ( array( 'course', 'lesson', 'work' ) as $filterKey ) {
						if ( ( 'course' !== $filterKey && ! empty( $filters['course'] ) && (int) ( $origin['course_id'] ?? 0 ) !== $filters['course'] ) || ( 'work' === $filterKey && ! empty( $filters['lesson'] ) && (int) ( $origin['lesson_id'] ?? 0 ) !== $filters['lesson'] ) ) {
							continue;
						}
						if ( ! empty( $origin[ $filterKey . '_id' ] ) ) {
							$options[ $filterKey ][ $origin[ $filterKey . '_id' ] ] = array( 'id' => $origin[ $filterKey . '_id' ], 'title' => $origin[ $filterKey . '_title' ] );
						}
					}
				}
				if ( $active && ! array_filter( $origins, static function ( array $path ) use ( $active ): bool {
					foreach ( $active as $key => $value ) {
						if ( (int) ( $path[ $key . '_id' ] ?? 0 ) !== $value ) {
							return false;
						}
					}
					return true;
				} ) ) {
					continue;
				}
				if ( '' !== $typeKey ) {
					$options['type'][ $typeKey ] = array( 'id' => $typeKey, 'title' => $typeLabel );
				}
				if ( ! $typeMatches ) {
					continue;
				}
				$rows[] = array( 'id' => $id, 'title' => $post->post_title, 'subject_key' => $source, 'status' => $post->post_status, 'kind' => PostTypeResolver::isAssessmentPostType( $type ) ? 'assessment' : $kind, 'type_label' => $typeLabel, 'origins' => $origins );
			}
		}
		usort( $rows, static fn( array $a, array $b ): int => strnatcasecmp( $a['title'], $b['title'] ) ?: $a['id'] <=> $b['id'] );
		$offset = ( max( 1, $page ) - 1 ) * 50;
		$batch = array_slice( $rows, $offset, 50 );
		if ( 'lesson' === $kind ) {
			foreach ( $batch as &$row ) {
				$lesson = $this->lessons->get( $row['id'] );
				$error = $lesson ? CoursePublishValidator::lessonContentError( $lesson ) : 'Урок недоступен';
				$row['ready'] = null === $error;
				$row['readiness_error'] = $error;
			}
			unset( $row );
		}
		return array( 'rows' => $batch, 'has_more' => count( $rows ) > $offset + 50, 'total' => count( $rows ), 'filters' => array_map( 'array_values', $options ) );
	}

	public function catalog( array $subjectKeys ): array {
		$items = array();
		$actor = get_current_user_id();
		foreach ( TeacherSubjectsService::filterKeys( $actor, $subjectKeys ) as $key ) {
			foreach ( $this->courses->getBankBySubject( $key, array( 'limit' => -1, 'status' => array( 'publish', 'draft', 'private' ) ) ) as $course ) {
				$mode = $this->authorAccess->mode( $course, $actor );
				if ( null === $mode ) {
					continue;
				}
				$author = get_user_by( 'id', $course->authorId );
				$items[] = array(
					'id' => $course->id, 'title' => $course->title, 'subject' => $key, 'status' => $course->status,
					'access_mode' => $mode->value,
					'online_source_id' => $this->courses->onlineSource( $course->id ),
					'author_name' => $author instanceof \WP_User ? $author->display_name : '',
				);
			}
		}
		return $items;
	}

	private function requireEdit( CourseDTO $course, ?int $actor = null ): CourseAuthorAccess {
		$mode = $this->authorAccess->mode( $course, $actor ?? get_current_user_id() );
		if ( null === $mode || ! $mode->canEdit() ) {
			throw new \InvalidArgumentException( 'У вас нет права изменять этот курс.' );
		}
		return $mode;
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
		if ( ! $this->authorAccess->eligibleAuthor( get_current_user_id() ) || ! TeacherSubjectsService::allowsSubject( get_current_user_id(), $subjectKey ) ) {
			return 0;
		}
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

	/** Create an independently editable online program from explicitly selected source lessons. */
	public function createOnlineDraft( int $sourceId, array $selected, string $title, string $requestKey ): int {
		$actor = get_current_user_id();
		$selected = array_values( array_unique( array_map( 'intval', $selected ) ) );
		if ( array() === $selected || '' === trim( $title ) || ! preg_match( '/^[a-zA-Z0-9-]{16,80}$/', $requestKey ) ) {
			throw new \InvalidArgumentException( 'Укажите название и выберите уроки.' );
		}
		sort( $selected );
		$key = hash( 'sha256', $actor . ':' . $sourceId . ':' . $requestKey );
		$signature = hash( 'sha256', serialize( array( $title, $selected ) ) );
		$createdIds = array();
		$fileOps = array();
		try {
			return $this->groups->withCourseTransaction( $sourceId, function () use ( $sourceId, $selected, $title, $actor, $key, $signature, &$createdIds, &$fileOps ): int {
				$source = $this->courses->get( $sourceId, true );
				if ( null === $source || null === $this->authorAccess->mode( $source, $actor ) || $this->courses->onlineSource( $sourceId ) > 0 ) {
					throw new \InvalidArgumentException( 'Исходный курс недоступен.' );
				}
				$existing = $this->posts->search( PostTypeResolver::courses( $source->subjectKey ), array(
					'status' => 'any', 'limit' => 1,
					'meta_query' => array( array( 'key' => PostMetaName::CourseOnlineRequest->value, 'value' => $key ) ),
				) );
				if ( $existing ) {
					$existingId = (int) $existing[0]->ID;
					if ( null === $this->authorAccess->forCourse( $existingId, $actor ) ) {
						throw new \InvalidArgumentException( 'Созданная онлайн-программа недоступна.' );
					}
					if ( $this->courses->onlineSource( $existingId ) !== $sourceId || $this->posts->getMeta( $existingId, PostMetaName::CourseOnlineSignature->value ) !== $signature ) {
						throw new \InvalidArgumentException( 'Запрос создания изменился. Откройте форму заново.' );
					}
					return $existingId;
				}
				$ids = array_values( array_intersect( array_unique( $source->lessonIds() ), $selected ) );
				if ( count( $ids ) !== count( $selected ) ) {
					throw new \InvalidArgumentException( 'Состав исходного курса изменился.' );
				}
				foreach ( $ids as $id ) {
					if ( ! $this->materialAccess->lessonAccess( $id, $actor, false ) ) {
						throw new \InvalidArgumentException( 'Один из уроков недоступен.' );
					}
				}
				$copies = $this->cloneService->importLessons( $ids, $source->subjectKey, $createdIds, $fileOps )['lessons'];
				if ( array_diff( $ids, array_keys( $copies ) ) ) {
					throw new \RuntimeException( 'Не удалось скопировать все выбранные уроки.' );
				}
				$modules = array();
				foreach ( $source->modules as $module ) {
					$lessonIds = array_values( array_intersect( $module->lessonIds, $ids ) );
					if ( $lessonIds ) {
						$modules[] = $module->withLessonIds( array_map( static fn( int $id ): int => $copies[ $id ], $lessonIds ) )->toArray();
					}
				}
				$sections = array_values( array_filter( $source->sections, static fn( array $section ): bool => in_array( $section['id'], array_column( $modules, 'section_id' ), true ) ) );
				$dto = CourseDTO::fromArray( array( 'title' => $title, 'subject_key' => $source->subjectKey, 'author_id' => $actor, 'modules' => $modules, 'sections' => $sections, 'status' => 'draft' ) );
				$id = $this->courses->create( $source->subjectKey, $dto );
				if ( $id <= 0 ) {
					throw new \RuntimeException( 'Не удалось создать онлайн-версию.' );
				}
				$createdIds[] = $id;
				$this->posts->updateMeta( $id, PostMetaName::CourseOnlineSource->value, $sourceId );
				$this->posts->updateMeta( $id, PostMetaName::CourseOnlineRequest->value, $key );
				$this->posts->updateMeta( $id, PostMetaName::CourseOnlineSignature->value, $signature );
				if ( $this->courses->onlineSource( $id ) !== $sourceId || $this->posts->getMeta( $id, PostMetaName::CourseOnlineRequest->value ) !== $key || $this->posts->getMeta( $id, PostMetaName::CourseOnlineSignature->value ) !== $signature || $this->courses->get( $id, true )?->structureRevision() !== $dto->structureRevision() ) {
					throw new \RuntimeException( 'Не удалось сохранить онлайн-программу.' );
				}
				return $id;
			} );
		} catch ( \Throwable $error ) {
			$this->cloneService->rollbackImportedFiles( $fileOps );
			throw $error;
		} finally {
			foreach ( $createdIds as $id ) {
				$this->posts->clearCache( $id );
			}
		}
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
		if ( null === $course || null === ( $mode = $this->authorAccess->mode( $course, get_current_user_id() ) ) ) {
			return null;
		}

		$sharedRefs = $this->usage->sharedStepRefs( $course->subjectKey );
		$lessonParents = $this->usage->lessonCourseIndex( $course->subjectKey );

		$modules = array();
		foreach ( $course->modules as $module ) {
			$lessons = array();
			foreach ( $module->lessonIds as $lessonId ) {
				$lesson = $this->lessons->get( $lessonId );
				if ( null !== $lesson ) {
					$lessons[] = $this->lessonNode( $lesson, $sharedRefs ) + array(
						'can_edit' => $mode->canEdit() && $this->materialAccess->lessonAccess( $lessonId, get_current_user_id(), true, $lessonParents[ $lessonId ] ?? array() ),
					);
				}
			}

			$modules[] = array(
				'id'          => $module->id,
				'title'       => $module->title,
				'description' => $module->description,
				'supplementary' => $module->supplementary,
				'section_id' => $module->sectionId,
				'lessons'     => $lessons,
			);
		}

		$author      = get_user_by( 'id', $course->authorId );
		$author_name = $author instanceof \WP_User ? $author->display_name : '';

		return array(
			'id'                    => $course->id,
			'online_source_id'      => $this->courses->onlineSource( $course->id ),
			'title'                 => $course->title,
			'subject_key'           => $course->subjectKey,
			'status'                => $course->status,
			'self_paced_enabled'    => $course->selfPacedEnabled,
			'audience_subject_keys' => $course->audienceSubjectKeys,
			'service_group_id'      => $mode->canEdit() ? $course->serviceGroupId : 0,
			'meta_revision'        => SelfPacedCourseService::settingsRevision( $course ),
			'access_mode'           => $mode->value,
			'can_edit_access'       => $mode->canEdit() && $this->selfPaced->canEditAccess( $course, get_current_user_id() ),
			'author_id'             => $course->authorId,
			'author_name'           => $author_name,
			'thumbnail'             => get_the_post_thumbnail_url( $course->id, 'medium' ) ?: '',
			'thumbnail_id'          => (int) get_post_thumbnail_id( $course->id ), // аватар курса: 0 — не задан
			'modules'               => $modules,
			'sections'              => $course->sections,
			'structure_revision'    => $course->structureRevision(),
			// Эпик 15 (follow-up П6): курс уже ведётся открытой группой, но содержит
			// контент без автопроверки — предупреждение автору (новые уроки в открытую
			// группу не дозальются, syncCourseLessons такую группу пропускает).
			'open_warning'          => $mode->canEdit() ? $this->openGroupWarning( $course ) : null,
		);
	}

	/** @return string|null Текст предупреждения или null, если всё в порядке. */
	private function openGroupWarning( CourseDTO $course ): ?string {
		if ( $this->courses->onlineSource( $course->id ) > 0 ) {
			$problems = $this->selfPacedGuard->onlineProblems( $course );
			return $problems ? 'Для выпуска онлайн-программы устраните: ' . implode( '; ', $problems ) : null;
		}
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
	public function saveStructure( int $courseId, array $rawModules, ?array $sections = null, ?string $expectedRevision = null, ?string &$savedRevision = null ): bool {
		$course = $this->courses->get( $courseId );
		if ( null === $course ) {
			return false;
		}

		$this->requireEdit( $course );
		$this->assertStructureRevision( $course, $expectedRevision );
		$sections ??= $course->sections;
		$sectionIds = array_column( $sections, 'id' );
		$previous = array_column( $course->modules, null, 'id' );
		$modules = array();
		foreach ( $rawModules as $raw ) {
			if ( ! is_array( $raw ) ) {
				continue;
			}
			$id = (string) ( $raw['id'] ?? '' ) ?: $this->generateId( 'm' );
			$section = (string) ( $raw['section_id'] ?? ( $previous[ $id ]->sectionId ?? '' ) );
			if ( ! in_array( $section, $sectionIds, true ) || ! empty( $raw['supplementary'] ) ) {
				$section = '';
			}
			$modules[] = ModuleDTO::fromArray(
				array(
					'id'          => $id,
					'section_id'  => $section,
					'title'       => (string) ( $raw['title'] ?? '' ),
					'description' => (string) ( $raw['description'] ?? '' ),
					'supplementary' => ! empty( $raw['supplementary'] ),
					'lesson_ids'  => $this->validateLessonIds( $course->subjectKey, (array) ( $raw['lesson_ids'] ?? array() ) ),
				)
			);
		}

		$savedRevision = $this->persistModules( $course, $modules, $sections );
		return null !== $savedRevision;
	}

	/** Recheck the read snapshot under the same row lock as course settings. */
	private function persistModules( CourseDTO $snapshot, array $modules, ?array $sections = null ): ?string {
		$id = $snapshot->id;
		try {
			return $this->groups->withCourseTransaction( $id, function () use ( $id, $snapshot, $modules, $sections ): ?string {
				$this->posts->clearCache( $id );
				$current = $this->courses->get( $id );
				if ( null === $current ) {
					return null;
				}
				$this->requireEdit( $current );
				$this->assertStructureRevision( $current, $snapshot->structureRevision() );
				foreach ( $modules as $module ) {
					foreach ( array_diff( $module->lessonIds, $current->lessonIds() ) as $lessonId ) {
						if ( ! $this->materialAccess->canLinkMaterial( $lessonId, $id, get_current_user_id() ) ) {
							throw new \InvalidArgumentException( 'Урок недоступен для добавления. Создайте копию через импорт.' );
						}
					}
				}
				return $this->saveModulesLocked( $current, $modules, $sections );
			} );
		} finally {
			$this->posts->clearCache( $id );
		}
	}

	private function saveModulesLocked( CourseDTO $current, array $modules, ?array $sections = null ): string {
		$candidate = $this->withModules( $current, $modules, $sections );
		if ( ! $this->courses->saveStructure( $current->id, $candidate ) ) {
			throw new \RuntimeException( 'Не удалось сохранить структуру курса.' );
		}
		return $candidate->structureRevision();
	}

	public function structureRevision( int $courseId ): ?string {
		return $this->courses->get( $courseId )?->structureRevision();
	}

	private function assertStructureRevision( CourseDTO $course, ?string $expected ): void {
		if ( null !== $expected && ! hash_equals( $course->structureRevision(), $expected ) ) {
			throw new \InvalidArgumentException( 'Структура курса изменилась в другой вкладке. Обновите курс.' );
		}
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
	public function createLessonInModule( int $courseId, string $moduleId, string $title, int $afterLessonId = 0, ?string $expectedRevision = null ): ?array {
		$course = $this->courses->get( $courseId );
		if ( null === $course ) {
			return null;
		}

		$this->requireEdit( $course );
		$this->assertStructureRevision( $course, $expectedRevision );
		if ( ! in_array( $moduleId, array_column( $course->modules, 'id' ), true ) ) {
			return null;
		}
		$lessonId = 0;
		try {
			return $this->groups->withCourseTransaction( $courseId, function () use ( $course, $moduleId, $title, $afterLessonId, &$lessonId ): ?array {
				$current = $this->courses->get( $course->id, true );
				if ( null === $current ) {
					return null;
				}
				$this->requireEdit( $current );
				$this->assertStructureRevision( $current, $course->structureRevision() );
				$lessonId = $this->createLessonDraft( $current->subjectKey, $title );
				if ( $lessonId <= 0 ) {
					return null;
				}
				$modules = $this->insertLessonIds( $current, $moduleId, array( $lessonId ), $afterLessonId );
				$revision = $this->saveModulesLocked( $current, $modules );
				$created = $this->lessons->get( $lessonId );
				if ( null === $created ) {
					throw new \RuntimeException( 'Не удалось загрузить созданный урок.' );
				}
				return $this->lessonNode( $created ) + array( 'structure_revision' => $revision );
			} );
		} finally {
			$this->posts->clearCache( $courseId );
			if ( $lessonId > 0 ) {
				$this->posts->clearCache( $lessonId );
			}
		}
	}

	/** Create an editable draft without adding it to a shared course or group. */
	public function createDetachedLesson( string $subjectKey, string $title ): ?array {
		$lessonId = $this->createLessonDraft( $subjectKey, $title );
		$lesson = $lessonId > 0 ? $this->lessons->get( $lessonId ) : null;
		return $lesson ? $this->lessonNode( $lesson ) : null;
	}

	private function createLessonDraft( string $subjectKey, string $title ): int {
		if ( ! TeacherSubjectsService::allowsSubject( get_current_user_id(), $subjectKey ) ) {
			return 0;
		}
		$lessonDto = LessonDTO::fromArray(
			array(
				'subject_key' => $subjectKey,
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

		return $this->lessons->create( $subjectKey, $lessonDto );
	}

	private function insertLessonIds( CourseDTO $course, string $moduleId, array $newIds, int $afterLessonId ): array {
		$modules = array();
		foreach ( $course->modules as $module ) {
			$lessonIds = $module->lessonIds;
			if ( $module->id === $moduleId ) {
				$pos = $afterLessonId > 0 ? array_search( $afterLessonId, $lessonIds, true ) : false;
				array_splice( $lessonIds, false === $pos ? count( $lessonIds ) : $pos + 1, 0, $newIds );
			}
			$modules[] = $module->withLessonIds( $lessonIds );
		}
		return $modules;
	}

	/** Append the same authored draft on retry, never create a second lesson. */
	public function attachDraftLesson( int $courseId, string $moduleId, int $lessonId, int $actor ): void {
		$course = $this->courses->get( $courseId );
		$lesson = $this->lessons->get( $lessonId );
		if ( ! $course || ! $lesson || $lesson->subjectKey !== $course->subjectKey || $lesson->authorId !== $actor || 'draft' !== $lesson->status ) {
			throw new \InvalidArgumentException( 'Черновик недоступен.' );
		}
		$this->requireEdit( $course, $actor );
		$modules = array();
		$found = false;
		foreach ( $course->modules as $module ) {
			if ( in_array( $lessonId, $module->lessonIds, true ) ) {
				if ( $module->id !== $moduleId ) {
					throw new \InvalidArgumentException( 'Урок уже находится в другом модуле.' );
				}
				return;
			}
			if ( $module->id === $moduleId ) {
				$found = true;
				$module = $module->withLessonIds( array_merge( $module->lessonIds, array( $lessonId ) ) );
			}
			$modules[] = $module;
		}
		if ( ! $found || null === $this->persistModules( $course, $modules ) ) {
			throw new \InvalidArgumentException( 'Модуль или структура курса изменились. Черновик сохранён, повторите операцию.' );
		}
	}

	/** Use the same step node and shared-reference rules as in the main editor. */
	public function detachedLessonNode( int $lessonId ): ?array {
		$lesson = $this->lessons->get( $lessonId );
		return $lesson ? $this->lessonNode( $lesson, $this->usage->sharedStepRefs( $lesson->subjectKey ) ) : null;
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
	public function importLessonsFromSubject( int $courseId, string $moduleId, array $sourceLessonIds, int $afterLessonId = 0, bool $force = false, ?string $expectedRevision = null ): ?array {
		$course = $this->courses->get( $courseId );
		if ( null === $course || ! in_array( $moduleId, array_map( static fn( ModuleDTO $module ): string => $module->id, $course->modules ), true ) ) {
			return null;
		}

		$this->requireEdit( $course );
		$this->assertStructureRevision( $course, $expectedRevision );
		$createdIds = array();
		$fileOps = array();
		try {
			return $this->groups->withCourseTransaction( $courseId, function () use ( $course, $moduleId, $sourceLessonIds, $afterLessonId, $force, &$createdIds, &$fileOps ): ?array {
				$current = $this->courses->get( $course->id, true );
				if ( null === $current ) {
					return null;
				}
				$this->requireEdit( $current );
				$this->assertStructureRevision( $current, $course->structureRevision() );
				return $this->importLessonsLocked( $current, $moduleId, $sourceLessonIds, $afterLessonId, $force, $createdIds, $fileOps );
			} );
		} catch ( \Throwable $error ) {
			$this->cloneService->rollbackImportedFiles( $fileOps );
			throw $error;
		} finally {
			$this->posts->clearCache( $courseId );
			foreach ( $createdIds as $id ) {
				$this->posts->clearCache( $id );
			}
		}
	}

	private function importLessonsLocked( CourseDTO $course, string $moduleId, array $sourceLessonIds, int $afterLessonId, bool $force, array &$createdIds, array &$fileOps ): ?array {
		$sources = $this->importableLessons( $sourceLessonIds );
		if ( array() === $sources || array_diff( array_unique( array_map( 'intval', $sourceLessonIds ) ), array_keys( $sources ) ) ) {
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

		$imported = $this->cloneService->importLessons( $ids, $course->subjectKey, $createdIds, $fileOps );
		$newIds   = array_values( $imported['lessons'] );
		if ( array_diff( $ids, array_keys( $imported['lessons'] ) ) ) {
			throw new \InvalidArgumentException( 'Не удалось импортировать все выбранные уроки. Изменения не сохранены.' );
		}

		$modules = $this->insertLessonIds( $course, $moduleId, $newIds, $afterLessonId );
		$revision = $this->saveModulesLocked( $course, $modules );

		$nodes = array();
		$sharedRefs = $this->usage->sharedStepRefs( $course->subjectKey );
		foreach ( $newIds as $newId ) {
			$created = $this->lessons->get( $newId );
			if ( null === $created ) {
				throw new \RuntimeException( 'Не удалось загрузить импортированный урок.' );
			}
			$nodes[] = $this->lessonNode( $created, $sharedRefs );
		}

		return array(
			'status'      => 'imported',
			'structure_revision' => $revision,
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
			if ( ! $post instanceof \WP_Post || ! PostTypeResolver::isLessonPostType( $post->post_type ) || in_array( $post->post_status, array( 'trash', 'auto-draft' ), true ) ) {
				continue;
			}
			if ( '' !== (string) $this->posts->getMeta( $id, PostMetaName::ForkedForGroup->value )
				|| ! $this->materialAccess->canReadLesson( $id, get_current_user_id() ) ) {
				continue;
			}
			$result[ $id ] = $post->post_title;
		}

		return $result;
	}

	/** Только доступные для импорта уроки; групповые копии и удалённые уроки не показываем. */
	public function previewLesson( int $lessonId ): ?array {
		if ( array() === $this->importableLessons( array( $lessonId ) ) ) {
			return null;
		}
		$lesson = $this->lessons->get( $lessonId );
		if ( null === $lesson ) {
			return null;
		}
		$node = $this->lessonNode( $lesson );
		foreach ( $node['steps'] as &$step ) {
			$text = match ( $step['type'] ) {
				'text' => $step['payload']['content'] ?? '',
				'video' => $step['payload']['description'] ?? '',
				default => '',
			};
			$step['excerpt'] = trim( html_entity_decode( wp_strip_all_tags( (string) $text ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
			unset( $step['payload'] );
		}
		unset( $step );
		return $node;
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
		if ( null === $post || ! PostTypeResolver::isLessonPostType( $post->post_type ) || ! $this->materialAccess->canEditLesson( $lessonId, get_current_user_id() ) ) {
			return false;
		}

		$status = $published ? 'publish' : 'draft';
		return $this->posts->update( $lessonId, array( 'post_title' => '' !== $title ? $title : 'Без названия', 'post_status' => $status ) )
			&& $status === $this->posts->get( $lessonId )?->post_status;
	}

	/**
	 * @param int    $courseId
	 * @param string $title
	 * @param bool   $published
	 *
	 * @return bool
	 */
	public function updateCourseMeta( int $courseId, ?string $title, ?string $status, int $authorId = 0, ?int $thumbnailId = null, ?bool $selfPacedEnabled = null, ?array $audienceSubjectKeys = null, ?string $expectedRevision = null ): bool {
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
				$current = $this->courses->get( $courseId, true );
				if ( null === $current ) {
					return false;
				}
				$mode = $this->requireEdit( $current );
				if ( $authorId > 0 && $authorId !== $current->authorId && CourseAuthorAccess::Owner !== $mode ) {
					throw new \InvalidArgumentException( 'Только автор может изменить владельца курса.' );
				}


				if ( null !== $safe_status && 'draft' !== $safe_status && $this->courses->onlineSource( $courseId ) > 0 ) {
					throw new \InvalidArgumentException( 'Для онлайн-программы нужен отдельный выпуск.' );
				}

				if ( 'publish' === $safe_status ) {
					foreach ( $current->lessonIds() as $lessonId ) {
						$lesson = $this->posts->get( $lessonId );
						if ( $lesson && 'publish' !== $lesson->post_status && ! $this->materialAccess->canEditLesson( $lessonId, get_current_user_id() ) ) {
							throw new \InvalidArgumentException( 'У вас нет права публиковать общий урок.' );
						}
					}
				}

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
			},
			$expectedRevision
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
			'steps_revision' => $lesson->stepsRevision(),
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
	private function withModules( CourseDTO $course, array $modules, ?array $sections = null ): CourseDTO {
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
			sections: $sections ?? $course->sections,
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
