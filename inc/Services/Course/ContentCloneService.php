<?php

declare( strict_types=1 );

namespace Inc\Services\Course;

use Inc\DTO\Course\CourseDTO;
use Inc\DTO\Course\LessonDTO;
use Inc\DTO\Course\ModuleDTO;
use Inc\DTO\Course\StepDTO;
use Inc\DTO\Course\WorkDTO;
use Inc\Enums\Course\StepType;
use Inc\Enums\Wp\PostMetaName;
use Inc\Managers\Assessment\AssessmentManager;
use Inc\Managers\Course\CourseManager;
use Inc\Managers\Course\LessonManager;
use Inc\Managers\Wp\PostManager;
use Inc\Managers\Wp\TermManager;
use Inc\Managers\Course\WorkManager;
use Inc\Repositories\WPDBRepositories\GroupLessonRepository;
use Inc\Repositories\WPDBRepositories\GroupsRepository;
use Inc\Enums\Course\CourseAuthorAccess;
use Inc\Repositories\OptionsRepositories\SubjectRepository;
use Inc\Services\Subject\PostTypeResolver;
use Inc\Services\Task\TaskFileCopyService;
use Inc\Services\Template\TemplateResolver;

/**
 * Class ContentCloneService
 *
 * Клонирование / форк банков контента (T1.5.11):
 * - cloneLesson / cloneWork / cloneAssessment — независимая копия в том же банке
 * - cloneCourse(shallow|deep) — защищённое копирование курса и вложенных материалов
 * - forkLessonForGroup — групповой форк урока (meta forked_from + forked_for_group)
 * - forkModuleForGroup / forkCourseForGroup — массовый форк
 * - deleteForksForGroup — чистка форков при удалении группы
 *
 * @package Inc\Services\Course
 */
class ContentCloneService {

	public function __construct(
		private readonly PostManager           $posts,
		private readonly LessonManager         $lessons,
		private readonly WorkManager           $works,
		private readonly CourseManager         $courses,
		private readonly AssessmentManager     $assessments,
		private readonly GroupLessonRepository $groupLessons,
		private readonly SubjectRepository     $subjects,
		private readonly TermManager $terms,
		private readonly TaskFileCopyService $fileCopies,
		private readonly GroupsRepository $groups,
		private readonly CourseMaterialAccessService $materialAccess,
		private readonly CourseAuthorAccessService $authorAccess,
		private readonly TemplateResolver $templates,
	) {}

	/**
	 * Legacy bank actions must create independent content just like the SPA import.
	 * The transaction locks the source post; rollback removes all new posts and files.
	 */
	public function duplicateBankMaterial( string $kind, int $sourceId, string $targetSubject = '', string $mode = 'deep' ): int {
		$actor = get_current_user_id();
		$createdIds = array();
		$fileOps = array();
		try {
			return $this->groups->withCourseTransaction( $sourceId, function () use ( $kind, $sourceId, $targetSubject, $mode, $actor, &$createdIds, &$fileOps ): int {
				$this->posts->clearCache( $sourceId );
				if ( 'course' === $kind ) {
					$course = $this->courses->get( $sourceId, true );
					$access = $course ? $this->authorAccess->mode( $course, $actor ) : null;
					if ( null === $access ) {
						throw new \InvalidArgumentException( 'Курс недоступен для копирования.' );
					}
					$ids = array_values( array_unique( $course->lessonIds() ) );
					$modules = $course->modules;
				foreach ( $ids as $id ) {
					$this->assertBankLesson( $id );
				}
					if ( 'shallow' === $mode ) {
						if ( CourseAuthorAccess::Owner !== $access ) {
							throw new \InvalidArgumentException( 'Для чужого курса выберите копирование с уроками.' );
						}
						foreach ( $ids as $id ) {
							if ( ! $this->materialAccess->canShareLesson( $id, $actor ) ) {
								throw new \InvalidArgumentException( 'В курсе есть чужие уроки. Выберите копирование с уроками.' );
							}
						}
					} else {
						foreach ( $ids as $id ) {
							if ( ! $this->materialAccess->canReadLesson( $id, $actor ) ) {
								throw new \InvalidArgumentException( 'Один из уроков недоступен.' );
							}
						}
						$map = $this->importLessons( $ids, $course->subjectKey, $createdIds, $fileOps )['lessons'];
						if ( array_diff( $ids, array_keys( $map ) ) ) {
							throw new \RuntimeException( 'Не удалось скопировать все уроки.' );
						}
						$modules = array_map( static fn( ModuleDTO $module ): ModuleDTO => $module->withLessonIds( array_map( static fn( int $id ): int => $map[ $id ], $module->lessonIds ) ), $modules );
					}
					$copy = $this->createCourseCopy( $course, $modules );
				} else {
					if ( ! $this->materialAccess->canReadMaterial( $sourceId, $actor ) ) {
						throw new \InvalidArgumentException( 'Материал недоступен для копирования.' );
					}
					$source = match ( $kind ) {
						'lesson' => $this->lessons->get( $sourceId ),
						'work' => $this->works->get( $sourceId ),
						'assessment' => $this->assessments->get( $sourceId ),
						default => null,
					};
					if ( null === $source ) {
						throw new \InvalidArgumentException( 'Материал не найден.' );
					}
					$subject = $source->subjectKey;
					if ( 'work' === $kind && '' !== $targetSubject ) {
						$target = $this->subjects->getByKey( $targetSubject );
						if ( null === $target || $target->archived || ! TeacherSubjectsService::allowsSubject( $actor, $targetSubject ) ) {
							throw new \InvalidArgumentException( 'Предмет недоступен.' );
						}
						$subject = $targetSubject;
					}
					if ( 'lesson' === $kind ) {
					$this->assertBankLesson( $sourceId );
						$copy = $this->importLessons( array( $sourceId ), $subject, $createdIds, $fileOps, ' (копия)' )['lessons'][ $sourceId ] ?? 0;
					} else {
						$copy = 'work' === $kind ? $this->cloneWork( $sourceId, $subject ) : $this->cloneAssessment( $sourceId, $subject );
						if ( $copy > 0 ) {
							$createdIds[] = $copy;
							$taskMap = array();
							$this->isolateCopiedTasks( $copy, 'work' === $kind ? 'item_ids' : 'task_ids', $subject, $taskMap, $createdIds, $fileOps );
						}
					}
				}
				if ( $copy <= 0 ) {
					throw new \RuntimeException( 'Не удалось создать копию.' );
				}
				$createdIds[] = $copy;
				return $copy;
			} );
		} catch ( \Throwable $error ) {
			$this->rollbackImportedFiles( $fileOps );
			throw $error;
		} finally {
			foreach ( array_unique( $createdIds ) as $id ) {
				$this->posts->clearCache( $id );
			}
		}
	}

	/**
	 * Клон урока: новый пост + копия steps[]. Шаги-ссылки (work/assessment/task) остаются ссылками.
	 *
	 * @return int ID нового урока или 0 при ошибке.
	 */
	public function cloneLesson( int $lessonId ): int {
		$lesson = $this->lessons->get( $lessonId );
		if ( null === $lesson ) {
			return 0;
		}

		return $this->lessons->create(
			$lesson->subjectKey,
			new LessonDTO(
				id        : 0,
				subjectKey: $lesson->subjectKey,
				topic     : $lesson->topic . ' (копия)',
				steps     : $lesson->steps,
				authorId  : get_current_user_id(),
				status    : 'draft',
			)
		);
	}

	/** Клонирование работы из банка в действующий предмет. */
	public function cloneWorkForSubject( int $workId, string $subject ): int {
		$target = $this->subjects->getByKey( $subject );
		return null !== $target && ! $target->archived ? $this->cloneWork( $workId, $subject ) : 0;
	}

	/**
	 * Клон работы: новый пост + копия item_ids[].
	 *
	 * @param string $toSubject    Предмет копии; пусто — тот же предмет.
	 * @param string $titleSuffix  Что дописать к названию (при импорте название остаётся прежним).
	 *
	 * @return int ID новой работы или 0 при ошибке.
	 */
	public function cloneWork( int $workId, string $toSubject = '', string $titleSuffix = ' (копия)' ): int {
		$work = $this->works->get( $workId );
		if ( null === $work ) {
			return 0;
		}

		$subject = '' !== $toSubject ? $toSubject : $work->subjectKey;

		$newId = $this->works->create(
			$subject,
			new WorkDTO(
				id          : 0,
				subjectKey  : $subject,
				title       : $work->title . $titleSuffix,
				instructions: $work->instructions,
				workType    : $work->workType,
				itemIds     : $work->itemIds,
				authorId    : get_current_user_id(),
				status      : 'draft',
				maxAttempts : $work->maxAttempts,
				taskPoints  : $work->taskPoints,
			)
		);

		// Префикс названий задач («1.12. ДЗ») живёт в мете работы вне WorkDTO — переносим вручную.
		$sourceMeta = $this->posts->getMeta( $workId, PostMetaName::Meta->value );
		$prefix     = is_array( $sourceMeta ) ? (string) ( $sourceMeta['task_number_prefix'] ?? '' ) : '';
		if ( $newId > 0 && '' !== $prefix ) {
			$meta                       = $this->posts->getMeta( $newId, PostMetaName::Meta->value );
			$meta                       = is_array( $meta ) ? $meta : array();
			$meta['task_number_prefix'] = $prefix;
			$this->posts->updateMeta( $newId, PostMetaName::Meta->value, $meta );
		}

		return $newId;
	}

	/**
	 * Клон контрольной: новый пост + копия task_ids[] и настроек.
	 *
	 * @param string $toSubject   Предмет копии; пусто — тот же предмет.
	 * @param string $titleSuffix Что дописать к названию (при импорте название остаётся прежним).
	 *
	 * @return int ID новой контрольной или 0 при ошибке.
	 */
	public function cloneAssessment( int $assessmentId, string $toSubject = '', string $titleSuffix = ' (копия)' ): int {
		$assessment = $this->assessments->get( $assessmentId );
		if ( null === $assessment ) {
			return 0;
		}

		$newId = $this->posts->insert( array(
			'post_title'  => $assessment->title . $titleSuffix,
			'post_type'   => PostTypeResolver::assessments( '' !== $toSubject ? $toSubject : $assessment->subjectKey ),
			'post_status' => 'draft',
			'post_author' => get_current_user_id(),
		) );

		if ( $newId > 0 ) {
			$this->posts->updateMeta( $newId, PostMetaName::Meta->value, array(
				'kind'               => $assessment->kind->value,
				'task_ids'           => $assessment->taskIds,
				'time_limit_minutes' => $assessment->timeLimit,
				'max_attempts'       => $assessment->attemptsAllowed,
				'pass_score'         => $assessment->passScore,
				'scoring_policy'     => $assessment->scoringPolicy->value,
				'task_points'        => $assessment->taskPoints,
				'score_map'          => $assessment->scoreMap,
				'task_numbers'       => $assessment->taskNumbers,
				'intro_html'         => $assessment->introHtml,
				'hide_intro'         => $assessment->hideIntro,
				'task_slots'         => $this->assessments->slotLayout( $assessmentId ),
			) );
		}

		return $newId;
	}

	/**
	 * Импорт уроков из другого предмета: независимые копии урока, его работ и контрольных в
	 * целевом предмете. Правка копии не задевает исходный курс, поэтому работы и контрольные
	 * копируются вместе с приватными копиями заданий. Работа или контрольная,
	 * стоящая в нескольких импортируемых уроках, копируется один раз — уроки продолжают её делить.
	 * Названия сохраняются, копии — черновики.
	 *
	 * @param int[]  $lessonIds Исходные уроки (любые предметы)
	 * @param string $toSubject Предмет, куда копируем
	 *
	 * @param int[] $createdIds ID новых постов для очистки кеша после коммита/отката вызывающего.
	 * @return array{lessons: array<int,int>, works: int, assessments: int} lessons: исходный ID → ID копии
	 */
	public function importLessons( array $lessonIds, string $toSubject, array &$createdIds = array(), array &$fileOps = array(), string $titleSuffix = '' ): array {
		$actor = get_current_user_id();
		if ( ! TeacherSubjectsService::allowsSubject( $actor, $toSubject ) ) {
			throw new \InvalidArgumentException( 'Предмет назначения недоступен.' );
		}
		$result    = array( 'lessons' => array(), 'works' => 0, 'assessments' => 0 );
		$workMap   = array();
		$asmMap    = array();
		$taskMap   = array();

		foreach ( $lessonIds as $lessonId ) {
			$lesson = $this->lessons->get( (int) $lessonId );
			if ( null === $lesson ) {
				continue;
			}
			if ( ! TeacherSubjectsService::allowsSubject( $actor, $lesson->subjectKey ) ) {
				throw new \InvalidArgumentException( 'Предмет исходного урока недоступен.' );
			}

			$steps = array();
			foreach ( $lesson->steps as $step ) {
				$ref = (int) ( $step->payload['ref'] ?? 0 );
				if ( $ref > 0 && $step->type->isRef() && TeacherSubjectsService::enforcementEnabled() ) {
					$post = $this->posts->get( $ref );
					if ( ! $post || ! TeacherSubjectsService::allowsPost( $actor, $post ) ) {
						throw new \InvalidArgumentException( 'В уроке есть материал недоступного предмета.' );
					}
				}
				if ( StepType::Work === $step->type && $ref > 0 ) {
					if ( ! isset( $workMap[ $ref ] ) ) {
						$workMap[ $ref ] = $this->cloneWork( $ref, $toSubject, '' );
						if ( $workMap[ $ref ] > 0 ) {
							$createdIds[] = $workMap[ $ref ];
							$this->isolateCopiedTasks( $workMap[ $ref ], 'item_ids', $toSubject, $taskMap, $createdIds, $fileOps );
						}
					}
					if ( $workMap[ $ref ] <= 0 ) {
						continue 2;
					}
					$step                = $this->withRef( $step, $workMap[ $ref ] );
				} elseif ( StepType::Assessment === $step->type && $ref > 0 ) {
					if ( ! isset( $asmMap[ $ref ] ) ) {
						$asmMap[ $ref ] = $this->cloneAssessment( $ref, $toSubject, '' );
						if ( $asmMap[ $ref ] > 0 ) {
							$createdIds[] = $asmMap[ $ref ];
							$this->isolateCopiedTasks( $asmMap[ $ref ], 'task_ids', $toSubject, $taskMap, $createdIds, $fileOps );
						}
					}
					if ( $asmMap[ $ref ] <= 0 ) {
						continue 2;
					}
					$step             = $this->withRef( $step, $asmMap[ $ref ] );
				}
				$steps[] = $step;
			}

			$newId = $this->lessons->create(
				$toSubject,
				new LessonDTO(
					id        : 0,
					subjectKey: $toSubject,
					topic     : $lesson->topic . $titleSuffix,
					steps     : $steps,
					authorId  : get_current_user_id(),
					status    : 'draft',
				)
			);
			if ( $newId <= 0 ) {
				continue;
			}

			$createdIds[] = $newId;
			$this->posts->updateMeta( $newId, PostMetaName::ImportedFrom->value, (int) $lessonId );
			if ( (int) $this->posts->getMeta( $newId, PostMetaName::ImportedFrom->value ) !== (int) $lessonId ) {
				throw new \RuntimeException( 'Не удалось сохранить источник импортированного урока.' );
			}
			$result['lessons'][ (int) $lessonId ] = $newId;
		}

		$result['works']       = count( array_filter( $workMap ) );
		$result['assessments'] = count( array_filter( $asmMap ) );

		return $result;
	}

	/** The database transaction has rolled back; remove only files created by this import. */
	public function rollbackImportedFiles( array $ops ): void {
		$this->fileCopies->rollbackFiles( $ops );
	}

	/** Replace all original task references in an already-created draft copy. */
	private function isolateCopiedTasks( int $copyId, string $itemsField, string $subject, array &$map, array &$createdIds, array &$fileOps ): void {
		$meta = $this->posts->getMeta( $copyId, PostMetaName::Meta->value );
		if ( ! is_array( $meta ) ) {
			throw new \RuntimeException( 'Не удалось прочитать параметры копии работы.' );
		}
		$ids = array_map( 'intval', (array) ( $meta[ $itemsField ] ?? array() ) );
		foreach ( $ids as $id ) {
			$this->copyPrivateTask( $id, $subject, $map, $createdIds, $fileOps );
		}
		$meta[ $itemsField ] = array_map( static fn( int $id ): int => $map[ $id ], $ids );
		foreach ( array( 'task_points', 'task_numbers' ) as $field ) {
			if ( ! is_array( $meta[ $field ] ?? null ) ) {
				continue;
			}
			$remapped = array();
			foreach ( $meta[ $field ] as $id => $value ) {
				if ( isset( $map[ (int) $id ] ) ) {
					$remapped[ $map[ (int) $id ] ] = $value;
				}
			}
			$meta[ $field ] = $remapped;
		}
		if ( is_array( $meta['task_slots'] ?? null ) ) {
			$meta['task_slots'] = array_map( static fn( $id ): int => $map[ (int) $id ] ?? 0, $meta['task_slots'] );
		}
		$this->posts->updateMeta( $copyId, PostMetaName::Meta->value, $meta );
		if ( $this->posts->getMeta( $copyId, PostMetaName::Meta->value ) !== $meta ) {
			throw new \RuntimeException( 'Не удалось сохранить независимый состав работы.' );
		}
	}

	/**
	 * Keep one new private post per original task within this import only.
	 * Copy parent/child IDs together, never a reference to the original bundle.
	 */
	private function copyPrivateTask( int $id, string $subject, array &$map, array &$createdIds, array &$fileOps ): int {
		if ( isset( $map[ $id ] ) ) {
			return $map[ $id ];
		}
		$post = $this->posts->get( $id );
		if ( ! $post || ( ! PostTypeResolver::isTaskPostType( $post->post_type ) && ! PostTypeResolver::isProblemPostType( $post->post_type ) )
			|| in_array( $post->post_status, array( 'trash', 'auto-draft' ), true ) || ! TeacherSubjectsService::allowsPost( get_current_user_id(), $post ) ) {
			throw new \InvalidArgumentException( 'Задание #' . $id . ' недоступно для копирования.' );
		}
		$copy = $this->posts->insert( array(
			'post_type' => PostTypeResolver::problems(),
			'post_title' => wp_slash( $post->post_title ),
			'post_content' => wp_slash( $post->post_content ),
			'post_status' => 'draft',
			'post_author' => get_current_user_id(),
		) );
		if ( $copy <= 0 ) {
			throw new \RuntimeException( 'Не удалось создать копию задания.' );
		}
		$createdIds[] = $copy;
		$map[ $id ] = $copy;
		$number = (string) $this->posts->getMeta( $id, PostMetaName::BankTaskNumber->value );
		if ( PostTypeResolver::isTaskPostType( $post->post_type ) ) {
			$sourceSubject = PostTypeResolver::subjectFromTaskPostType( $post->post_type );
			$term = $this->terms->getPostTerms( $id, PostTypeResolver::getTaskTaxonomy( $sourceSubject ) )[0] ?? null;
			$number = $term ? (string) $term->name : $number;
		}
		$meta = array(
			// Private problem copies have no source task-number taxonomy. Preserve the effective checker template.
			PostMetaName::TemplateType->value => $this->templates->resolveId( $post ),
			PostMetaName::Meta->value => $this->fileCopies->copyMeta( $this->posts->taskMeta( $id ), $subject, $copy, $createdIds, $fileOps ),
			PostMetaName::BankTaskSubject->value => $subject,
			PostMetaName::BankTaskNumber->value => $number,
			PostMetaName::ForkedFrom->value => $id,
		);
		$parentId = (int) $this->posts->getMeta( $id, PostMetaName::TaskBundleParentId->value );
		if ( $parentId > 0 ) {
			$meta[ PostMetaName::TaskBundleParentId->value ] = $this->copyPrivateTask( $parentId, $subject, $map, $createdIds, $fileOps );
		}
		$children = $this->posts->getMeta( $id, PostMetaName::TaskBundleChildIds->value );
		if ( is_array( $children ) && $children ) {
			$meta[ PostMetaName::TaskBundleChildIds->value ] = array();
			foreach ( $children as $childId ) {
				$meta[ PostMetaName::TaskBundleChildIds->value ][] = $this->copyPrivateTask( (int) $childId, $subject, $map, $createdIds, $fileOps );
			}
		}
		foreach ( $meta as $key => $value ) {
			$this->posts->updateMeta( $copy, $key, $value );
			if ( $this->posts->getMeta( $copy, $key ) !== $value ) {
				// WordPress stores scalar post meta as strings.
				if ( is_array( $value ) || (string) $this->posts->getMeta( $copy, $key ) !== (string) $value ) {
					throw new \RuntimeException( 'Не удалось сохранить данные копии задания.' );
				}
			}
		}
		return $copy;
	}

	/**
	 * Какие из исходных уроков уже импортировались в предмет: исходный ID → последняя копия.
	 *
	 * @param int[] $sourceLessonIds
	 *
	 * @return array<int, array{id: int, title: string}>
	 */
	public function importedCopies( array $sourceLessonIds, string $subject ): array {
		$wanted = array_flip( array_map( 'intval', $sourceLessonIds ) );
		$found  = array();

		$copies = $this->posts->search( PostTypeResolver::lessons( $subject ), array(
			'status' => array( 'publish', 'draft', 'pending', 'private', 'future', 'fs_archived' ),
			'limit'  => -1,
		) );
		foreach ( $copies as $copy ) {
			$source = (int) $this->posts->getMeta( $copy->ID, PostMetaName::ImportedFrom->value );
			if ( isset( $wanted[ $source ] ) ) {
				$found[ $source ] = array( 'id' => $copy->ID, 'title' => $copy->post_title );
			}
		}

		return $found;
	}

	/** Копия шага с другой ссылкой на работу или контрольную. */
	private function withRef( StepDTO $step, int $ref ): StepDTO {
		return $ref > 0 ? new StepDTO( $step->key, $step->type, array_merge( $step->payload, array( 'ref' => $ref ) ), $step->workType ) : $step;
	}

	/** Compatibility entry point; all course copies use the protected bank operation. */
	public function cloneCourse( int $courseId, string $mode = 'deep' ): int {
		return null === $this->courses->get( $courseId ) ? 0 : $this->duplicateBankMaterial( 'course', $courseId, '', $mode );
	}

	private function createCourseCopy( CourseDTO $course, array $modules ): int {
		return $this->courses->create(
			$course->subjectKey,
			new CourseDTO(
				id             : 0,
				subjectKey     : $course->subjectKey,
				title          : $course->title . ' (копия)',
				selfPacedEnabled: false,
				serviceGroupId : 0,
				audienceSubjectKeys: array_values( array_filter(
					$course->audienceSubjectKeys,
					fn ( mixed $key ): bool => is_string( $key ) && null !== $this->subjects->getByKey( $key ),
				) ),
				descriptionHtml: $course->descriptionHtml,
				modules        : $modules,
				sections       : $course->sections,
				authorId       : get_current_user_id(),
				status         : 'draft',
			)
		);
	}

	/**
	 * Групповой форк урока:
	 * — создаёт новый `{key}_lessons` с метами `forked_from` + `forked_for_group`
	 * — перецепляет `group_lessons.lesson_id` на форк
	 * — если переданная строка уже является форком для этой группы — возвращает её lessonId.
	 *
	 * @param int $groupId       ID группы.
	 * @param int $groupLessonId ID строки `group_lessons`.
	 * @return int ID форка или 0 при ошибке.
	 */
	public function forkLessonForGroup( int $groupId, int $groupLessonId ): int {
		$row = $this->groupLessons->find( $groupLessonId );
		if ( null === $row || $row->groupId !== $groupId ) {
			return 0;
		}

		// Уже является форком для этой группы — идемпотентность.
		if ( $this->isForkedForGroup( $row->lessonId, $groupId ) ) {
			return $row->lessonId;
		}

		$lesson = $this->lessons->get( $row->lessonId );
		if ( null === $lesson ) {
			return 0;
		}

		$forkId = $this->lessons->create(
			$lesson->subjectKey,
			new LessonDTO(
				id        : 0,
				subjectKey: $lesson->subjectKey,
				topic     : $lesson->topic,
				steps     : $lesson->steps,
				authorId  : get_current_user_id(),
				status    : $lesson->status,
			)
		);

		if ( $forkId <= 0 ) {
			return 0;
		}

		$this->posts->updateMeta( $forkId, PostMetaName::ForkedFrom->value, $row->lessonId );
		$this->posts->updateMeta( $forkId, PostMetaName::ForkedForGroup->value, $groupId );
		$this->groupLessons->setLessonId( $groupLessonId, $forkId );

		return $forkId;
	}

	/**
	 * Удаляет все форк-посты уроков группы — вызывается из флоу удаления
	 * группы (`GroupDeletionHandler`) ДО удаления строк `group_lessons`.
	 *
	 * @return int Количество удалённых форков.
	 */
	public function deleteForksForGroup( int $groupId ): int {
		if ( $groupId <= 0 ) {
			return 0;
		}

		$lessonIds = array();
		foreach ( $this->groupLessons->listByGroup( $groupId ) as $row ) {
			if ( ! empty( $row->lessonId ) ) {
				$lessonIds[] = (int) $row->lessonId;
			}
		}

		$forkIds = $this->forkedLessonIds( $groupId, $lessonIds );
		foreach ( $forkIds as $forkId ) {
			$this->posts->delete( $forkId );
		}

		return count( $forkIds );
	}

	/**
	 * Урок — COW-форк указанной группы? (meta `ForkedForGroup` === $groupId).
	 * Единый владелец критерия (Р2.2) — раньше повторялся дословно в 5 местах.
	 */
	public function isForkedForGroup( int $lessonId, int $groupId ): bool {
		return $groupId > 0
			&& (int) $this->posts->getMeta( $lessonId, PostMetaName::ForkedForGroup->value ) === $groupId;
	}

	private function assertBankLesson( int $lessonId ): void {
		if ( '' !== (string) $this->posts->getMeta( $lessonId, PostMetaName::ForkedForGroup->value ) ) {
			throw new \InvalidArgumentException( 'Групповой урок недоступен для копирования в банк.' );
		}
	}

	/**
	 * Из списка lesson-id возвращает те, что являются форками указанной группы.
	 * Один батч-прогрев кэша меты вместо N+1 `getMeta` по одному (Р2.2).
	 *
	 * @param int[] $lessonIds
	 * @return int[] подмножество $lessonIds — форки группы $groupId
	 */
	public function forkedLessonIds( int $groupId, array $lessonIds ): array {
		if ( $groupId <= 0 || array() === $lessonIds ) {
			return array();
		}

		$lessonIds = array_values( array_unique( array_map( 'intval', $lessonIds ) ) );
		$this->posts->primeMetaCache( $lessonIds );

		return array_values( array_filter(
			$lessonIds,
			fn ( int $id ): bool => $this->isForkedForGroup( $id, $groupId )
		) );
	}

	/**
	 * Форкает все уроки указанного модуля курса для группы.
	 *
	 * @return bool true — хотя бы один форк выполнен.
	 */
	public function forkModuleForGroup( int $groupId, int $courseId, string $moduleId ): bool {
		$course = $this->courses->get( $courseId );
		if ( null === $course ) {
			return false;
		}

		$module = null;
		foreach ( $course->modules as $m ) {
			if ( $m->id === $moduleId ) {
				$module = $m;
				break;
			}
		}

		if ( null === $module ) {
			return false;
		}

		return $this->forkLessonListForGroup( $groupId, $module->lessonIds );
	}

	/**
	 * Форкает все уроки всех модулей курса для группы.
	 *
	 * @return bool true — хотя бы один форк выполнен.
	 */
	public function forkCourseForGroup( int $groupId, int $courseId ): bool {
		$course = $this->courses->get( $courseId );
		if ( null === $course ) {
			return false;
		}

		return $this->forkLessonListForGroup( $groupId, $course->lessonIds() );
	}

	/**
	 * Для каждого lessonId из списка находит строку group_lessons и форкает урок.
	 *
	 * @param int[] $lessonIds
	 */
	private function forkLessonListForGroup( int $groupId, array $lessonIds ): bool {
		if ( empty( $lessonIds ) ) {
			return false;
		}

		$rows     = $this->groupLessons->listByGroup( $groupId );
		$byLesson = array();
		foreach ( $rows as $row ) {
			$byLesson[ $row->lessonId ] = $row->id;
		}

		$ok = false;
		foreach ( $lessonIds as $lessonId ) {
			if ( isset( $byLesson[ $lessonId ] ) ) {
				$forkId = $this->forkLessonForGroup( $groupId, $byLesson[ $lessonId ] );
				if ( $forkId > 0 ) {
					$ok = true;
				}
			}
		}

		return $ok;
	}

}
