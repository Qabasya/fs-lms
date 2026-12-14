<?php

declare( strict_types=1 );

namespace Inc\Services\Exam;

use Inc\Enums\Assessment\CriteriaMode;
use Inc\Services\Task\Checkers\NumericAnswerChecker;

/** Grades a paper work against the server-owned frozen variant, never the current catalog. */
class HybridExamGradeService {
	use \Inc\Shared\Traits\AnswerNormalizer;

	/**
	 * @param array<int,array> $tasks Frozen paper_tasks keyed by position.
	 * @param array<int,array> $entries Staff draft keyed by position.
	 * @return array{tasks:array,errors:array,ready:bool,primary:?int}
	 */
	public function evaluate( array $tasks, array $entries, bool $confirmBlanks ): array {
		ksort( $tasks, SORT_NUMERIC );
		if ( ! $tasks || array_keys( $tasks ) !== range( 1, count( $tasks ) ) || array_diff_key( $entries, $tasks ) ) {
			throw new \InvalidArgumentException( 'Состав работы не соответствует выданному варианту.' );
		}
		$rows = array();
		$errors = array();
		$total = 0;
		$ready = true;
		foreach ( $tasks as $number => $task ) {
			if ( ! is_bool( $task['online'] ?? null ) ) {
				throw new \InvalidArgumentException( 'Не указан способ ответа на задание.' );
			}
			$entry = $entries[$number] ?? array();
			$row = array( 'task_id' => $task['task_id'], 'max' => $task['max'], 'state' => 'pending', 'score' => null, 'answer' => null, 'criteria_scores' => null, 'level' => null );
			try {
				if ( ! is_array( $entry ) ) {
					throw new \InvalidArgumentException( 'Некорректный ввод.' );
				}
				$row = $task['online'] ? $this->shortAnswer( $row, $task, $entry, $confirmBlanks ) : $this->manualAnswer( $row, $task, $entry );
			} catch ( \InvalidArgumentException $error ) {
				if ( $task['online'] && is_array( $entry ) && is_string( $entry['answer'] ?? null ) ) {
					$row['answer'] = $entry['answer'];
				}
				$errors[$number] = $error->getMessage();
			}
			if ( null === $row['score'] ) {
				$ready = false;
			} else {
				$total += $row['score'];
			}
			$rows[$number] = $row;
		}
		return array( 'tasks' => $rows, 'errors' => $errors, 'ready' => $ready, 'primary' => $ready ? $total : null );
	}

	/** Preserve the entered text, distinguish explicit omission from a numeric zero. */
	private function shortAnswer( array $row, array $task, array $entry, bool $confirmBlanks ): array {
		$raw = $entry['answer'] ?? '';
		if ( ! is_string( $raw ) && ! is_int( $raw ) ) {
			throw new \InvalidArgumentException( 'Введите короткий ответ.' );
		}
		$row['answer'] = (string) $raw;
		if ( '' === trim( $row['answer'] ) ) {
			if ( $confirmBlanks ) {
				$row['state'] = 'not_started';
				$row['score'] = 0;
			}
			return $row;
		}
		if ( ! mb_check_encoding( $row['answer'], 'UTF-8' ) || mb_strlen( $row['answer'] ) > 128 ) {
			throw new \InvalidArgumentException( 'Ответ не соответствует формату задания.' );
		}
		$actual = 'text' === ( $task['answer_mode'] ?? '' )
			? self::normalizeAnswer( $row['answer'] )
			: NumericAnswerChecker::normalize( $raw );
		$row['state'] = 'graded';
		$row['score'] = null !== $actual && $actual === $task['answer'] ? $task['max'] : 0;
		return $row;
	}

	/** Manual rows never silently turn into zero before a teacher explicitly marks them. */
	private function manualAnswer( array $row, array $task, array $entry ): array {
		$state = $entry['state'] ?? 'pending';
		if ( 'pending' === $state ) {
			return $row;
		}
		if ( 'not_started' === $state ) {
			$row['state'] = 'not_started';
			$row['score'] = 0;
			return $row;
		}
		if ( 'graded' !== $state ) {
			throw new \InvalidArgumentException( 'Неизвестное состояние проверки.' );
		}
		if ( CriteriaMode::Levels->value === ( $task['criteria_mode'] ?? '' ) ) {
			if ( ! array_key_exists( 'level', $entry ) || '' === $entry['level'] || null === $entry['level'] ) {
				return $row;
			}
			$level = $this->integer( $entry['level'] );
			if ( null === $level || ! isset( $task['levels'][$level] ) || $level > $task['max'] ) {
				throw new \InvalidArgumentException( 'Выберите допустимый уровень баллов.' );
			}
			$row['state'] = 'graded';
			$row['score'] = $level;
			$row['level'] = $level;
			return $row;
		}
		$criteria = $task['criteria'];
		$submitted = $entry['scores'] ?? array();
		if ( ! is_array( $submitted ) || array_diff_key( $submitted, $criteria ) ) {
			throw new \InvalidArgumentException( 'Критерии не соответствуют выданному заданию.' );
		}
		$scores = array();
		foreach ( $criteria as $index => $criterion ) {
			$value = $submitted[$index] ?? null;
			if ( null === $value || '' === $value ) {
				continue;
			}
			$score = $this->integer( $value );
			if ( null === $score || $score > $criterion['max'] ) {
				throw new \InvalidArgumentException( 'Баллы по критерию выходят за допустимые пределы.' );
			}
			$scores[$index] = $score;
		}
		$row['criteria_scores'] = $scores;
		if ( count( $scores ) !== count( $criteria ) ) {
			return $row;
		}
		$row['state'] = 'graded';
		$row['score'] = array_sum( $scores );
		return $row;
	}

	private function integer( mixed $value ): ?int {
		if ( is_int( $value ) && $value >= 0 ) {
			return $value;
		}
		if ( is_string( $value ) && preg_match( '/^[0-9]+$/D', $value ) && strlen( $value ) <= 3 ) {
			return (int) $value;
		}
		return null;
	}
}
