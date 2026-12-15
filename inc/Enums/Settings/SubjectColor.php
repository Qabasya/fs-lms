<?php

declare( strict_types=1 );

namespace Inc\Enums\Settings;

enum SubjectColor: string {
	case Dark = 'dark';
	case Grey = 'gray';
	case Red = 'red';
	case Pink = 'pink';
	case Grape = 'grape';
	case Violet = 'violet';
	case Indigo = 'indigo';
	case Blue = 'blue';
	case Cyan = 'cyan';
	case Teal = 'teal';
	case Green = 'green';
	case Lime = 'lime';
	case Yellow = 'yellow';
	case Orange = 'orange';

	public static function valid( mixed $value ): bool {
		return is_string( $value ) && preg_match( '/^([a-z]+)-[0-9]$/D', $value, $parts )
			&& null !== self::tryFrom( $parts[1] );
	}
}
