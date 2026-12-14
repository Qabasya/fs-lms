<?php

declare( strict_types=1 );

namespace Inc\Services\Task\Checkers;

use Inc\Contracts\TaskCheckerInterface;
use Inc\DTO\Task\CheckResultDTO;

/** Сравнивает десятичные ответы с точностью до последней записанной цифры. */
final class NumericAnswerChecker implements TaskCheckerInterface {

	public function check( array $content, mixed $studentAnswer ): CheckResultDTO {
		$expected = self::normalize( $content['task_answer'] ?? null );
		$actual   = self::normalize( $studentAnswer );

		return null !== $expected && $expected === $actual
			? CheckResultDTO::correct()
			: CheckResultDTO::incorrect();
	}

	/** Возвращает каноническую десятичную запись или null для недопустимого ввода. */
	public static function normalize( mixed $answer ): ?string {
		if ( ! is_string( $answer ) && ! is_int( $answer ) ) {
			return null;
		}

		$value = str_replace( array( '−', ',' ), array( '-', '.' ), trim( (string) $answer ) );
		if ( 1 !== preg_match( '/^([+-]?)([0-9]+)(?:\.([0-9]+))?$/D', $value, $parts ) ) {
			return null;
		}

		$whole    = ltrim( $parts[2], '0' ) ?: '0';
		$fraction = rtrim( $parts[3] ?? '', '0' );
		$negative = '-' === $parts[1] && ( '0' !== $whole || '' !== $fraction );

		return ( $negative ? '-' : '' ) . $whole . ( '' === $fraction ? '' : '.' . $fraction );
	}
}
