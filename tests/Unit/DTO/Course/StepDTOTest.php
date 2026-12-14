<?php

declare( strict_types=1 );

namespace Unit\DTO\Course;

use Inc\DTO\Course\StepDTO;
use Inc\Enums\Course\StepType;
use PHPUnit\Framework\TestCase;

class StepDTOTest extends TestCase {

	public function test_round_trip_text_step(): void {
		$dto = new StepDTO( 's1', StepType::Text, array( 'content' => 'Теория' ) );
		$rebuilt = StepDTO::fromArray( $dto->toArray() );

		self::assertSame( 's1', $rebuilt->key );
		self::assertSame( StepType::Text, $rebuilt->type );
		self::assertSame( array( 'content' => 'Теория' ), $rebuilt->payload );
	}


	public function test_retired_task_step_is_ignored_when_loading_lesson(): void {
		$steps = StepDTO::fromList( array(
			array( 'key' => 'old', 'type' => 'task', 'payload' => array( 'ref' => 42 ) ),
			array( 'key' => 'work', 'type' => 'work', 'payload' => array( 'ref' => 43 ) ),
		) );
		self::assertCount( 1, $steps );
		self::assertSame( StepType::Work, $steps[0]->type );
	}

	public function test_to_array_uses_string_type_value(): void {
		$dto = new StepDTO( 'k', StepType::Assessment, array( 'ref' => 7 ) );
		self::assertSame( 'assessment', $dto->toArray()['type'] );
	}

	public function test_from_array_defaults_on_missing_fields(): void {
		$dto = StepDTO::fromArray( array() );
		self::assertSame( '', $dto->key );
		self::assertSame( StepType::Text, $dto->type );
		self::assertSame( array(), $dto->payload );
	}

	public function test_from_array_coerces_non_array_payload(): void {
		$dto = StepDTO::fromArray( array( 'key' => 'k', 'type' => 'video', 'payload' => 'broken' ) );
		self::assertSame( array(), $dto->payload );
	}

	public function test_from_list_skips_non_array_rows_and_to_list_round_trips(): void {
		$rows = array(
			array( 'key' => 's1', 'type' => 'text', 'payload' => array( 'content' => 'A' ) ),
			'garbage',
			array( 'key' => 's2', 'type' => 'work', 'payload' => array( 'ref' => 9 ) ),
		);

		$steps = StepDTO::fromList( $rows );
		self::assertCount( 2, $steps );
		self::assertSame( 's2', $steps[1]->key );
		self::assertSame( StepType::Work, $steps[1]->type );

		$serialized = StepDTO::toList( $steps );
		self::assertSame( 'text', $serialized[0]['type'] );
		self::assertSame( 9, $serialized[1]['payload']['ref'] );
	}
}
