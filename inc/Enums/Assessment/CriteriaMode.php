<?php

declare( strict_types=1 );

namespace Inc\Enums\Assessment;

/** Independent score components versus mutually exclusive descriptions of one score. */
enum CriteriaMode: string {
	case Sum = 'sum';
	case Levels = 'levels';

	public static function fromValue( mixed $value ): self {
		return is_string( $value ) ? ( self::tryFrom( $value ) ?? self::Sum ) : self::Sum;
	}
}
