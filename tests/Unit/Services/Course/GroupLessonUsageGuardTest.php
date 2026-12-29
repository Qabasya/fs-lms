<?php

declare( strict_types=1 );

namespace Unit\Services\Course;

use Inc\Repositories\WPDBRepositories\AssessmentAttemptRepository;
use Inc\Repositories\WPDBRepositories\AttendanceRepository;
use Inc\Repositories\WPDBRepositories\LessonProgressRepository;
use Inc\Repositories\WPDBRepositories\SubmissionRepository;
use Inc\Repositories\WPDBRepositories\TaskAttemptRepository;
use Inc\Services\Course\GroupLessonUsageGuard;
use PHPUnit\Framework\TestCase;

class GroupLessonUsageGuardTest extends TestCase {
	public function test_assessment_attempt_alone_protects_lesson_from_replacement_and_removal(): void {
		$assessments = $this->createMock( AssessmentAttemptRepository::class );
		$assessments->method( 'hasAnyByGroupLesson' )->willReturnMap( array( array( 101, true ), array( 102, false ) ) );
		$guard = new GroupLessonUsageGuard(
			$this->createStub( LessonProgressRepository::class ),
			$this->createStub( AttendanceRepository::class ),
			$this->createStub( SubmissionRepository::class ),
			$this->createStub( TaskAttemptRepository::class ),
			$assessments,
		);
		self::assertTrue( $guard->hasEngagement( 101 ) );
		self::assertTrue( $guard->hasLearningData( 101 ) );
		self::assertFalse( $guard->isSafeToRemove( 101 ) );
		self::assertFalse( $guard->hasLearningData( 102 ) );
		self::assertTrue( $guard->isSafeToRemove( 102 ) );
	}
}
