<?php

declare( strict_types=1 );

namespace Inc\Callbacks\Course;

use Inc\Core\BaseController;
use Inc\Enums\Access\Capability;
use Inc\Enums\Access\UserRole;
use Inc\Enums\Wp\Nonce;
use Inc\Services\Course\CourseAssignmentService;
use Inc\Services\Course\CourseBuilderService;
use Inc\Services\Course\CoursePublishValidator;
use Inc\Services\Course\RankingLessonPublicationService;
use Inc\Services\Course\TeacherSubjectsService;
use Inc\Shared\PluginLogger;
use Inc\Shared\Traits\Authorizer;
use Inc\Shared\Traits\Sanitizer;

/**
 * Class CourseBuilderCallbacks
 *
 * Admin-AJAX обработчики Stepik-style конструктора курса.
 * Шаги уроков сохраняются через существующие LessonCallbacks (SaveLessonSteps).
 *
 * @package Inc\Callbacks\Course
 */
class CourseBuilderCallbacks extends BaseController {

	use Authorizer;
	use Sanitizer;

	public function __construct(
		private readonly CourseBuilderService $builder,
		private readonly CoursePublishValidator $publishValidator,
		private readonly CourseAssignmentService $assignment,
		private readonly ?RankingLessonPublicationService $rankingPublication = null,
		private readonly bool $captureRankingAssignments = true,
		private readonly ?\Inc\Repositories\OptionsRepositories\SubjectRepository $subjects = null,
	) {
		parent::__construct();
	}

	public function ajaxGetBuilderLessons(): void {
		$this->authorize( Nonce::AuthorCourse, Capability::AuthorLmsCourses );
		$user = get_userdata( get_current_user_id() );
		if ( ! UserRole::hasMethodistRole( (array) ( $user->roles ?? array() ) ) ) {
			$this->error( 'Зона доступна только методистам.' );
			return;
		}
		$subject = $this->requireKey( 'subject_key' );
		$kind = $this->sanitizeKey( 'kind' );
		$activeSubjects = TeacherSubjectsService::filterKeys( get_current_user_id(), array_column( $this->subjects?->readActive() ?? array(), 'key' ) );
		$allSubjects = '__all__' === $subject && in_array( $kind, array( 'lesson', 'work', 'task' ), true );
		if ( ! $allSubjects && ! in_array( $subject, $activeSubjects, true ) ) {
			$this->error( 'Предмет недоступен.' );
			return;
		}
		$page = max( 1, min( 10000, $this->sanitizeInt( 'page' ) ) );
		if ( in_array( $kind, array( 'lesson', 'work', 'task' ), true ) ) {
			$this->success( $this->builder->bankCatalog( $kind, $subject, $this->sanitizeText( 'search' ), $this->sanitizeKey( 'status' ), $page, array( 'course' => $this->sanitizeInt( 'course_id' ), 'lesson' => $this->sanitizeInt( 'lesson_id' ), 'work' => $this->sanitizeInt( 'work_id' ) ), $this->sanitizeKey( 'material_type' ), $allSubjects ? $activeSubjects : array() ) );
			return;
		}
		$this->success( $this->builder->lessonCatalog( $subject, $this->sanitizeText( 'search' ), $this->sanitizeKey( 'status' ), $page ) );
	}

	public function ajaxGetBuilderCourses(): void {
		$this->authorize( Nonce::AuthorCourse, Capability::AuthorLmsCourses );
		$user = get_userdata( get_current_user_id() );
		if ( ! UserRole::hasMethodistRole( (array) ( $user->roles ?? array() ) ) ) {
			$this->error( 'Зона доступна только методистам.' );
			return;
		}
		$this->success( $this->builder->catalog( array_column( $this->subjects->readActive(), 'key' ) ) );
	}

	/**
	 * НБ-7: после добавления/дублирования урока в курсе — дописать его в КТП уже
	 * назначенных групп. Best-effort: сбой ре-синка не должен ронять создание урока.
	 */
	private function syncCourseToGroups( int $courseId ): void {
		try {
			$this->assignment->syncCourseLessons( $courseId, get_current_user_id() );
		} catch ( \Throwable $e ) {
			PluginLogger::exception( 'CourseBuilder', $e, array( 'course_id' => $courseId ) );
		}
	}

	/**
	 * D17.3: после изменения структуры курса — полная синхронизация КТП групп
	 * (добавить новые уроки + удалить осиротевшие безопасные строки доставки для
	 * уроков, убранных из курса). Best-effort: сбой не должен ронять сохранение.
	 */
	private function reconcileCourseToGroups( int $courseId ): void {
		try {
			$this->assignment->reconcileCourseLessons( $courseId, get_current_user_id() );
		} catch ( \Throwable $e ) {
			PluginLogger::exception( 'CourseBuilder', $e, array( 'course_id' => $courseId ) );
		}
	}

	/**
	 * Создаёт черновик курса. Params: subject_key, title
	 */
	public function ajaxCreateCourseDraft(): void {
		$this->authorize( Nonce::AuthorCourse, Capability::AuthorLmsCourses );

		$subject_key = $this->requireKey( 'subject_key' );
		$this->requireStaffSubject( $subject_key );
		$title       = $this->sanitizeText( 'title' );
		if ( ! in_array( $subject_key, array_column( $this->subjects?->readActive() ?? array(), 'key' ), true ) ) {
			$this->error( 'Предмет недоступен.' );
			return;
		}

		$course_id = $this->builder->createCourse( $subject_key, $title );
		if ( $course_id > 0 ) {
			$this->success( array( 'id' => $course_id ) );
		} else {
			$this->error( 'Не удалось создать курс.' );
		}
	}

	public function ajaxCreateOnlineCourseDraft(): void {
		$this->authorize( Nonce::AuthorCourse, Capability::AuthorLmsCourses );
		try {
			$id = $this->builder->createOnlineDraft( $this->requireInt( 'course_id' ), $this->sanitizeIntList( 'lesson_ids' ), $this->requireText( 'title' ), $this->requireText( 'request_key' ) );
			$this->success( array( 'id' => $id ) );
		} catch ( \InvalidArgumentException $error ) {
			$this->error( $error->getMessage() );
		} catch ( \Throwable $error ) {
			PluginLogger::exception( 'CourseBuilder', $error );
			$this->error( 'Не удалось создать онлайн-версию.' );
		}
	}

	/**
	 * Полное дерево курса для приложения. Params: course_id
	 */
	public function ajaxGetCourseBuilder(): void {
		$this->authorize( Nonce::AuthorCourse, Capability::AuthorLmsCourses );

		$course_id = $this->requireInt( 'course_id' );
		$tree      = $this->builder->buildTree( $course_id );

		if ( null === $tree ) {
			$this->error( 'Курс не найден.' );
			return;
		}

		$this->success( $tree );
	}

	/**
	 * Сохраняет структуру курса. Params: course_id, modules[] ({id,title,description,supplementary,lesson_ids[]})
	 */
	public function ajaxSaveCourseStructure(): void {
		$this->authorize( Nonce::AuthorCourse, Capability::AuthorLmsCourses );

		$course_id = $this->requireInt( 'course_id' );
		$modules   = $this->sanitizeModules( $this->unslashArray( 'modules' ) );

		$expected = $this->hasParam( 'expected_structure_revision' ) ? $this->sanitizeText( 'expected_structure_revision' ) : null;
		try {
			$sections = $this->hasParam( 'sections_json' ) ? $this->sanitizeSections( $this->sanitizeText( 'sections_json' ) ) : null;
			$revision = null;
			$saved = $this->builder->saveStructure( $course_id, $modules, $sections, $expected, $revision );
		} catch ( \InvalidArgumentException | \JsonException $error ) {
			$this->error( $error->getMessage() );
			return;
		} catch ( \Throwable $error ) {
			PluginLogger::exception( 'CourseBuilder', $error, array( 'course_id' => $course_id ) );
			$this->error( 'Не удалось сохранить структуру. Обновите курс перед повторной попыткой.' );
			return;
		}
		if ( $saved ) {
			// D17.3: урок мог быть убран из курса — ре-синк снимает осиротевшие
			// строки доставки (иначе они ложно блокируют удаление урока).
			$this->reconcileCourseToGroups( $course_id );
			$this->success( array( 'saved' => true, 'structure_revision' => $revision ) );
		} else {
			$this->error( 'Не удалось сохранить структуру.' );
		}
	}

	/**
	 * Создаёт урок в модуле. Params: course_id, module_id, title, after_lesson_id (необязательно)
	 */
	public function ajaxCreateLessonInModule(): void {
		$this->authorize( Nonce::AuthorCourse, Capability::AuthorLmsCourses );

		$course_id = $this->requireInt( 'course_id' );
		$module_id = $this->requireKey( 'module_id' );
		$title     = $this->sanitizeText( 'title' );
		$after_id  = $this->sanitizeInt( 'after_lesson_id' );

		try {
			$expected = $this->hasParam( 'expected_structure_revision' ) ? $this->sanitizeText( 'expected_structure_revision' ) : null;
			$node = $this->builder->createLessonInModule( $course_id, $module_id, $title, $after_id, $expected );
		} catch ( \InvalidArgumentException $error ) {
			$this->error( $error->getMessage() );
			return;
		} catch ( \Throwable $error ) {
			PluginLogger::exception( 'CourseBuilder', $error, array( 'course_id' => $course_id ) );
			$this->error( 'Не удалось создать урок. Обновите курс перед повторной попыткой.' );
			return;
		}
		if ( null === $node ) {
			$this->error( 'Не удалось создать урок.' );
			return;
		}

		$this->syncCourseToGroups( $course_id );
		$this->success( $node );
	}

	/**
	 * Импорт уроков из другого предмета (копии с работами и контрольными).
	 * Params: course_id, module_id, lesson_ids[], after_lesson_id?, force?
	 *
	 * Если урок уже импортировался в предмет курса, без `force` ничего не создаётся и приходит
	 * `{status: 'duplicates', duplicates: [...]}` — интерфейс спрашивает автора и повторяет с `force`.
	 *
	 * Импортировать можно только доступные для чтения уроки; право проверяется сервисом
	 * непосредственно перед копированием. Право изменять оригинал не требуется.
	 */
	public function ajaxImportLessonsFromSubject(): void {
		$this->authorize( Nonce::AuthorCourse, Capability::AuthorLmsCourses );

		$course_id  = $this->requireInt( 'course_id' );
		$module_id  = $this->requireKey( 'module_id' );
		$lesson_ids = $this->sanitizeIntList( 'lesson_ids' );
		$after_id   = $this->sanitizeInt( 'after_lesson_id' );
		$force      = $this->sanitizeBool( 'force' );

		try {
			$expected = $this->hasParam( 'expected_structure_revision' ) ? $this->sanitizeText( 'expected_structure_revision' ) : null;
			$result = $this->builder->importLessonsFromSubject( $course_id, $module_id, $lesson_ids, $after_id, $force, $expected );
		} catch ( \InvalidArgumentException $error ) {
			$this->error( $error->getMessage() );
			return;
		} catch ( \Throwable $error ) {
			PluginLogger::exception( 'CourseBuilder', $error, array( 'course_id' => $course_id ) );
			$this->error( 'Не удалось завершить импорт. Обновите курс перед повторной попыткой.' );
			return;
		}
		if ( null === $result ) {
			$this->error( 'Не удалось импортировать уроки: проверьте выбранные уроки и модуль курса.' );
			return;
		}

		if ( 'imported' === $result['status'] ) {
			$this->syncCourseToGroups( $course_id );
		}
		$this->success( $result );
	}

	public function ajaxGetBuilderLessonPreview(): void {
		$this->authorize( Nonce::AuthorCourse, Capability::AuthorLmsCourses );
		$lesson = $this->builder->previewLesson( $this->requireInt( 'lesson_id' ) );
		if ( null === $lesson ) {
			$this->error( 'Урок недоступен для импорта.' );
			return;
		}
		$this->success( $lesson );
	}

	/**
	 * Обновляет заголовок/публикацию урока. Params: lesson_id, title, published, course_id?
	 *
	 * Опубликованный урок доезжает до открытых групп курса: черновики туда не
	 * синхронизируются, строка открытой группы сразу видна ученикам.
	 */
	public function ajaxUpdateLessonMeta(): void {
		$this->authorize( Nonce::AuthorCourse, Capability::AuthorLmsCourses );

		$lesson_id = $this->requireInt( 'lesson_id' );
		$title     = $this->sanitizeText( 'title' );
		$published = $this->sanitizeBool( 'published' );
		$course_id = $this->sanitizeInt( 'course_id' );

		if ( $published ) {
			$error = $this->publishValidator->firstEmptyLessonStepError( $lesson_id );
			if ( null !== $error ) {
				$this->error( $error );
				return;
			}
		}
		$save = fn(): bool => $this->builder->updateLessonMeta( $lesson_id, $title, $published );
		$saved = $published && $this->captureRankingAssignments && $this->rankingPublication
			? $this->rankingPublication->publish( $lesson_id, $save )
			: $save();
		if ( $saved ) {
			if ( $published && $course_id > 0 ) {
				$this->syncCourseToGroups( $course_id );
			}
			$this->success( array( 'saved' => true ) );
		} else {
			$this->error( 'Урок не найден.' );
		}
	}

	/**
	 * Обновляет мету курса. Params: course_id, title, status, author_id?, thumbnail_id? (0 — снять аватар)
	 */
	public function ajaxSaveCourseMeta(): void {
		$this->authorize( Nonce::AuthorCourse, Capability::AuthorLmsCourses );

		$course_id = $this->requireInt( 'course_id' );
		$title     = $this->hasParam( 'title' ) ? $this->sanitizeText( 'title' ) : null;
		$status    = $this->hasParam( 'status' ) ? $this->sanitizeKey( 'status' ) : null;
		$author_id = $this->sanitizeInt( 'author_id' );
		// Не прислан — аватар не меняется; 0 — снять (аватар курса, Конструктор курса).
		$thumbnail_id = $this->hasParam( 'thumbnail_id' ) ? $this->sanitizeInt( 'thumbnail_id' ) : null;

		// #11: нельзя опубликовать курс с пустым шагом. Проверяем только при публикации;
		// сохранение черновика пустые шаги не блокирует.
		if ( 'publish' === $status ) {
			$emptyStepError = $this->publishValidator->firstEmptyStepError( $course_id );
			if ( null !== $emptyStepError ) {
				$this->error( $emptyStepError );
				return;
			}
		}

		try {
			$enabled  = $this->hasParam( 'self_paced_enabled' ) ? $this->sanitizeBool( 'self_paced_enabled' ) : null;
			$audience = null;
			if ( $this->hasParam( 'audience_subject_keys' ) ) {
				$text = $this->sanitizeText( 'audience_subject_keys' );
				$raw  = $this->unslashArray( 'audience_subject_keys' );
				if ( '' !== $text ) {
					$raw = json_decode( $text, true, 512, JSON_THROW_ON_ERROR );
				}
				if ( ! is_array( $raw ) || ! array_is_list( $raw ) ) {
					throw new \InvalidArgumentException( 'Некорректный список направлений.' );
				}
				$audience = array_map( fn( $key ): string => $this->sanitizeKeyValue( $key ), $raw );
			}
			$expected = $this->hasParam( 'expected_meta_revision' ) ? $this->sanitizeText( 'expected_meta_revision' ) : null;
			$saved = null === $expected
				? $this->builder->updateCourseMeta( $course_id, $title, $status, $author_id, $thumbnail_id, $enabled, $audience )
				: $this->builder->updateCourseMeta( $course_id, $title, $status, $author_id, $thumbnail_id, $enabled, $audience, $expected );
		} catch ( \Throwable $error ) {
			$this->error( $error->getMessage() );
			return;
		}
		if ( ! $saved ) {
			$this->error( 'Курс не найден.' );
			return;
		}
		if ( 'publish' === $status ) {
			$this->syncCourseToGroups( $course_id );
		}
		$this->success( array( 'saved' => true ) );
	}

	private function sanitizeSections( string $json ): array {
		$raw = json_decode( $json, true, 512, JSON_THROW_ON_ERROR );
		if ( ! is_array( $raw ) || ! array_is_list( $raw ) ) {
			throw new \InvalidArgumentException( 'Некорректный список разделов.' );
		}
		$sections = array();
		foreach ( $raw as $row ) {
			if ( ! is_array( $row ) ) {
				throw new \InvalidArgumentException( 'Некорректный раздел.' );
			}
			$id = $this->sanitizeKeyValue( $row['id'] ?? '' );
			$title = $this->sanitizeTextValue( $row['title'] ?? '' );
			if ( '' === $id || '' === $title || isset( $sections[ $id ] ) ) {
				throw new \InvalidArgumentException( 'У каждого раздела должны быть уникальный ID и название.' );
			}
			$sections[ $id ] = array( 'id' => $id, 'title' => $title );
		}
		return array_values( $sections );
	}

	/**
	 * Санитайз входного массива модулей (значения, не ключи $_POST).
	 *
	 * @param mixed $raw
	 *
	 * @return array<int, array{id: string, title: string, description:string, supplementary:bool, lesson_ids: int[]}>
	 */
	private function sanitizeModules( mixed $raw ): array {
		if ( ! is_array( $raw ) ) {
			return array();
		}

		$modules = array();
		foreach ( $raw as $module ) {
			if ( ! is_array( $module ) ) {
				continue;
			}

			$lesson_ids = array();
			foreach ( (array) ( $module['lesson_ids'] ?? array() ) as $lid ) {
				$id = $this->sanitizeIntValue( $lid );
				if ( $id > 0 ) {
					$lesson_ids[] = $id;
				}
			}

			$modules[] = array(
				'id'          => $this->sanitizeKeyValue( $module['id'] ?? '' ),
				... ( array_key_exists( 'section_id', $module ) ? array( 'section_id' => $this->sanitizeKeyValue( $module['section_id'] ) ) : array() ),
				'title'       => $this->sanitizeTextValue( $module['title'] ?? '' ),
				'description' => $this->sanitizeTextValue( $module['description'] ?? '' ),
				'lesson_ids'  => $lesson_ids,
				'supplementary' => 1 === $this->sanitizeIntValue( $module['supplementary'] ?? 0 ),
			);
		}

		return $modules;
	}
}
