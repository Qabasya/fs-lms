<?php

declare( strict_types=1 );

namespace Inc\Enums\Assessment;

enum AssessmentKind: string {

	case Control     = 'control';
	case EgeComputer = 'ege_computer';
	case OgeComputer = 'oge_computer';
	case EgeMathPaper = 'ege_math_paper'; // legacy execution key
	case EgeHybrid = 'ege_hybrid';
	case OgeHybrid = 'oge_hybrid';

	public function label(): string {
		return match ( $this ) {
			self::Control     => 'Контрольная',
			self::EgeComputer => 'Компьютерный ЕГЭ',
			self::OgeComputer => 'Компьютерный ОГЭ',
			self::EgeMathPaper, self::EgeHybrid => 'ЕГЭ',
			self::OgeHybrid => 'ОГЭ',
		};
	}

	/** Активная попытка блокирует весь контент ученика. */
	public function locksContent(): bool {
		return ! $this->isHybridExam();
	}

	/** Каждое задание имеет собственный балл (task_points); для Control вес = 1 имплицитно. */
	public function usesWeightedScore(): bool {
		return $this->isExam();
	}

	/**
	 * Станция-эмулятор реального экзамена: время, лимит попыток, шкала перевода
	 * баллов и вступительный экран заданы module-level конфигом
	 * ({@see \Inc\Modules\EgeComputer}), а не полями конкретного поста.
	 */
	public function isStation(): bool {
		return match ( $this ) {
			self::EgeComputer, self::OgeComputer => true,
			default                              => false,
		};
	}

	public static function fromSnapshot( ?array $snapshot ): ?self {
		$kind = $snapshot['kind'] ?? null;
		return is_string( $kind ) ? self::tryFrom( $kind ) : null;
	}

	public function isHybridExam(): bool {
		return in_array( $this, array( self::EgeMathPaper, self::EgeHybrid, self::OgeHybrid ), true );
	}

	/** Тип экзамена независимо от механики проведения. */
	public function examDirection(): ?\Inc\Enums\Exam\ExamDirection {
		return match ( $this ) {
			self::Control => null,
			self::OgeComputer, self::OgeHybrid => \Inc\Enums\Exam\ExamDirection::Oge,
			default => \Inc\Enums\Exam\ExamDirection::Ege,
		};
	}

	public function publicLabel(): string {
		return $this->examDirection()?->label() ?? $this->label();
	}

	public function isExam(): bool {
		return $this->isStation() || $this->isHybridExam();
	}

	/**
	 * Бинарное оценивание «верно/неверно»: каждое задание весит ровно 1 балл
	 * (max = 1), частичный балл и критерии игнорируются (D16.1). Только для
	 * Control; ЕГЭ/КЕГЭ используют взвешенный балл (см. {@see usesWeightedScore()}).
	 */
	public function binaryScoring(): bool {
		return match ( $this ) {
			self::Control => true,
			default       => false,
		};
	}

	/** Первичный балл переводится во вторичный по score_map работы. */
	public function needsSecondaryScore(): bool {
		return $this->isExam();
	}

	/** Составные шаблоны (ThreeInOne) разворачиваются в отдельно оцениваемые элементы. */
	public function expandsComposites(): bool {
		return match ( $this ) {
			self::EgeComputer, self::OgeComputer => true,
			default                      => false,
		};
	}

	/**
	 * Задания с одним номером — одна единица зачёта (три №14 дают как одно, верны
	 * все три — полный балл, иначе 0): так считает реальная станция КЕГЭ, максимум
	 * работы при этом остаётся 29 ({@see \Inc\Services\Assessment\ScoringUnits}).
	 */
	public function groupsEqualNumbers(): bool {
		return match ( $this ) {
			self::EgeComputer => true,
			default           => false,
		};
	}

	/** Показывает мягкое предупреждение при неполном покрытии {key}_task_number. */
	public function needsCompletenessCheck(): bool {
		return match ( $this ) {
			self::EgeComputer, self::OgeComputer => true,
			default                      => false,
		};
	}

	/** В плеере показываются только условия и поля ответа; решения и task_code исключаются. */
	public function answersOnly(): bool {
		return true;
	}

	public static function fromValueOrDefault( string $value ): self {
		return self::tryFrom( $value ) ?? self::Control;
	}

	/** @return array<int, string> Значения видов с повзадачным баллом (ЕГЭ). */
	public static function weightedScoreValues(): array {
		return array_values( array_map(
			static fn( self $case ) => $case->value,
			array_filter( self::cases(), static fn( self $case ) => $case->usesWeightedScore() )
		) );
	}

	/** @return array<int, array{value: string, label: string}> */
	public static function options(): array {
		return array_map(
			static fn( self $case ) => [ 'value' => $case->value, 'label' => $case->label() ],
			self::cases()
		);
	}
}
