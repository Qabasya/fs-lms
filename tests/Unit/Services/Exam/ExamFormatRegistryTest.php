<?php declare( strict_types=1 );

namespace Tests\Unit\Services\Exam;

use Inc\DTO\Exam\ExamFormatDTO;
use Inc\Enums\Assessment\AssessmentKind;
use Inc\Enums\Exam\ExamDirection;
use Inc\Services\Exam\ExamFormatRegistry;
use PHPUnit\Framework\TestCase;

class ExamFormatRegistryTest extends TestCase {

	private ExamFormatRegistry $registry;

	protected function setUp(): void {
		parent::setUp();
		$GLOBALS['_fs_test_filter_returns'] = array();
		$this->registry                    = new ExamFormatRegistry();
	}

	public function test_all_returns_formats_keyed_by_kind(): void {
		$formats = [
			new ExamFormatDTO(
				kind          : AssessmentKind::EgeComputer,
				direction     : ExamDirection::Ege,
				unitCount     : 27,
				primaryMax    : 29,
				secondaryMax  : 100,
				gradeMax      : 0,
				durationMinutes: 235,
				scale         : [],
				unitMaxScores : [],
			),
			new ExamFormatDTO(
				kind          : AssessmentKind::OgeComputer,
				direction     : ExamDirection::Oge,
				unitCount     : 16,
				primaryMax    : 21,
				secondaryMax  : null,
				gradeMax      : 5,
				durationMinutes: 150,
				scale         : [],
				unitMaxScores : [],
			),
		];

		$GLOBALS['_fs_test_filter_returns']['fs_lms_exam_formats'] = $formats;

		$all = $this->registry->all();

		$this->assertCount( 2, $all );
		$this->assertArrayHasKey( 'ege_computer', $all );
		$this->assertArrayHasKey( 'oge_computer', $all );
	}

	public function test_all_ignores_non_dto_values(): void {
		$GLOBALS['_fs_test_filter_returns']['fs_lms_exam_formats'] = [
			'x',
			[],
			new ExamFormatDTO(
				kind          : AssessmentKind::EgeComputer,
				direction     : ExamDirection::Ege,
				unitCount     : 27,
				primaryMax    : 29,
				secondaryMax  : 100,
				gradeMax      : 0,
				durationMinutes: 235,
				scale         : [],
				unitMaxScores : [],
			),
		];

		$all = $this->registry->all();

		$this->assertCount( 1, $all );
	}

	public function test_unit_count_is_zero_when_module_disabled(): void {
		$count = $this->registry->unitCount( AssessmentKind::EgeComputer );

		$this->assertSame( 0, $count );
	}

	public function test_for_direction_filters_by_direction(): void {
		$formats = [
			new ExamFormatDTO(
				kind          : AssessmentKind::EgeComputer,
				direction     : ExamDirection::Ege,
				unitCount     : 27,
				primaryMax    : 29,
				secondaryMax  : 100,
				gradeMax      : 0,
				durationMinutes: 235,
				scale         : [],
				unitMaxScores : [],
			),
			new ExamFormatDTO(
				kind          : AssessmentKind::OgeComputer,
				direction     : ExamDirection::Oge,
				unitCount     : 16,
				primaryMax    : 21,
				secondaryMax  : null,
				gradeMax      : 5,
				durationMinutes: 150,
				scale         : [],
				unitMaxScores : [],
			),
		];

		$GLOBALS['_fs_test_filter_returns']['fs_lms_exam_formats'] = $formats;

		$egeFormats = $this->registry->forDirection( ExamDirection::Ege );

		$this->assertCount( 1, $egeFormats );
		$this->assertSame( ExamDirection::Ege, $egeFormats[0]->direction );
	}
	public function test_paper_format_requires_confirmed_year_and_full_monotonic_scale(): void {
		$kind = AssessmentKind::EgeMathPaper;
		$filter = \Inc\Services\Exam\PaperMathExamConfig::SCALE_FILTER;
		self::assertNull( $this->registry->for( $kind ) );
		// Synthetic scale for testing only, not a real conversion table.
		$scale = array_map( static fn ( int $score ): int => (int) floor( $score * 100 / 32 ), range( 0, 32 ) );
		$GLOBALS['_fs_test_filter_returns'][$filter] = array( 'year' => 2026, 'scale' => $scale );
		self::assertNull( $this->registry->for( $kind ) );
		$broken = $scale;
		unset( $broken[7] );
		$GLOBALS['_fs_test_filter_returns'][$filter] = array( 'year' => 2027, 'scale' => $broken );
		self::assertNull( $this->registry->for( $kind ) );
		$GLOBALS['_fs_test_filter_returns'][$filter] = array( 'year' => 2027, 'scale' => $scale );
		$format = $this->registry->for( $kind );
		self::assertNotNull( $format );
		self::assertSame( 19, $format->unitCount );
		self::assertSame( 32, $format->primaryMax );
		self::assertSame( 32, array_sum( $format->unitMaxScores ) );
		self::assertSame( 235, $format->durationMinutes );
		self::assertSame( 100, $format->translate( 32 ) );
		unset( $GLOBALS['_fs_test_filter_returns'][$filter] );
	}

	public function test_test_environment_has_explicit_synthetic_scale_and_allows_hybrid_start(): void {
		$config = $this->createStub( \Inc\Services\Shared\PluginConfig::class );
		$config->method( 'isTestEnv' )->willReturn( true );
		$registry = new ExamFormatRegistry( new \Inc\Services\Exam\PaperMathExamConfig( $config ) );
		$format = $registry->for( AssessmentKind::EgeMathPaper );
		self::assertTrue( $format->testScale );
		self::assertSame( range( 0, 32 ), array_keys( $format->scale ) );
		self::assertSame( 100, $format->translate( 32 ) );
		self::assertTrue( $registry->canConductHybrid( AssessmentKind::EgeMathPaper ) );
		self::assertFalse( $this->registry->canConductHybrid( AssessmentKind::EgeMathPaper ) );
	}
}
