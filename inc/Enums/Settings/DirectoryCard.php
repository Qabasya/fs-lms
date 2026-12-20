<?php

declare( strict_types=1 );

namespace Inc\Enums\Settings;

enum DirectoryCard: string {
	case Subjects = 'subjects';
	case Periods  = 'periods';
	case Rooms    = 'rooms';

	public function legacyTab(): string {
		return match ( $this ) {
			self::Subjects => 'tab-1',
			self::Periods  => 'tab-3',
			self::Rooms    => 'tab-rooms',
		};
	}
}
