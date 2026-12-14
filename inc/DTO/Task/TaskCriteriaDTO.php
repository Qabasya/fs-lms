<?php

declare( strict_types=1 );

namespace Inc\DTO\Task;

use Inc\Enums\Assessment\CriteriaMode;

/**
 * Class TaskCriteriaDTO
 *
 * Критерии оценивания задания (мета `task_criteria.criteria`). Единственный разбор меты:
 * им пользуются результаты контрольной, детали работы и ручная проверка попытки.
 * Пустой набор — у задания один обычный балл.
 *
 * @package Inc\DTO\Task
 */
readonly class TaskCriteriaDTO {

	/** @param array<int, array<string, mixed>> $defs Определения критериев как в мете */
	private function __construct(
		private array $defs,
		public CriteriaMode $mode,
	) {}

	/** @param mixed $meta Мета задания (`PostMetaName::Meta`); не массив — критериев нет. */
	public static function fromMeta( mixed $meta ): self {
		$defs = is_array( $meta ) && is_array( $meta['task_criteria']['criteria'] ?? null )
			? $meta['task_criteria']['criteria']
			: array();

		return new self( $defs, CriteriaMode::fromValue( is_array( $meta ) ? ( $meta['task_criteria']['mode'] ?? null ) : null ) );
	}

	public function isEmpty(): bool {
		return array() === $this->defs;
	}

	/** @return array<int, array<string, mixed>> */
	public function defs(): array {
		return $this->defs;
	}

	/** В режиме уровней выбирают одну строку, суммировать их нельзя. */
	public function maximum(): float {
		$points = array_column( $this->rows( null ), 'max_points' );
		return CriteriaMode::Levels === $this->mode && $points ? max( $points ) : array_sum( $points );
	}

	/** Только независимые критерии для суммирования. */
	public function additiveDefs(): array {
		return CriteriaMode::Sum === $this->mode ? $this->defs : array();
	}

	/** @return array<int, array<string,mixed>> Exclusive levels, never fed to the additive checker. */
	public function levels(): array {
		return CriteriaMode::Levels === $this->mode ? $this->defs : array();
	}

	/**
	 * Строки для интерфейса: подпись, максимум и начисленные баллы по индексу критерия.
	 *
	 * @param array<int, mixed>|null $awarded Баллы по критериям; null — ещё не оценено
	 *
	 * @return list<array{label: string, max_points: float, awarded: ?float}>
	 */
	public function additiveRows( ?array $awarded ): array {
		return CriteriaMode::Sum === $this->mode ? $this->rows( $awarded ) : array();
	}

	public function rows( ?array $awarded ): array {
		if ( CriteriaMode::Levels === $this->mode ) {
			$awarded = null;
		}
		$out = array();
		foreach ( $this->defs() as $i => $def ) {
			$out[] = array(
				'label'      => (string) ( $def['label'] ?? '' ),
				'max_points' => (float) ( $def['max_points'] ?? 0 ),
				'awarded'    => isset( $awarded[ $i ] ) ? (float) $awarded[ $i ] : null,
			);
		}

		return $out;
	}
}
