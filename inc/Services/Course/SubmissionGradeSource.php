<?php

declare( strict_types=1 );

namespace Inc\Services\Course;

use Inc\Contracts\GradeSourceInterface;
use Inc\DTO\Course\GradebookEntryDTO;
use Inc\Enums\Course\GradeBadge;
use Inc\Enums\Course\SubmissionStatus;
use Inc\Enums\Course\WorkType;
use Inc\Managers\Course\LessonManager;
use Inc\Managers\Course\WorkManager;
use Inc\Repositories\WPDBRepositories\GroupLessonRepository;
use Inc\Repositories\WPDBRepositories\SubmissionRepository;

class SubmissionGradeSource implements GradeSourceInterface {

	public function __construct(
		private readonly SubmissionRepository  $submissions,
		private readonly GroupLessonRepository $groupLessons,
		private readonly LessonManager         $lessonManager,
		private readonly WorkManager           $works,
	) {}

	public function entriesForGroup( int $groupId ): array {
		return $this->toEntries( $this->submissions->listForGradebookByGroup( $groupId ) );
	}

	public function entriesForGroupLessons( int $groupId, array $lessonIds ): array {
		return $this->toEntries( $this->submissions->listForGradebookByGroupLessons( $groupId, $lessonIds ) );
	}

	public function journalBadges( int $groupId ): array {
		return array_map( static fn( $type ): GradeBadge => GradeBadge::fromWorkType( WorkType::fromValueOrDefault( (string) $type ) ), $this->submissions->gradebookWorkTypes( $groupId ) );
	}

	public function entriesForStudent( int $studentPersonId ): array {
		return $this->toEntries( $this->submissions->listForGradebookByStudent( $studentPersonId ) );
	}

	private function toEntries( array $submissions ): array {
		$entries = array();
		$deliveries = $this->groupLessons->findByIds( array_values( array_unique( array_map( static fn( $sub ): int => $sub->groupLessonId, $submissions ) ) ) );
		$workIds = array_values( array_unique( array_map( static fn( $sub ): int => $sub->workId, $submissions ) ) );
		$this->works->prime( $workIds );
		$titles = array();
		foreach ( $workIds as $id ) {
			$titles[ $id ] = $this->works->get( $id )?->title;
		}
		$fallbackIds = array();
		foreach ( $submissions as $sub ) {
			$gl = $deliveries[ $sub->groupLessonId ] ?? null;
			if ( empty( $titles[ $sub->workId ] ) && $gl?->lessonId ) {
				$fallbackIds[] = $gl->lessonId;
			}
		}
		$topics = $this->lessonManager->topicsByIds( array_values( array_unique( $fallbackIds ) ) );
		foreach ( $submissions as $sub ) {
			$gl = $deliveries[ $sub->groupLessonId ] ?? null;
			// Use a title projection as fallback for deleted works; no lesson step metadata needed.
			$title = ( $titles[ $sub->workId ] ?? '' ) ?: ( ( $topics[ $gl?->lessonId ?? 0 ] ?? '' ) ?: "Работа #{$sub->workId}" );

			// В журнал приходят только агрегатные строки сдачи (репозиторий
			// отсекает per-task по task_id IS NULL): score=correct,
			// max_score=total → показываем дробью. Сдача, которую преподаватель
			// ещё не закрыл (submitted/pending_review), — «На проверке»: как у
			// экзамена ({@see AssessmentGradeSource}), иначе ячейка врала бы
			// готовым результатом.
			$displayType = SubmissionStatus::Graded === $sub->status ? 'fraction' : 'pending';

			$entries[] = new GradebookEntryDTO(
				studentPersonId : $sub->studentPersonId,
				groupId         : $gl ? $gl->groupId : 0,
				sourceType      : 'submission',
				sourceId        : $sub->id,
				title           : $title,
				category        : $sub->workType->value,
				score           : $sub->score,
				maxScore        : $sub->maxScore,
				gradedAt        : $sub->gradedAt ?? $sub->submittedAt,
				displayType     : $displayType,
				groupLessonId   : $sub->groupLessonId,
				badge           : GradeBadge::fromWorkType( $sub->workType ),
				// T12.2 (D13): постоянная метка — сдано после дедлайна работы, зафиксированного на момент сдачи.
				isLate          : $sub->isLate(),
				groupKey        : 'work:' . $sub->workId,
				submittedAt     : $sub->submittedAt,
				durationSec     : $sub->durationSec,
			);
		}
		return $entries;
	}
}
