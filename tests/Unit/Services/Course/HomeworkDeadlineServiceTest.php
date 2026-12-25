<?php

declare( strict_types=1 );

namespace Unit\Services\Course;

use Inc\DTO\Course\GroupLessonDTO;
use Inc\Enums\Course\LessonStatus;
use Inc\Repositories\WPDBRepositories\GroupLessonRepository;
use Inc\Services\Course\EffectiveWorksResolver;
use Inc\Services\Course\HomeworkDeadlineService;
use Inc\Services\Course\LessonVisibilityService;
use PHPUnit\Framework\TestCase;

final class HomeworkDeadlineServiceTest extends TestCase {

	public function test_next_lesson_search_matches_linear_reference_in_mixed_groups(): void {
		$service = new HomeworkDeadlineService( $this->createStub( EffectiveWorksResolver::class ), $this->createStub( LessonVisibilityService::class ), $this->createStub( GroupLessonRepository::class ) );
		$rows = array();
		for ( $i = 1; $i <= 120; ++$i ) {
			$date = ( new \DateTimeImmutable( '2026-09-01 10:00:00' ) )->modify( '+' . ( intdiv( $i, 4 ) ) . ' days' )->format( 'Y-m-d H:i:s' );
			$rows[] = GroupLessonDTO::fromArray( array(
				'id' => $i, 'group_id' => 1 + $i % 3, 'position' => $i,
				'scheduled_at' => 7 === $i % 11 ? null : $date,
				'kind' => 0 === $i % 7 ? 'individual' : 'group',
				'status' => 0 === $i % 5 ? 'cancelled' : ( 0 === $i % 11 ? 'moved' : 'scheduled' ),
			) );
		}
		$rows = array_reverse( $rows );
		$expected = array();
		foreach ( $rows as $row ) {
			if ( ! $row->scheduledAt ) {
				continue;
			}
			foreach ( $rows as $candidate ) {
				if ( $row->groupId !== $candidate->groupId || $candidate->kind->isIndividual() || ! $candidate->scheduledAt
					|| $candidate->scheduledAt <= $row->scheduledAt || LessonStatus::fromValueOrDefault( $candidate->status )->freesSlot() ) {
					continue;
				}
				if ( ! isset( $expected[ $row->id ] ) || $candidate->scheduledAt < $expected[ $row->id ] ) {
					$expected[ $row->id ] = $candidate->scheduledAt;
				}
			}
		}
		self::assertSame( $expected, $service->nextLessonStarts( $rows ) );
	}
}
