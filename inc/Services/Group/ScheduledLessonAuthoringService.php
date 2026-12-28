<?php

declare( strict_types=1 );

namespace Inc\Services\Group;

use Inc\Enums\Wp\PostMetaName;
use Inc\Managers\Course\LessonManager;
use Inc\Managers\Wp\PostManager;
use Inc\Repositories\WPDBRepositories\GroupLessonRepository;
use Inc\Services\Course\CourseAssignmentService;
use Inc\Services\Course\CourseBuilderService;
use Inc\Services\Course\CoursePublishValidator;
use Inc\Services\Subject\PostTypeResolver;

/** Draft authoring for one regular calendar slot, with explicit final attachment. */
class ScheduledLessonAuthoringService {

	public function __construct(
		private readonly GroupCalendarService $calendar,
		private readonly LessonManager $lessons,
		private readonly CourseBuilderService $builder,
		private readonly CourseAssignmentService $assignment,
		private readonly GroupLessonRepository $rows,
		private readonly LessonScheduleService $schedule,
		private readonly PostManager $posts,
	) {}

	/** Only an existing regular slot in the group's current unlocked course is eligible. */
	private function checkSlot( int $groupId, int $courseId, string $start, int $lessonId = 0 ): array {
		$calendar = $this->calendar->getCalendar( $groupId, true );
		if ( $courseId <= 0 || (int) ( $calendar['course_id'] ?? 0 ) !== $courseId || ! empty( $calendar['locked'] ) || ! empty( $calendar['open'] ) || ! empty( $calendar['individual'] ) ) {
			throw new \InvalidArgumentException( 'Курс или КТП изменились. Проверьте расписание.' );
		}
		$day = substr( $start, 0, 10 );
		$times = $calendar['lessonSlots'][ $day ] ?? ( isset( $calendar['lessonTimes'][ $day ] ) ? array( $calendar['lessonTimes'][ $day ] ) : array() );
		$starts = array_map( static fn( string $time ): string => $day . ' ' . substr( $time, 0, 5 ) . ':00', $times );
		if ( ! in_array( $start, $starts, true ) || in_array( $day, $calendar['holidays'] ?? array(), true ) ) {
			throw new \InvalidArgumentException( 'Выбранного занятия больше нет в расписании.' );
		}
		foreach ( $calendar['themes'] as $theme ) {
			if ( ( $theme['scheduled_at'] ?? null ) === $start && ! in_array( $theme['status'] ?? '', array( 'cancelled', 'moved' ), true ) && ( ! $lessonId || (int) ( $theme['lesson_id'] ?? 0 ) !== $lessonId ) ) {
				throw new \InvalidArgumentException( 'Время уже занято другой темой.' );
			}
		}
		return $calendar;
	}

	public function context( int $groupId, int $courseId, string $start, int $actor = 0 ): array {
		$this->checkSlot( $groupId, $courseId, $start );
		$tree = $this->builder->buildTree( $courseId );
		if ( ! $tree || 'view' === ( $tree['access_mode'] ?? '' ) || ! $tree['modules'] ) {
			throw new \InvalidArgumentException( 'Сначала добавьте модуль в курс.' );
		}
		if ( $actor > 0 ) {
			$tree['scheduled_drafts'] = $this->draftsForSlot( $tree, $groupId, $start, $actor );
		}
		return $tree;
	}

	/** Recover server-side drafts even after closing the browser or losing a create response. */
	private function draftsForSlot( array $tree, int $groupId, string $start, int $actor ): array {
		$drafts = array();
		$modules = array_column( $tree['modules'], 'title', 'id' );
		$posts = $this->posts->search( PostTypeResolver::lessons( $tree['subject_key'] ), array(
			'author' => $actor, 'status' => array( 'draft' ), 'limit' => -1,
			'meta_query' => array( array( 'key' => PostMetaName::ScheduledLessonDraft->value, 'compare' => 'EXISTS' ) ),
		) );
		foreach ( $posts as $post ) {
			$m = $this->posts->getMeta( $post->ID, PostMetaName::ScheduledLessonDraft->value );
			if ( ! is_array( $m ) || ! empty( $m['completed'] ) || (int) ( $m['actor'] ?? 0 ) !== $actor || (int) ( $m['group_id'] ?? 0 ) !== $groupId || (int) ( $m['course_id'] ?? 0 ) !== (int) $tree['id'] || ( $m['start'] ?? '' ) !== $start || ! isset( $modules[ $m['module_id'] ?? '' ] ) ) {
				continue;
			}
			$drafts[] = array( 'id' => $post->ID, 'title' => $post->post_title, 'module' => $modules[ $m['module_id'] ] );
		}
		return $drafts;
	}

	public function create( int $groupId, int $courseId, string $moduleId, string $start, string $title, int $actor ): array {
		$tree = $this->context( $groupId, $courseId, $start );
		if ( ! in_array( $moduleId, array_column( $tree['modules'], 'id' ), true ) || '' === trim( $title ) ) {
			throw new \InvalidArgumentException( 'Укажите модуль и название урока.' );
		}
		$node = $this->builder->createDetachedLesson( $tree['subject_key'], $title );
		if ( ! $node ) {
			throw new \RuntimeException( 'Не удалось создать черновик.' );
		}
		$marker = array( 'group_id' => $groupId, 'course_id' => $courseId, 'module_id' => $moduleId, 'start' => $start, 'actor' => $actor );
		$this->posts->updateMeta( $node['id'], PostMetaName::ScheduledLessonDraft->value, $marker );
		if ( $marker !== $this->posts->getMeta( $node['id'], PostMetaName::ScheduledLessonDraft->value ) ) {
			throw new \RuntimeException( 'Не удалось сохранить контекст черновика.' );
		}
		return $this->editorContext( $tree, $moduleId, $node );
	}

	private function marker( int $groupId, int $lessonId, int $actor ): array {
		$marker = $this->posts->getMeta( $lessonId, PostMetaName::ScheduledLessonDraft->value );
		$lesson = $this->lessons->get( $lessonId );
		if ( ! is_array( $marker ) || (int) ( $marker['group_id'] ?? 0 ) !== $groupId || (int) ( $marker['actor'] ?? 0 ) !== $actor || ! $lesson || $lesson->authorId !== $actor || 'draft' !== $lesson->status ) {
			throw new \InvalidArgumentException( 'Черновик недоступен.' );
		}
		return $marker;
	}

	private function editorContext( array $tree, string $moduleId, array $node ): array {
		foreach ( $tree['modules'] as $module ) {
			if ( $module['id'] === $moduleId ) {
				$module['lessons'] = array( $node );
				$tree['modules'] = array( $module );
				$tree['sections'] = array();
				return array( 'course' => $tree, 'lesson' => $node );
			}
		}
		throw new \InvalidArgumentException( 'Модуль удалён из курса.' );
	}

	public function resume( int $groupId, int $lessonId, int $actor ): array {
		$m = $this->marker( $groupId, $lessonId, $actor );
		if ( ! empty( $m['completed'] ) ) {
			throw new \InvalidArgumentException( 'Урок уже назначен. Обновите календарь.' );
		}
		$tree = $this->builder->buildTree( (int) $m['course_id'] );
		$node = $this->builder->detachedLessonNode( $lessonId );
		if ( ! $tree || 'view' === ( $tree['access_mode'] ?? '' ) || ! $node ) {
			throw new \InvalidArgumentException( 'Курс или черновик недоступен.' );
		}
		return $this->editorContext( $tree, $m['module_id'], $node ) + array( 'start' => $m['start'] );
	}

	public function finish( int $groupId, int $lessonId, int $actor, bool $publishRequested = false ): array {
		$m = $this->marker( $groupId, $lessonId, $actor );
		if ( $publishRequested ) {
			$lesson = $this->lessons->get( $lessonId );
			$error = $lesson ? CoursePublishValidator::lessonContentError( $lesson ) : 'Черновик недоступен.';
			if ( null !== $error ) {
				throw new \InvalidArgumentException( $error );
			}
		}
		$courseId = (int) $m['course_id'];
		$this->checkSlot( $groupId, $courseId, $m['start'], $lessonId );
		if ( ! empty( $m['completed'] ) ) {
			foreach ( $this->rows->listByGroup( $groupId, true ) as $row ) {
				if ( $row->id === (int) ( $m['group_lesson_id'] ?? 0 ) && $row->lessonId === $lessonId && $row->scheduledAt === $m['start'] && ! in_array( $row->status, array( 'cancelled', 'moved' ), true ) ) {
					return array( 'group_lesson_id' => $row->id, 'warnings' => array() );
				}
			}
			throw new \InvalidArgumentException( 'Назначение уже было завершено, но расписание изменилось. Обновите календарь.' );
		}
		$this->builder->attachDraftLesson( $courseId, $m['module_id'], $lessonId, $actor );
		try {
			$this->assignment->syncCourseLessons( $courseId, $actor );
			$this->checkSlot( $groupId, $courseId, $m['start'], $lessonId );
			foreach ( $this->rows->listByGroup( $groupId, true ) as $row ) {
				if ( $row->lessonId !== $lessonId || $row->kind->isIndividual() || null !== $row->continuedFromId || in_array( $row->status, array( 'cancelled', 'moved' ), true ) ) {
					continue;
				}
				if ( $row->scheduledAt === $m['start'] ) {
					$this->posts->updateMeta( $lessonId, PostMetaName::ScheduledLessonDraft->value, $m + array( 'completed' => true, 'group_lesson_id' => $row->id ) );
					return array( 'group_lesson_id' => $row->id, 'warnings' => array() );
				}
				if ( null !== $row->scheduledAt ) {
					throw new \InvalidArgumentException( 'Урок уже назначен на другое время.' );
				}
				$warnings = $this->schedule->pinToDate( $row->id, $m['start'], $actor, expectedDate: '', expectedLessonId: $lessonId );
				$this->posts->updateMeta( $lessonId, PostMetaName::ScheduledLessonDraft->value, $m + array( 'completed' => true, 'group_lesson_id' => $row->id ) );
				return array( 'group_lesson_id' => $row->id, 'warnings' => $warnings );
			}
			throw new \InvalidArgumentException( 'Тема пока не появилась в программе группы.' );
		} catch ( \Throwable $e ) {
			throw new \InvalidArgumentException( 'Урок сохранён в курсе, но назначение не завершено. ' . ( $e instanceof \InvalidArgumentException ? $e->getMessage() : 'Повторите операцию.' ), 0, $e );
		}
	}
}
