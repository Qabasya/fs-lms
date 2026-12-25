<?php

declare( strict_types=1 );

namespace Inc\Services\Course;

use Inc\DTO\Course\GradebookEntryDTO;

class GradebookService {

	public function __construct(
		private readonly GradeSourceRegistry $sources,
	) {}

	/** @return GradebookEntryDTO[] */
	public function forGroup( int $groupId ): array {
		$entries = array();
		foreach ( $this->sources->all() as $source ) {
			array_push( $entries, ...$source->entriesForGroup( $groupId ) );
		}
		return $entries;
	}

	/** @return GradebookEntryDTO[] */
	public function forGroupLessons( int $groupId, array $lessonIds ): array {
		if ( array() === $lessonIds ) { return array(); }
		$entries = array();
		foreach ( $this->sources->all() as $source ) {
			array_push( $entries, ...$source->entriesForGroupLessons( $groupId, $lessonIds ) );
		}
		return $entries;
	}

	/** Group-wide filter remains identical regardless of the visible month. */
	public function journalBadges( int $groupId ): array {
		$badges = array();
		foreach ( $this->sources->all() as $source ) {
			foreach ( $source->journalBadges( $groupId ) as $badge ) { $badges[ $badge->badge() ] = true; }
		}
		return $badges;
	}

	/** @return GradebookEntryDTO[] */
	public function forStudent( int $studentPersonId ): array {
		$entries = array();
		foreach ( $this->sources->all() as $source ) {
			array_push( $entries, ...$source->entriesForStudent( $studentPersonId ) );
		}
		return $entries;
	}
}
