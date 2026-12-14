<?php

declare( strict_types=1 );

namespace Inc\Services\Exam;

use Inc\DTO\Exam\ExamFormatDTO;
use Inc\Enums\Assessment\AssessmentKind;
use Inc\Enums\Exam\ExamDirection;
use Inc\Services\Shared\PluginConfig;

/** Structure of the approved 2027 profile mathematics exam; conversion is independently configured. */
class PaperMathExamConfig {
	public const AssessmentKind KIND = AssessmentKind::EgeMathPaper;
	public const bool REQUIRES_PDF = true;
	public const bool REQUIRES_APPROVAL = true;
	public const int YEAR = 2027;
	public const int DURATION = 235;
	public const int UNIT_COUNT = 19;
	public const int PRIMARY_MAX = 32;
	public const int SECONDARY_MAX = 100;
	public const string SCALE_FILTER = 'fs_lms_paper_math_score_scale';

	public function __construct( private readonly ?PluginConfig $config = null ) {}

	public function testMode(): bool {
		return ( $this->config?->isTestEnv() ?? false )
			|| ( function_exists( 'wp_get_environment_type' ) && in_array( wp_get_environment_type(), array( 'local', 'development' ), true ) );
	}

	/** @return list<int> */
	public function onlineNumbers(): array {
		return range( 1, 12 );
	}

	public function unitMaxScores(): array {
		return array_fill( 1, 12, 1 ) + array( 13 => 2, 14 => 3, 15 => 2, 16 => 2, 17 => 3, 18 => 4, 19 => 4 );
	}

	/** The approved year's complete monotonic integer scale is mandatory, with no fallback to informatics. */
	public function format(): ?ExamFormatDTO {
		$config = apply_filters( self::SCALE_FILTER, null );
		$test = null === $config && $this->testMode();
		if ( $test ) {
			$config = array( 'year' => self::YEAR, 'scale' => array_map(
				static fn ( int $score ): int => (int) round( $score * self::SECONDARY_MAX / self::PRIMARY_MAX ),
				range( 0, self::PRIMARY_MAX )
			) );
		}
		if ( ! is_array( $config ) || self::YEAR !== ( $config['year'] ?? null ) || ! is_array( $config['scale'] ?? null ) ) {
			return null;
		}
		$scale = $config['scale'];
		ksort( $scale, SORT_NUMERIC );
		if ( array_keys( $scale ) !== range( 0, self::PRIMARY_MAX ) || 0 !== $scale[0] || self::SECONDARY_MAX !== $scale[self::PRIMARY_MAX] ) {
			return null;
		}
		$previous = 0;
		foreach ( $scale as $score ) {
			if ( ! is_int( $score ) || $score < $previous || $score > self::SECONDARY_MAX ) {
				return null;
			}
			$previous = $score;
		}
		return new ExamFormatDTO(
			kind: self::KIND,
			direction: ExamDirection::Ege,
			unitCount: self::UNIT_COUNT,
			primaryMax: self::PRIMARY_MAX,
			secondaryMax: self::SECONDARY_MAX,
			gradeMax: 0,
			durationMinutes: self::DURATION,
			scale: $scale,
			unitMaxScores: $this->unitMaxScores(),
			testScale: $test,
		);
	}
}
