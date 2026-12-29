<?php

declare( strict_types=1 );

namespace Tests\Unit\Services\Exam;

use Inc\DTO\Assessment\AssessmentDTO;
use Inc\Enums\Assessment\AssessmentKind;
use Inc\Enums\Assessment\ScoringPolicy;
use Inc\Managers\Assessment\AssessmentManager;
use Inc\Managers\Wp\PostManager;
use Inc\Services\Assessment\EgeCompletenessChecker;
use Inc\Services\Course\CourseAuthorAccessService;
use Inc\Services\Course\CourseMaterialAccessService;
use Inc\Services\Course\LessonAuthoringService;
use Inc\Services\Exam\ExamFormatRegistry;
use Inc\Services\Exam\ExamVariantAuthoringService;
use Inc\Services\Exam\ExamVariantGuard;
use Inc\Services\Exam\ExamVariantPolicy;
use PHPUnit\Framework\TestCase;

class ExamVariantAuthoringServiceTest extends TestCase {
	private function service( bool $author, bool $frozen, AssessmentKind $kind, ?string $publishError = null ): ExamVariantAuthoringService {
		$assessment = new AssessmentDTO( 42, 'inf_ege', 'Вариант', array( 7 ), 235, 1, 0, ScoringPolicy::Highest, 'draft', $kind, array(), array() );
		$manager = $this->createStub( AssessmentManager::class );
		$manager->method( 'get' )->willReturn( $assessment );
		$posts = $this->createMock( PostManager::class );
		$posts->expects( self::never() )->method( 'update' );
		$authors = $this->createStub( CourseAuthorAccessService::class );
		$authors->method( 'eligibleAuthor' )->willReturn( $author );
		$materials = $this->createStub( CourseMaterialAccessService::class );
		$materials->method( 'canReadMaterial' )->willReturn( true );
		$materials->method( 'canEditMaterial' )->willReturn( true );
		$guard = $this->createStub( ExamVariantGuard::class );
		$guard->method( 'isAssessmentFrozen' )->willReturn( $frozen );
		$policy = $this->createStub( ExamVariantPolicy::class );
		$policy->method( 'check' )->willReturn( $publishError );
		return new ExamVariantAuthoringService( $manager, $posts, $authors, $materials, $this->createStub( LessonAuthoringService::class ), $this->createStub( ExamFormatRegistry::class ), $policy, $guard, $this->createStub( EgeCompletenessChecker::class ), $this->createStub( \Inc\Managers\Wp\TermManager::class ) );
	}

	public function test_non_methodist_cannot_read_the_catalog(): void {
		$this->expectException( \DomainException::class );
		$this->expectExceptionMessage( 'Создание вариантов доступно методисту.' );
		$this->service( false, false, AssessmentKind::EgeComputer )->catalog( 3, 'inf_ege' );
	}

	public function test_frozen_variant_rejects_changes(): void {
		$this->expectException( \DomainException::class );
		$this->expectExceptionMessage( 'Вариант доступен только для чтения.' );
		$this->service( true, true, AssessmentKind::EgeComputer )->save( 3, 42, 'Изменено', false );
	}

	public function test_control_work_cannot_be_published_as_exam(): void {
		$this->expectException( \DomainException::class );
		$this->expectExceptionMessage( 'Вариант недоступен.' );
		$this->service( true, false, AssessmentKind::Control )->save( 3, 42, 'Изменено', true );
	}

	public function test_invalid_variant_cannot_be_published(): void {
		$this->expectException( \DomainException::class );
		$this->expectExceptionMessage( 'В варианте нет заданий.' );
		$this->service( true, false, AssessmentKind::EgeComputer, 'В варианте нет заданий.' )->save( 3, 42, 'Изменено', true );
	}
}
