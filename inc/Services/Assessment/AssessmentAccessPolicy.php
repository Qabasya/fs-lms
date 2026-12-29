<?php

declare( strict_types=1 );

namespace Inc\Services\Assessment;

use Inc\DTO\Course\GroupLessonDTO;
use Inc\Enums\Enrollment\EnrollmentStatus;
use Inc\Managers\Course\LessonManager;
use Inc\Repositories\WPDBRepositories\GroupLessonRepository;
use Inc\Repositories\WPDBRepositories\StudentRecordRepository;
use Inc\Services\Course\CoursePreviewAccessGuard;
use Inc\Services\Course\LessonAccessPolicy;

/**
 * Авторизация доступа к контрольной (Bugfix #5).
 *
 * Контрольная отдаётся публичным singular-пермалинком (плеер экзамена живёт на
 * нём), поэтому доступ нельзя оставлять открытым. Ученик вправе видеть и сдавать
 * контрольную только если он зачислен в группу, чей курс содержит урок со ссылкой
 * на эту контрольную, и сам урок ему доступен (делегируем в {@see LessonAccessPolicy}).
 *
 * @package Inc\Services\Assessment
 */
class AssessmentAccessPolicy {

	public function __construct(
		private readonly StudentRecordRepository  $studentRecords,
		private readonly GroupLessonRepository    $groupLessons,
		private readonly LessonManager            $lessons,
		private readonly LessonAccessPolicy       $lessonAccess,
		private readonly CoursePreviewAccessGuard $previewAccess,
	) {}

	/**
	 * Может ли ученик открыть/сдавать контрольную.
	 *
	 * @param int $studentPersonId Person-id ученика.
	 * @param int $assessmentId    ID поста контрольной.
	 */
	public function canAccess( int $studentPersonId, int $assessmentId ): bool {
		return null !== $this->resolveAccessibleLesson( $studentPersonId, $assessmentId );
	}

	/**
	 * Занятие, через которое ученику разрешена эта контрольная.
	 *
	 * Проверка доступа и так перебирает занятия — возвращаем найденное, чтобы
	 * попытку было к чему привязать, когда ученик пришёл по прямому пермалинку
	 * (закладка, возврат к активной попытке), а не из плеера с `?from_gl=`.
	 *
	 * Контрольная может стоять в нескольких занятиях (повтор темы, вторая
	 * группа) — берём самое позднее по дате: оно и есть «текущее» для ученика.
	 * Занятия без даты уступают датированным.
	 *
	 * @param int $studentPersonId Person-id ученика.
	 * @param int $assessmentId    ID поста контрольной.
	 */
	public function resolveAccessibleLesson( int $studentPersonId, int $assessmentId, bool $forStart = false, ?int $preferredLesson = null, ?int $preferredGroup = null ): ?GroupLessonDTO {
		if ( $studentPersonId <= 0 || $assessmentId <= 0 ) {
			return null;
		}

		// Группы ученика (любой статус — финальное решение за LessonAccessPolicy::canRead,
		// который учитывает статус/видимость/даты/ретеншн).
		$groupIds = array();
		foreach ( $this->studentRecords->findByStudent( $studentPersonId ) as $record ) {
			if ( $forStart && EnrollmentStatus::Transferred === $record->status ) {
				continue;
			}
			$groupIds[ $record->groupId ] = true;
		}

		$best = null;
		$groupBest = null;

		foreach ( array_keys( $groupIds ) as $groupId ) {
			foreach ( $this->groupLessons->listByGroup( $groupId ) as $groupLesson ) {
				if ( null === $groupLesson->lessonId ) {
					continue;
				}
				$lesson = $this->lessons->get( $groupLesson->lessonId );
				if ( null === $lesson || ! in_array( $assessmentId, $lesson->assessmentIds(), true ) ) {
					continue;
				}
				if ( ! $this->lessonAccess->canRead( $studentPersonId, $groupLesson->id ) ) {
					continue;
				}

				if ( $preferredLesson === $groupLesson->id ) {
					return $groupLesson;
				}
				if ( $preferredGroup === $groupLesson->groupId ) {
					$groupBest = $this->later( $groupBest, $groupLesson );
				}
				$best = $this->later( $best, $groupLesson );
			}
		}

		return $groupBest ?? $best;
	}

	/** Preview uses the same object-level scope as dry-run checks. */
	public function canPreview( int $wpUserId, int $assessmentId ): bool {
		return $this->previewAccess->canPreviewMaterial( $wpUserId, $assessmentId, 'assessment' );
	}

	/**
	 * Из двух доступных занятий — то, что позже по расписанию.
	 */
	private function later( ?GroupLessonDTO $current, GroupLessonDTO $candidate ): GroupLessonDTO {
		if ( null === $current ) {
			return $candidate;
		}

		$currentAt   = (string) ( $current->scheduledAt ?? '' );
		$candidateAt = (string) ( $candidate->scheduledAt ?? '' );

		return $candidateAt > $currentAt ? $candidate : $current;
	}
}
