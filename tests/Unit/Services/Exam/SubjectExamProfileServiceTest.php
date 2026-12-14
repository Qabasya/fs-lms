<?php

declare( strict_types=1 );

namespace Tests\Unit\Services\Exam;

use Inc\DTO\Subject\SubjectDTO;
use Inc\Enums\Assessment\AssessmentKind;
use Inc\Enums\Exam\ExamDirection;
use Inc\Repositories\OptionsRepositories\SubjectRepository;
use Inc\Services\Exam\ExamFormatRegistry;
use Inc\Services\Exam\PaperMathExamConfig;
use Inc\Services\Exam\SubjectExamProfileService;
use PHPUnit\Framework\TestCase;

class SubjectExamProfileServiceTest extends TestCase {
	public function test_two_subjects_share_kind_but_never_structure_or_scale(): void {
		$profiles = new SubjectExamProfileService();
		$russian = $profiles->parse( 'ege', 2027, 210, "текст 2\nбумага 3", '0 20 40 60 80 100', 'rus_ege', true );
		$physics = $profiles->parse( 'ege', 2027, 180, "число 1\nчисло 1", '0 55 100', 'phys_ege', true );
		$repository = $this->createStub( SubjectRepository::class );
		$repository->method( 'getByKey' )->willReturnMap( array(
			array( 'rus_ege', new SubjectDTO( 'rus_ege', 'Русский язык', examProfile: $russian ) ),
			array( 'phys_ege', new SubjectDTO( 'phys_ege', 'Физика', examProfile: $physics ) ),
		) );
		$registry = new ExamFormatRegistry( new PaperMathExamConfig(), $repository, $profiles );
		$kind = AssessmentKind::EgeHybrid;
		self::assertSame( array( 'control', 'ege_hybrid' ), array_column( $registry->optionsForSubject( 'rus_ege' ), 'value' ) );
		self::assertSame( array( 'Контрольная', 'ЕГЭ' ), array_column( $registry->optionsForSubject( 'rus_ege' ), 'label' ) );
		self::assertSame( array( 1 => 2, 2 => 3 ), $registry->hybridStructure( $kind, 'rus_ege' )['maxima'] );
		self::assertSame( array( 1 => 'text', 2 => 'paper' ), $registry->hybridStructure( $kind, 'rus_ege' )['modes'] );
		self::assertTrue( $registry->hybridStructure( $kind, 'rus_ege' )['requires_pdf'] );
		self::assertFalse( $registry->hybridStructure( $kind, 'phys_ege' )['requires_pdf'] );
		self::assertSame( 40, $registry->for( $kind, 'rus_ege' )->translate( 2 ) );
		self::assertSame( 100, $registry->for( $kind, 'phys_ege' )->translate( 2 ) );
		self::assertSame( 180, $registry->for( $kind, 'phys_ege' )->durationMinutes );
		self::assertTrue( $registry->canConductHybrid( $kind, 'rus_ege' ) );
		self::assertNull( $registry->for( $kind, 'unknown' ) );
		self::assertSame( array( 'control', 'ege_math_paper' ), array_column( $registry->optionsForSubject( 'math_ege' ), 'value' ) );
		self::assertSame( array( 'control', 'ege_computer' ), array_column( $registry->optionsForSubject( 'inf_ege' ), 'value' ) );
		self::assertSame( array( 'control' ), array_column( $registry->optionsForSubject( 'unknown' ), 'value' ) );
		self::assertSame( $russian, SubjectDTO::fromArray( ( new SubjectDTO( 'rus_ege', 'Русский', examProfile: $russian ) )->toArray() )->examProfile );
	}

	public function test_oge_and_import_require_explicit_approval(): void {
		$profiles = new SubjectExamProfileService();
		$profile = $profiles->parse( 'oge', 2027, 120, "текст 1\nбумага 3", '2 2 3 4 5', 'rus_oge', true );
		$repository = $this->createStub( SubjectRepository::class );
		$repository->method( 'getByKey' )->willReturn( new SubjectDTO( 'rus_oge', 'Русский', examProfile: $profiles->imported( $profile, 'rus_oge' ) ) );
		$registry = new ExamFormatRegistry( new PaperMathExamConfig(), $repository, $profiles );
		$format = $registry->for( AssessmentKind::OgeHybrid, 'rus_oge' );
		self::assertSame( ExamDirection::Oge, $format->direction );
		self::assertSame( 5, $format->gradeMax );
		self::assertSame( 3, $format->translate( 2 ) );
		self::assertFalse( $registry->canConductHybrid( AssessmentKind::OgeHybrid, 'rus_oge' ) );
	}

	public function test_changed_template_requires_review_of_saved_structure(): void {
		$templates = $this->createStub( \Inc\Repositories\OptionsRepositories\MetaBoxRepository::class );
		$templates->method( 'getAssignment' )->willReturn( new \Inc\DTO\Task\TaskTemplateAssignmentDTO( 'physics', '1', 'file_answer_task' ) );
		$profiles = new SubjectExamProfileService( templates: $templates );
		$profile = $profiles->parse( 'ege', 2027, 180, 'число 1', '', 'physics' );
		$this->expectExceptionMessage( 'Изменился шаблон задания №1' );
		$profiles->checkAssignments( 'physics', $profile );
	}

	public function test_cannot_enable_unapproved_scale(): void {
		$this->expectException( \InvalidArgumentException::class );
		( new SubjectExamProfileService() )->parse( 'ege', 2027, 210, 'текст 1', '', 'rus_ege', true );
	}

	public function test_rejects_invalid_scale(): void {
		$this->expectException( \InvalidArgumentException::class );
		( new SubjectExamProfileService() )->parse( 'ege', 2027, 210, 'текст 2', '0 100 80', 'rus_ege' );
	}
}
