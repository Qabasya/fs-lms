<?php
/**
 * Принимает типизированные шкалы через фильтр плагина и выбирает их по виду экзамена.
 *
 * @package FS_LMS
 */

declare( strict_types=1 );

namespace Inc\Services\Exam;

use Inc\DTO\Exam\ExamFormatDTO;
use Inc\Enums\Assessment\AssessmentKind;
use Inc\Enums\Exam\ExamDirection;
use Inc\Enums\Exam\ExamAnswerMode;

/** Принимает типизированные шкалы через фильтр плагина и выбирает их по виду экзамена. */
class ExamFormatRegistry {
	public const string FILTER = 'fs_lms_exam_formats';

	public function __construct(
		private readonly PaperMathExamConfig $paperMath = new PaperMathExamConfig(),
		private readonly \Inc\Repositories\OptionsRepositories\SubjectRepository $subjects = new \Inc\Repositories\OptionsRepositories\SubjectRepository(),
		private readonly SubjectExamProfileService $profiles = new SubjectExamProfileService(),
	) {}

	public function profile( string $subject ): array {
		return $this->subjects->getByKey( $subject )?->examProfile ?? $this->profiles->defaults( $subject );
	}

	/** Предмет участвует в экзаменах, когда в его настройках выбран формат. */
	public function supportsSubject( string $subject ): bool {
		$kind = AssessmentKind::tryFrom( $this->profile( $subject )['kind'] ?? '' );
		return $kind?->isExam() ?? false;
	}

	public function optionsForSubject( string $subject, ?AssessmentKind $current = null ): array {
		$options = array( array( 'value' => AssessmentKind::Control->value, 'label' => AssessmentKind::Control->label() ) );
		$kind = AssessmentKind::tryFrom( $this->profile( $subject )['kind'] ?? '' );
		foreach ( array_unique( array_filter( array( $kind?->value, $current?->value ) ) ) as $value ) {
			$item = AssessmentKind::from( $value );
			if ( $item->isExam() ) {
				$options[] = array( 'value' => $value, 'label' => $item === $kind ? $item->publicLabel() : $item->label() . ' (прежний формат)' );
			}
		}
		return $options;
	}

	public function testMode(): bool {
		return $this->paperMath->testMode();
	}

	public function canConductHybrid( AssessmentKind $kind, string $subject = '' ): bool {
		$format = $this->for( $kind, $subject );
		return $kind->isHybridExam() && null !== $format && ( $this->testMode() || ( ! $format->testScale && ! empty( $this->profile( $subject )['enabled'] ) ) );
	}

	private function hybridProfile( AssessmentKind $kind, string $subject ): array {
		$profile = '' === $subject ? array() : $this->profile( $subject );
		if ( ! $profile && AssessmentKind::EgeMathPaper === $kind ) {
			return $this->profiles->defaults( 'math_ege' );
		}
		if ( ( $profile['kind'] ?? '' ) !== $kind->value || ! $kind->isHybridExam() ) {
			throw new \InvalidArgumentException( 'Нет конфигурации экзамена для предмета.' );
		}
		return $profile;
	}

	public function checkAssignments( AssessmentKind $kind, string $subject ): void {
		$this->profiles->checkAssignments( $subject, $this->hybridProfile( $kind, $subject ) );
	}

	public function hybridStructure( AssessmentKind $kind, string $subject = '' ): array {
		$profile = $this->hybridProfile( $kind, $subject );
		$maxima = $modes = $online = array();
		foreach ( $profile['units'] as $i => $unit ) {
			$number = $i + 1;
			$maxima[$number] = $unit['max'];
			$modes[$number] = $unit['mode'];
			if ( ExamAnswerMode::Paper->value !== $unit['mode'] ) {
				$online[] = $number;
			}
		}
		return array(
			'maxima' => $maxima, 'modes' => $modes, 'online' => $online, 'year' => $profile['year'],
			'requires_pdf' => count( $online ) !== count( $maxima ), 'requires_approval' => true,
		);
	}

	private function configuredFormat( AssessmentKind $kind, string $subject ): ?ExamFormatDTO {
		try {
			$profile = $this->hybridProfile( $kind, $subject );
			$structure = $this->hybridStructure( $kind, $subject );
		} catch ( \InvalidArgumentException ) {
			return null;
		}
		if ( AssessmentKind::EgeMathPaper === $kind && $profile === $this->profiles->defaults( 'math_ege' ) ) {
			return $this->paperMath->format();
		}
		$max = array_sum( $structure['maxima'] );
		if ( $max < 1 ) {
			return null;
		}
		$oge = ExamDirection::Oge === $kind->examDirection();
		$scale = $profile['scale'];
		$test = ! $scale && $this->testMode();
		if ( $test ) {
			$scale = array_map( static fn ( int $score ): int => $oge ? 2 + (int) floor( 3 * $score / $max ) : (int) round( 100 * $score / $max ), range( 0, $max ) );
		}
		if ( array_keys( $scale ) !== range( 0, $max ) ) {
			return null;
		}
		return new ExamFormatDTO( $kind, $kind->examDirection(), count( $structure['maxima'] ), $max, $oge ? null : 100, $oge ? 5 : 0, $profile['duration'], $scale, $structure['maxima'], $test );
	}

	/**
	 * Принимает только ExamFormatDTO из фильтра; последний формат вида заменяет предыдущий.
	 *
	 * @return array<string, ExamFormatDTO>
	 */
	public function all(): array {
		$formats = (array) apply_filters( self::FILTER, array() );
		$result  = array();

		foreach ( $formats as $format ) {
			if ( $format instanceof ExamFormatDTO && ! $format->kind->isHybridExam() ) {
				$result[ $format->kind->value ] = $format;
			}
		}

		$legacy = $this->paperMath->format();
		if ( null !== $legacy ) {
			$result[$legacy->kind->value] = $legacy;
		}
		return $result;
	}

	/**
	 * Шкала выбранного вида экзамена; null, если провайдер её не зарегистрировал.
	 */
	public function for( AssessmentKind $kind, string $subject = '' ): ?ExamFormatDTO {
		if ( $kind->isHybridExam() && '' !== $subject ) {
			return $this->configuredFormat( $kind, $subject );
		}
		$all = $this->all();
		return $all[ $kind->value ] ?? null;
	}

	/**
	 * Число единиц шкалы; незарегистрированный вид даёт ноль.
	 */
	public function unitCount( AssessmentKind $kind, string $subject = '' ): int {
		$format = $this->for( $kind, $subject );
		return $format->unitCount ?? 0;
	}

	/**
	 * Шкалы направления в порядке регистрации.
	 *
	 * @return list<ExamFormatDTO>
	 */
	public function forDirection( ExamDirection $direction ): array {
		$result = array();

		foreach ( $this->all() as $format ) {
			if ( $format->direction === $direction ) {
				$result[] = $format;
			}
		}

		return $result;
	}
}
