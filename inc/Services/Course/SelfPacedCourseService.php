<?php
/**
 * Prepare a self-paced course atomically without enrolling students.
 *
 * @package FS_LMS
 */

declare( strict_types=1 );

namespace Inc\Services\Course;

use Inc\DTO\Course\CourseDTO;
use Inc\Enums\Access\Capability;
use Inc\Enums\Course\AssignmentPolicy;
use Inc\Managers\Course\CourseManager;
use Inc\Managers\Wp\PostManager;
use Inc\Repositories\OptionsRepositories\SubjectRepository;
use Inc\Repositories\OptionsRepositories\AcademicPeriodRepository;
use Inc\Repositories\WPDBRepositories\GroupLessonRepository;
use Inc\Repositories\WPDBRepositories\GroupsRepository;

/** Explicit preparation only: never enrolls students or emits enrollment events. */
class SelfPacedCourseService {
	/** Receive the existing course, assignment and persistence services. */
	public function __construct(
		private readonly CourseManager $courses,
		private readonly PostManager $posts,
		private readonly GroupsRepository $groups,
		private readonly GroupLessonRepository $lessons,
		private readonly CourseAssignmentService $assignment,
		private readonly SelfPacedContentGuard $guard,
		private readonly SubjectRepository $subjects,
		private readonly AcademicPeriodRepository $periods,
		private readonly CourseAuthorAccessService $authorAccess,
	) {}

	/**
	 * Access settings require edit rights to the course and group assignment permission.
	 *
	 * @throws \InvalidArgumentException Editor is outside the course scope.
	 */
	public function assertEditor( CourseDTO $course, int $userId ): void {
		if ( ! $this->canEditAccess( $course, $userId ) ) {
			throw new \InvalidArgumentException( 'Нет права изменять самостоятельный доступ к курсу.' );
		}
	}

	public function canEditAccess( CourseDTO $course, int $userId ): bool {
		return 0 === $this->courses->onlineSource( $course->id )
			&& user_can( $userId, Capability::AssignGroupCourses->value )
			&& ( $this->authorAccess->mode( $course, $userId )?->canEdit() ?? false );
	}

	/** Revision of the fields editable in the course settings, independent of lesson content. */
	public static function settingsRevision( CourseDTO $course ): string {
		return hash( 'sha256', serialize( array( $course->title, $course->status, $course->authorId,
			$course->selfPacedEnabled, $course->audienceSubjectKeys, $course->serviceGroupId, (int) get_post_thumbnail_id( $course->id ) ) ) );
	}

	/** Save an optional access patch and course details in the same transaction. */
	public function save( int $courseId, ?bool $enabled, ?array $audience, int $actorId, callable $saveDetails, ?string $expectedRevision = null ): bool {
		return $this->groups->withSelfPacedLifecycleLock( fn(): bool => $this->saveLocked( $courseId, $enabled, $audience, $actorId, $saveDetails, $expectedRevision ) );
	}

	/** Prepare release delivery within the release transaction; leave enrollment and publication disabled. */
	public function prepareOnlineDeliveryLocked( int $courseId, int $actorId ): int {
		$course = $this->courses->get( $courseId, true );
		if ( ! $course || $this->courses->onlineSource( $courseId ) <= 0 || 'draft' !== $course->status
			|| $course->selfPacedEnabled || ! user_can( $actorId, Capability::AssignGroupCourses->value )
			|| ! ( $this->authorAccess->mode( $course, $actorId )?->canEdit() ?? false ) ) {
			throw new \InvalidArgumentException( 'Нет права подготовить выпуск онлайн-программы.' );
		}
		$problems = $this->guard->onlineProblems( $course );
		if ( $problems ) {
			throw new \InvalidArgumentException( implode( '; ', $problems ) );
		}
		$groupId = $this->ensureServiceGroup( $course );
		$this->assignment->prepareOnlineDelivery( $groupId, $courseId, $actorId );
		$rows = $this->lessons->listByGroup( $groupId, true, true );
		$present = array();
		foreach ( $rows as $row ) {
			if ( 'open' !== $row->visibility || $row->kind->isIndividual() ) {
				throw new \RuntimeException( 'В служебной группе онлайн-программы есть несовместимое занятие.' );
			}
			$present[] = $row->lessonId;
		}
		if ( $course->lessonIds() !== $present || ! $present ) {
			throw new \RuntimeException( 'Программа служебной группы подготовлена не полностью.' );
		}
		$this->courses->saveAccess( $courseId, false, array(), $groupId );
		return $groupId;
	}

	private function saveLocked( int $courseId, ?bool $enabled, ?array $audience, int $actorId, callable $saveDetails, ?string $expectedRevision ): bool {
		$this->subjects->refreshCache();
		$this->periods->refreshCache();
		try {
			return $this->groups->withCourseTransaction(
				$courseId,
				function () use ( $courseId, $enabled, $audience, $actorId, $saveDetails, $expectedRevision ): bool {
					$this->posts->clearCache( $courseId );
					$course = $this->courses->get( $courseId );
					if ( null === $course ) {
						throw new \InvalidArgumentException( 'Курс не найден.' );
					}
					if ( null !== $expectedRevision && ! hash_equals( self::settingsRevision( $course ), $expectedRevision ) ) {
						throw new \InvalidArgumentException( 'Настройки курса изменились в другой вкладке. Закройте настройки, обновите курс и повторите.' );
					}
					if ( null !== $enabled || null !== $audience ) {
						$this->assertEditor( $course, $actorId );
					}
					$settings                          = $course->toArray();
					$settings['self_paced_enabled']    = $enabled ?? $course->selfPacedEnabled;
					$settings['audience_subject_keys'] = $audience ?? $course->audienceSubjectKeys;
					$known                             = array();
					foreach ( $this->subjects->readAll() as $subject ) {
						$known[] = $subject->key;
					}
					foreach ( $settings['audience_subject_keys'] as $key ) {
						if ( ! is_string( $key ) || ! in_array( $key, $known, true ) ) {
							throw new \InvalidArgumentException( 'Выбрано неизвестное направление аудитории.' );
						}
					}
					$settings['audience_subject_keys'] = array_values( array_unique( $settings['audience_subject_keys'] ) );
					$candidate                         = CourseDTO::fromArray( $settings );
					$this->guard->assertCourse( $candidate );
					if ( ! $this->canEditAccess( $course, $actorId ) ) {
						// The caller checks edit rights under this lock. Leave group access untouched.
						if ( ! $saveDetails() ) {
							throw new \RuntimeException( 'Не удалось сохранить параметры курса.' );
						}
						return true;
					}
					$groupId = $course->serviceGroupId;
					if ( $candidate->selfPacedEnabled ) {
						$groupId = $this->ensureServiceGroup( $course );
						$this->assignment->assign( $groupId, $courseId, $actorId, AssignmentPolicy::Append, false, withinCourseTransaction: true );
						$present = array_map( static fn( $row ): int => $row->lessonId, $this->lessons->listByGroup( $groupId ) );
						if ( array_diff( $course->lessonIds(), $present ) ) {
							throw new \RuntimeException( 'Программа служебной группы подготовлена не полностью.' );
						}
					}
					$this->courses->saveAccess( $courseId, $candidate->selfPacedEnabled, $candidate->audienceSubjectKeys, $groupId );
					if ( ! $saveDetails() ) {
						throw new \RuntimeException( 'Не удалось сохранить параметры курса.' );
					}
					return true;
				}
			);
		} finally {
			$this->posts->clearCache( $courseId );
			foreach ( $this->courses->get( $courseId )?->lessonIds() ?? array() as $lessonId ) {
				$this->posts->clearCache( (int) $lessonId );
			}
		}
	}

	/** Resolve or create the shared service group inside the caller’s transaction. */
	private function ensureServiceGroup( CourseDTO $course ): int {
		$courseId = $course->id;
		$groupId = $course->serviceGroupId;
		$group = $this->groups->findBySelfPacedCourse( $courseId );
		if ( null === $group ) {
			if ( $groupId > 0 ) {
				throw new \RuntimeException( 'Нарушена связь служебной группы курса.' );
			}
			$groupId = $this->groups->create(
				array(
					'subject_key'          => $course->subjectKey,
					'academic_period_id'   => $this->periods->getCurrentPeriod()?->id ?? throw new \InvalidArgumentException( 'Не задан текущий учебный период.' ),
					'name'                 => $course->title,
					'access_mode'          => 'open',
					'is_shared'            => 0,
					'meetings'             => '[]',
					'self_paced_course_id' => $courseId,
					'course_id'            => $courseId,
				)
			);
			if ( $groupId < 1 ) {
				throw new \RuntimeException( 'Не удалось создать служебную группу.' );
			}
			$group = $this->groups->findById( $groupId );
		} else {
			if ( $groupId > 0 && $groupId !== (int) $group->id ) {
				throw new \RuntimeException( 'Нарушена обратная связь служебной группы.' );
			}
			$groupId = (int) $group->id;
		}
		if ( ! $group || null !== $group->deleted_at || 'open' !== $group->access_mode
		|| 0 !== (int) $group->is_shared || (int) $group->course_id !== $courseId
		|| (int) $group->self_paced_course_id !== $courseId ) {
			throw new \RuntimeException( 'Служебная группа несовместима с курсом.' );
		}
		return $groupId;
	}
}
