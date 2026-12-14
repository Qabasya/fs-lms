<?php

declare( strict_types=1 );

namespace Unit\Services\Task;

use Inc\Services\Task\Checkers\NumericAnswerChecker;
use PHPUnit\Framework\TestCase;

final class NumericAnswerCheckerTest extends TestCase {

	public function test_equivalent_decimal_representations(): void {
		$checker = new NumericAnswerChecker();

		self::assertTrue( $checker->check( array( 'task_answer' => '0,5' ), ' 00.500 ' )->isCorrect );
		self::assertTrue( $checker->check( array( 'task_answer' => '-4' ), '−04' )->isCorrect );
		self::assertTrue( $checker->check( array( 'task_answer' => '0' ), '-0,00' )->isCorrect );
	}

	public function test_invalid_or_distinct_numbers_do_not_match(): void {
		$checker = new NumericAnswerChecker();

		self::assertFalse( $checker->check( array( 'task_answer' => '12' ), '1 2' )->isCorrect );
		self::assertFalse( $checker->check( array( 'task_answer' => '1,2' ), '1,2.3' )->isCorrect );
		self::assertFalse( $checker->check( array( 'task_answer' => '' ), '' )->isCorrect );
		self::assertFalse( $checker->check( array( 'task_answer' => '9007199254740992' ), '9007199254740993' )->isCorrect );
	}
}
