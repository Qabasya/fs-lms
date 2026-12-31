<?php

declare( strict_types=1 );

namespace Inc\Services\Course;

use Inc\DTO\Course\ModuleDTO;
use Inc\DTO\Course\StepDTO;
use Inc\Enums\Wp\PostMetaName;
use Inc\Enums\Course\StepType;
use Inc\Managers\Course\CourseManager;
use Inc\Managers\Wp\PostManager;
use Inc\Repositories\OptionsRepositories\SubjectRepository;
use Inc\Repositories\WPDBRepositories\GroupLessonRepository;
use Inc\Repositories\WPDBRepositories\GroupsRepository;
use Inc\Services\Subject\PostTypeResolver;
use Inc\Services\Subject\ContentKindResolver;

/**
 * Class ContentUsageService
 *
 * Единый источник «кто на меня ссылается» по всем банкам контента.
 * Питает и бейдж «используется в N», и гейт удаления (ContentDeletionGuard).
 *
 * Источники ссылок (Этап 1):
 *  - задание / задача ← work.item_ids
 *  - работа  ← lesson.work_ids
 *  - урок    ← course.lesson_ids
 *  - курс    ← groups.course_id (Этап 2 — пока 0)
 *
 * @package Inc\Services\Course
 */
class ContentUsageService {
	/** Read-only snapshot for one bank request; never persists across writes or requests. */
	private ?array $bankConsumers = null;
	private array $bankReferences = array();

	public function withBankConsumerSnapshot( callable $read ): array {
		$previous = $this->bankConsumers;
		$previousReferences = $this->bankReferences;
		$this->bankConsumers = array();
		$this->bankReferences = array();
		try {
			return $read();
		} finally {
			$this->bankConsumers = $previous;
			$this->bankReferences = $previousReferences;
		}
	}

	/**
	 * Все непустые (не-trash) статусы — ссылка существует, пока существует пост.
	 *
	 * @var string[]
	 */
	private const STATUSES = array( 'publish', 'draft', 'pending', 'private', 'future', 'fs_archived' );

	public function __construct(
		private readonly PostManager             $posts,
		private readonly SubjectRepository       $subjects,
		private readonly ?GroupLessonRepository  $groupLessons = null,
		private readonly ?GroupsRepository       $groups       = null,
		private readonly ?CourseManager          $courses      = null,
		private readonly ?GroupLessonUsageGuard  $deliveryGuard = null,
	) {}

	/**
	 * Количество потребителей контента. 0 = orphan (удаляемо).
	 *
	 * @param string $type task|work|lesson|course|article
	 * @param int    $postId
	 * @return int
	 */
	public function usageCount( string $type, int $postId ): int {
		$count = count( $this->usageList( $type, $postId ) ) + $this->deliveryCount( $type, $postId );
		// Задачи контрольных также учитываются при проверке использования.
		if ( 'task' === $type || 'problem' === $type ) {
			$count += count( $this->assessmentsUsingTask( $postId ) );
		}
		return $count;
	}

	/** Количество delivery-потребителей из БД-таблиц (group_lessons, groups). */
	private function deliveryCount( string $type, int $postId ): int {
		if ( 'lesson' === $type && null !== $this->groupLessons ) {
			// D17.3: считаем только РЕАЛЬНУЮ доставку. Осиротевшие строки (урок
			// вышел из курса, КТП не заблокирована, нет вовлечённости) — не
			// использование: иначе ошибочно дублированный черновик навсегда
			// блокировал бы удаление урока. Когда course/guard доступны (боевой
			// DI) — фильтруем; иначе (упрощённые тесты) — прежний грубый счёт.
			if ( null !== $this->courses && null !== $this->deliveryGuard ) {
				return $this->realLessonDeliveryCount( $postId );
			}
			return $this->groupLessons->countUsageByLesson( $postId );
		}
		if ( 'course' === $type && null !== $this->groups ) {
			// Считаем группы, которым назначен этот курс.
			return (int) count( array_filter(
				$this->groups->findByFilters( '' ),
				fn( $g ) => isset( $g->course_id ) && (int) $g->course_id === $postId
			) );
		}
		return 0;
	}

	/**
	 * D17.3: число РЕАЛЬНЫХ строк доставки урока — исключая осиротевшие снапшоты.
	 * Строка реальна, если КТП группы заблокирована (доставка заморожена), ИЛИ за
	 * ней есть вовлечённость ученика, ИЛИ урок всё ещё входит в курс группы. Иначе
	 * это стейл-снапшот (например, ошибочно дублированный черновик, убранный из
	 * курса) — он не должен считаться использованием и блокировать удаление.
	 */
	private function realLessonDeliveryCount( int $lessonId ): int {
		$count = 0;
		foreach ( $this->groupLessons->listByLesson( $lessonId ) as $row ) {
			if ( $this->isRealLessonDelivery( $row, $lessonId ) ) {
				$count++;
			}
		}
		return $count;
	}

	/** Реальна ли строка доставки урока (не осиротевший снапшот). */
	private function isRealLessonDelivery( \Inc\DTO\Course\GroupLessonDTO $row, int $lessonId ): bool {
		$group = $this->groups?->findById( (int) $row->groupId );
		if ( null === $group ) {
			return false; // группа удалена — не использование.
		}
		if ( ! empty( $group->program_locked_at ) ) {
			return true; // заблокированная КТП — доставка заморожена.
		}
		if ( $this->deliveryGuard?->hasEngagement( (int) $row->id ) ) {
			return true; // есть данные журнала.
		}

		$courseId = (int) ( $group->course_id ?? 0 );
		if ( $courseId > 0 ) {
			$course = $this->courses?->get( $courseId );
			if ( $course && in_array( $lessonId, array_map( 'intval', $course->lessonIds() ), true ) ) {
				return true; // урок всё ещё в курсе группы.
			}
		}

		return false;
	}

	/**
	 * Список потребителей контента.
	 *
	 * @param string $type task|work|lesson|course|article
	 * @param int    $postId
	 * @return array<int, array{id: int, title: string, type: string}>
	 */
	public function usageList( string $type, int $postId ): array {
		$post = $this->posts->get( $postId );
		if ( ! $post instanceof \WP_Post ) {
			return array();
		}

		[ $consumer_cpt, $field, $is_scalar ] = $this->relationFor( $type, $post->post_type );
		if ( '' === $consumer_cpt ) {
			return array();
		}

		// Задание одного предмета может стоять в работе другого (кросс-предметный импорт
		// заданий), поэтому работы-потребители ищем по всем предметам, а не только по предмету задания.
		$cpts = 'task' === $type
			? array_map( static fn( string $key ): string => PostTypeResolver::works( $key ), $this->subjectKeysWith( PostTypeResolver::subjectFromTaskPostType( $post->post_type ) ) )
			: array( $consumer_cpt );

		$result = array();
		foreach ( $cpts as $cpt ) {
			$result = array_merge( $result, $this->referencingConsumers( $cpt, $field, $is_scalar, $postId ) );
		}

		return $result;
	}

	/**
	 * Immediate authoring parents of a material. Task IDs may be referenced
	 * across subjects, including as direct lesson steps in old courses.
	 *
	 * @return array<int,array{id:int,title:string,type:string}>
	 */
	public function materialParents( string $kind, int $postId ): array {
		if ( ! in_array( $kind, array( 'task', 'problem' ), true ) ) {
			return $this->usageList( $kind, $postId );
		}
		// A change of a bundle parent can change all its children; their
		// authoring parents must therefore participate in the same scope check.
		$parent = (int) $this->posts->getMeta( $postId, PostMetaName::TaskBundleParentId->value );
		$root = $parent > 0 ? $parent : $postId;
		$children = $this->posts->getMeta( $root, PostMetaName::TaskBundleChildIds->value );
		$related = array_unique( array_merge( array( $postId, $root ), is_array( $children ) ? array_map( 'intval', $children ) : array() ) );
		$parents = array();
		foreach ( $related as $id ) {
			$parents = array_merge( $parents, $this->directMaterialParents( $kind, $id ) );
		}
		return array_values( array_column( $parents, null, 'id' ) );
	}

	/** Exact references, without widening delivery access to sibling tasks in a bundle. */
	public function directMaterialParents( string $kind, int $id ): array {
		if ( ! in_array( $kind, array( 'task', 'problem' ), true ) ) {
			return $this->usageList( $kind, $id );
		}
		$post = $this->posts->get( $id );
		if ( ! $post ) {
			return array();
		}
		$subject = PostTypeResolver::subjectFromTaskPostType( $post->post_type );
		$parents = array_merge(
			PostTypeResolver::isProblemPostType( $post->post_type ) ? $this->problemWorkers( $id ) : $this->usageList( 'task', $id ),
			$this->assessmentsUsingTask( $id )
		);
		foreach ( $this->subjectKeysWith( $subject ) as $key ) {
			$parents = array_merge( $parents, $this->referencingConsumers( PostTypeResolver::lessons( $key ), 'steps:task', false, $id ) );
		}
		return array_values( array_column( $parents, null, 'id' ) );
	}

	/** Index course references once for a page of the lesson library. */
	public function lessonCourseIndex( string $subjectKey ): array {
		$index = array();
		foreach ( $this->consumers( PostTypeResolver::courses( $subjectKey ) ) as $post ) {
			$meta = $this->posts->getMeta( $post->ID, PostMetaName::Meta->value );
			foreach ( $this->moduleLessonIds( is_array( $meta ) ? $meta : array() ) as $id ) {
				$index[ $id ][ $post->ID ] = array(
					'id' => $post->ID,
					'title' => $post->post_title,
					'status' => $post->post_status,
				);
			}
		}
		return array_map( 'array_values', $index );
	}

	/** Full visible authoring paths, preserving every module and every parent. */
	public function bankPaths( callable $canRead, callable $canReadCourse, string $kind = 'task', ?callable $canReadLesson = null ): array {
		$paths = array( 'lesson' => array(), 'work' => array(), 'task' => array() );
		$subjects = $this->subjectKeysWith();
		$lessonCourses = array();
		$allLessonParents = array();
		foreach ( $subjects as $subject ) {
			foreach ( $this->consumers( PostTypeResolver::courses( $subject ) ) as $course ) {
				$visible = $canReadCourse( $course->ID );
				$meta = $this->posts->getMeta( $course->ID, PostMetaName::Meta->value );
				foreach ( ModuleDTO::fromList( is_array( $meta['modules'] ?? null ) ? $meta['modules'] : array() ) as $module ) {
					foreach ( $module->lessonIds as $id ) {
						$allLessonParents[ $subject ][ $id ][ $course->ID ] = array( 'id' => $course->ID );
						if ( $visible ) {
							$lessonCourses[ $id ][] = array( 'course_id' => $course->ID, 'course_title' => $course->post_title, 'module_id' => $module->id, 'module_title' => $module->title, 'subject_key' => $subject );
						}
					}
				}
			}
		}
		foreach ( $subjects as $subject ) {
			foreach ( $this->consumers( PostTypeResolver::lessons( $subject ) ) as $lesson ) {
				if ( $this->posts->getMeta( $lesson->ID, PostMetaName::ForkedForGroup->value ) || ! ( $canReadLesson ? $canReadLesson( $lesson->ID, array_values( $allLessonParents[ $subject ][ $lesson->ID ] ?? array() ) ) : $canRead( $lesson->ID ) ) ) {
					continue;
				}
				$origins = $lessonCourses[ $lesson->ID ] ?? array( array( 'subject_key' => $subject ) );
				$meta = 'lesson' === $kind ? array() : $this->posts->getMeta( $lesson->ID, PostMetaName::Meta->value );
				$meta = is_array( $meta ) ? $meta : array();
				$workRefs = array_merge( $this->stepRefs( $meta, 'work' ), $this->stepRefs( $meta, 'assessment' ) );
				$taskRefs = 'task' === $kind ? $this->stepRefs( $meta, 'task' ) : array();
				foreach ( $origins as $origin ) {
					$path = $origin + array( 'lesson_id' => $lesson->ID, 'lesson_title' => $lesson->post_title );
					$paths['lesson'][ $lesson->ID ][] = $path;
					foreach ( $workRefs as $id ) {
						$paths['work'][ $id ][] = $path;
					}
					foreach ( $taskRefs as $id ) {
						$paths['task'][ $id ][] = $path;
					}
				}
			}
		}
		if ( 'task' !== $kind ) {
			return $paths;
		}
		foreach ( $subjects as $subject ) {
			foreach ( array( PostTypeResolver::works( $subject ) => 'item_ids', PostTypeResolver::assessments( $subject ) => 'task_ids' ) as $type => $field ) {
				foreach ( $this->consumers( $type ) as $work ) {
					if ( ! $canRead( $work->ID ) ) {
						unset( $paths['work'][ $work->ID ] );
						continue;
					}
					$origins = $paths['work'][ $work->ID ] ?? array( array( 'subject_key' => $subject ) );
					$meta = $this->posts->getMeta( $work->ID, PostMetaName::Meta->value );
					foreach ( $origins as $origin ) {
						$path = $origin + array( 'work_id' => $work->ID, 'work_title' => $work->post_title );
						foreach ( (array) ( $meta[ $field ] ?? array() ) as $id ) {
							$paths['task'][ (int) $id ][] = $path;
						}
					}
				}
			}
		}
		return $paths;
	}

	/**
	 * Уроки предмета, в шагах которых стоит работа или контрольная: `"{work|assessment}:{ref}" => [lessonId, …]`.
	 * Один проход по урокам — для пометки «общая работа» во всём дереве конструктора, а не по запросу на шаг.
	 * Групповые форки уроков не считаются: они копируют ссылки оригинала и сами по себе общими работу не делают.
	 *
	 * @param string $subjectKey Предмет
	 *
	 * @return array<string, int[]>
	 */
	public function sharedStepRefs( string $subjectKey ): array {
		$index = array();
		foreach ( $this->consumers( PostTypeResolver::lessons( $subjectKey ) ) as $lesson ) {
			if ( ! empty( $this->posts->getMeta( $lesson->ID, PostMetaName::ForkedForGroup->value ) ) ) {
				continue;
			}
			$meta = $this->posts->getMeta( $lesson->ID, PostMetaName::Meta->value );
			$meta = is_array( $meta ) ? $meta : array();
			foreach ( array( 'work', 'assessment' ) as $kind ) {
				foreach ( $this->stepRefs( $meta, $kind ) as $ref ) {
					$index[ $kind . ':' . $ref ][ $lesson->ID ] = $lesson->ID;
				}
			}
		}

		return array_map( 'array_values', $index );
	}

	/**
	 * Возвращает список хлебных крошек использования для задач и задач из банка.
	 *
	 * Цепочка: задача → работа → урок → курс.
	 * Каждый элемент: display = название верхнего уровня (курса), tooltip = полный путь.
	 *
	 * @param string $type task|problem
	 * @param int    $postId
	 * @return array<int, array{display: string, tooltip: string}>
	 */
	public function usagePathList( string $type, int $postId, ?callable $canRead = null ): array {
		$works = 'problem' === $type
			? $this->problemWorkers( $postId )
			: $this->usageList( $type, $postId );

		[ $courses, $fallbacks ] = $this->coursesFromWorks( $works, $canRead );

		// Задача как вопрос контрольной: задача → контрольная → урок → курс.
		foreach ( $this->assessmentsUsingTask( $postId ) as $assessment ) {
			if ( null !== $canRead && ! $canRead( (int) $assessment['id'] ) ) {
				continue;
			}
			$lessons = $this->usageList( 'assessment', $assessment['id'] );
			if ( empty( $lessons ) ) {
				$fallbacks[ 'a' . $assessment['id'] ] = array(
					'display' => $assessment['title'],
					'tooltip' => $assessment['title'],
					'url'     => admin_url( 'post.php?post=' . $assessment['id'] . '&action=edit' ),
				);
				continue;
			}
			foreach ( $lessons as $lesson ) {
				if ( null !== $canRead && ! $canRead( (int) $lesson['id'] ) ) {
					continue;
				}
				$lesson_courses = $this->usageList( 'lesson', $lesson['id'] );
				if ( empty( $lesson_courses ) ) {
					$fallbacks[ 'l' . $lesson['id'] ] = array(
						'display' => $lesson['title'],
						'tooltip' => $lesson['title'] . ' / ' . $assessment['title'],
						'url'     => admin_url( 'post.php?post=' . $lesson['id'] . '&action=edit' ),
					);
					continue;
				}
				foreach ( $lesson_courses as $course ) {
					if ( null !== $canRead && ! $canRead( (int) $course['id'] ) ) {
						continue;
					}
					$key = (string) $course['id'];
					if ( ! isset( $courses[ $key ] ) ) {
						$courses[ $key ] = array(
							'display' => $course['title'],
							'tooltip' => $course['title'] . ' / ' . $lesson['title'] . ' / ' . $assessment['title'],
							'url'     => admin_url( 'admin.php?page=fs_lms_course_builder&course=' . $course['id'] . '&lesson=' . $lesson['id'] . '&step_ref=' . $assessment['id'] ),
						);
					}
				}
			}
		}

		return array_values( ! empty( $courses ) ? $courses : $fallbacks );
	}

	/**
	 * Возвращает ссылки на курсы для уроков, работ и контрольных (без тултипов).
	 *
	 * lesson     → курсы, содержащие урок; ссылка на course builder с lesson=ID.
	 * work|assessment → уроки → курсы; ссылка с lesson=ID&step_ref=postId.
	 *
	 * @param string $type lesson|work|assessment
	 * @param int    $postId
	 * @return array<int, array{display: string, tooltip: string, url: string}>
	 */
	public function courseLinksFor( string $type, int $postId, ?callable $canRead = null ): array {
		if ( 'lesson' === $type ) {
			$links = array();
			foreach ( $this->usageList( 'lesson', $postId ) as $course ) {
				if ( null !== $canRead && ! $canRead( (int) $course['id'] ) ) {
					continue;
				}
				$links[] = array(
					'display' => $course['title'],
					'tooltip' => $course['title'],
					'url'     => admin_url( 'admin.php?page=fs_lms_course_builder&course=' . $course['id'] . '&lesson=' . $postId ),
				);
			}
			return $links;
		}

		if ( 'work' === $type || 'assessment' === $type ) {
			$courses = array();
			foreach ( $this->usageList( $type, $postId ) as $lesson ) {
				if ( null !== $canRead && ! $canRead( (int) $lesson['id'] ) ) {
					continue;
				}
				foreach ( $this->usageList( 'lesson', $lesson['id'] ) as $course ) {
					if ( null !== $canRead && ! $canRead( (int) $course['id'] ) ) {
						continue;
					}
					$key = (string) $course['id'];
					if ( ! isset( $courses[ $key ] ) ) {
						$courses[ $key ] = array(
							'display' => $course['title'],
							'tooltip' => $course['title'],
							'url'     => admin_url( 'admin.php?page=fs_lms_course_builder&course=' . $course['id'] . '&lesson=' . $lesson['id'] . '&step_ref=' . $postId ),
						);
					}
				}
			}
			return array_values( $courses );
		}

		return array();
	}



	/**
	 * Кросс-предметный поиск работ, ссылающихся на задачу из банка.
	 *
	 * @param int $problemId
	 * @return array<int, array{id: int, title: string, type: string}>
	 */
	private function problemWorkers( int $problemId ): array {
		$result = array();
		foreach ( $this->subjects->readAll() as $subject ) {
			$result = array_merge( $result, $this->referencingConsumers( PostTypeResolver::works( $subject->key ), 'item_ids', false, $problemId ) );
		}
		return $result;
	}

	/**
	 * Кросс-предметный поиск контрольных, у которых задача (или задача банка) —
	 * вопрос (`task_ids`). ID постов глобальны, поэтому скан по всем предметам корректен.
	 *
	 * @param int $taskId
	 * @return array<int, array{id: int, title: string, type: string}>
	 */
	private function assessmentsUsingTask( int $taskId ): array {
		$result = array();
		foreach ( $this->subjects->readAll() as $subject ) {
			$result = array_merge( $result, $this->referencingConsumers( PostTypeResolver::assessments( $subject->key ), 'task_ids', false, $taskId ) );
		}
		return $result;
	}

	/**
	 * Строит хлебные крошки по списку работ: работа → урок → курс.
	 * Возвращает [$courses, $fallbacks], оба keyed — дедупликация по ID.
	 *
	 * @param array<int, array{id: int, title: string, type: string}> $works
	 * @return array{array<string, array{display: string, tooltip: string}>, array<string, array{display: string, tooltip: string}>}
	 */
	private function coursesFromWorks( array $works, ?callable $canRead ): array {
		$courses   = array();
		$fallbacks = array();

		foreach ( $works as $work ) {
			if ( null !== $canRead && ! $canRead( (int) $work['id'] ) ) {
				continue;
			}
			$lessons = $this->usageList( 'work', $work['id'] );
			if ( empty( $lessons ) ) {
				$fallbacks[ 'w' . $work['id'] ] = array(
					'display' => $work['title'],
					'tooltip' => $work['title'],
					'url'     => admin_url( 'post.php?post=' . $work['id'] . '&action=edit' ),
				);
				continue;
			}
			foreach ( $lessons as $lesson ) {
				if ( null !== $canRead && ! $canRead( (int) $lesson['id'] ) ) {
					continue;
				}
				$lesson_courses = $this->usageList( 'lesson', $lesson['id'] );
				if ( empty( $lesson_courses ) ) {
					$fallbacks[ 'l' . $lesson['id'] ] = array(
						'display' => $lesson['title'],
						'tooltip' => $lesson['title'] . ' / ' . $work['title'],
						'url'     => admin_url( 'post.php?post=' . $lesson['id'] . '&action=edit' ),
					);
					continue;
				}
				foreach ( $lesson_courses as $course ) {
					if ( null !== $canRead && ! $canRead( (int) $course['id'] ) ) {
						continue;
					}
					$key = (string) $course['id'];
					if ( ! isset( $courses[ $key ] ) ) {
						$courses[ $key ] = array(
							'display' => $course['title'],
							'tooltip' => $course['title'] . ' / ' . $lesson['title'] . ' / ' . $work['title'],
							'url'     => admin_url( 'admin.php?page=fs_lms_course_builder&course=' . $course['id'] . '&lesson=' . $lesson['id'] . '&step_ref=' . $work['id'] ),
						);
					}
				}
			}
		}

		return array( $courses, $fallbacks );
	}

	/**
	 * Определяет тип банка по post type (task|work|lesson|course|article|'').
	 *
	 * @param string $post_type
	 * @return string
	 */
	public static function kindOf( string $post_type ): string {
		return ContentKindResolver::of( $post_type );
	}

	/**
	 * Возвращает [consumer_cpt, meta_field, is_scalar] для типа контента.
	 *
	 * Ветка `'problem'` (глобальный банк `fs_lms_problems`) намеренно отдаёт пустой
	 * `consumer_cpt`: задание банка не привязано к предмету до материализации в
	 * `{key}_tasks`, поэтому «использование в курсе» для него не резолвится —
	 * сознательное ограничение, не пробел на будущее.
	 *
	 * @param string $type
	 * @param string $post_type Тип записи потребляемого поста (для резолва предмета).
	 * @return array{0: string, 1: string, 2: bool}
	 */
	private function relationFor( string $type, string $post_type ): array {
		return match ( $type ) {
			'task'       => array( PostTypeResolver::works( PostTypeResolver::subjectFromTaskPostType( $post_type ) ), 'item_ids', false ),
			'problem'    => array( '', 'item_ids', false ),
			'work'       => array( PostTypeResolver::lessons( PostTypeResolver::subjectFromWorkPostType( $post_type ) ), 'steps:work', false ),
			// Контрольная используется как шаг урока (StepType::Assessment) — как и работа.
			// Без этой ветки usageList('assessment') был пуст: «использование в курсе» не подтягивалось.
			'assessment' => array( PostTypeResolver::lessons( PostTypeResolver::subjectFromAssessmentPostType( $post_type ) ), 'steps:assessment', false ),
			'lesson'     => array( PostTypeResolver::courses( PostTypeResolver::subjectFromLessonPostType( $post_type ) ), 'modules:lesson', false ),
			default      => array( '', '', false ), // course → groups: тоже не реализовано, сознательно
		};
	}

	/**
	 * @param array  $meta
	 * @param string $field
	 * @param bool   $is_scalar
	 * @return int[]
	 */
	private function referenceIds( array $meta, string $field, bool $is_scalar ): array {
		// Ссылки урока живут в шагах (steps:work) — извлекаем по типу шага.
		if ( str_starts_with( $field, 'steps:' ) ) {
			return $this->stepRefs( $meta, substr( $field, 6 ) );
		}

		// Ссылки курса на уроки живут в модулях (modules:lesson) — разворачиваем modules[].lesson_ids.
		if ( str_starts_with( $field, 'modules:' ) ) {
			return $this->moduleLessonIds( $meta );
		}

		$value = $meta[ $field ] ?? null;

		if ( $is_scalar ) {
			return array( (int) $value );
		}

		return is_array( $value ) ? array_map( 'intval', $value ) : array();
	}

	/** One reverse index per relation within a read-only bank snapshot; ordinary callers see live data. */
	private function referencingConsumers( string $cpt, string $field, bool $isScalar, int $id ): array {
		$key = $cpt . ':' . $field . ':' . (int) $isScalar;
		$snapshot = null !== $this->bankConsumers;
		if ( $snapshot && isset( $this->bankReferences[ $key ] ) ) {
			return $this->bankReferences[ $key ][ $id ] ?? array();
		}
		$index = array();
		foreach ( $this->consumers( $cpt ) as $post ) {
			$meta = $this->posts->getMeta( $post->ID, PostMetaName::Meta->value );
			$ids = $this->referenceIds( is_array( $meta ) ? $meta : array(), $field, $isScalar );
			if ( ! $snapshot ) {
				$ids = in_array( $id, $ids, true ) ? array( $id ) : array();
			}
			foreach ( array_unique( $ids ) as $ref ) {
				$index[ $ref ][] = array( 'id' => $post->ID, 'title' => $post->post_title, 'type' => $post->post_type );
			}
		}
		if ( $snapshot ) {
			$this->bankReferences[ $key ] = $index;
		}
		return $index[ $id ] ?? array();
	}

	/**
	 * Refs шагов урока указанного вида: work|assessment|task → payload['ref'].
	 *
	 * @param array  $meta Meta урока (с ключом `steps`).
	 * @param string $kind work|assessment|task
	 *
	 * @return int[]
	 */
	private function stepRefs( array $meta, string $kind ): array {
		if ( 'task' === $kind ) {
			// Legacy direct lesson references are no longer authorable but still protect existing material.
			$ids = array();
			foreach ( (array) ( $meta['steps'] ?? array() ) as $step ) {
				if ( 'task' === ( $step['type'] ?? '' ) && ! empty( $step['payload']['ref'] ) ) {
					$ids[] = (int) $step['payload']['ref'];
				}
			}
			return $ids;
		}
		$type = match ( $kind ) {
			'work'       => StepType::Work,
			'assessment' => StepType::Assessment,
			default      => null,
		};

		if ( null === $type ) {
			return array();
		}

		$steps = StepDTO::fromList( is_array( $meta['steps'] ?? null ) ? $meta['steps'] : array() );

		$ids = array();
		foreach ( $steps as $step ) {
			if ( $type === $step->type ) {
				$id = (int) ( $step->payload['ref'] ?? 0 );
				if ( $id > 0 ) {
					$ids[] = $id;
				}
			}
		}

		return $ids;
	}

	/**
	 * Плоский список уроков курса из модулей (modules[].lesson_ids).
	 *
	 * @param array $meta Meta курса (с ключом `modules`).
	 *
	 * @return int[]
	 */
	private function moduleLessonIds( array $meta ): array {
		$modules = ModuleDTO::fromList( is_array( $meta['modules'] ?? null ) ? $meta['modules'] : array() );

		$ids = array();
		foreach ( $modules as $module ) {
			foreach ( $module->lessonIds as $lessonId ) {
				$ids[] = $lessonId;
			}
		}

		return $ids;
	}

	/**
	 * Ключи всех предметов; `$own` (предмет самого поста) идёт первым, даже если его нет в списке.
	 *
	 * @return string[]
	 */
	private function subjectKeysWith( string $own = '' ): array {
		$keys = array_map( static fn( $s ): string => $s->key, $this->subjects->readAll() );

		return array_values( array_unique( array_filter( array_merge( array( $own ), $keys ) ) ) );
	}

	/**
	 * @param string $consumer_cpt
	 * @return \WP_Post[]
	 */
	private function consumers( string $consumer_cpt ): array {
		if ( null !== $this->bankConsumers && array_key_exists( $consumer_cpt, $this->bankConsumers ) ) {
			return $this->bankConsumers[ $consumer_cpt ];
		}
		$result = $this->posts->search( $consumer_cpt, array(
			'status' => self::STATUSES,
			'limit'  => -1,
		) );
		if ( null !== $this->bankConsumers ) {
			$this->bankConsumers[ $consumer_cpt ] = $result;
		}
		return $result;
	}
}
