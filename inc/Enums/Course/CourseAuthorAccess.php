<?php

declare( strict_types=1 );

namespace Inc\Enums\Course;

/** Authoring rights independent of enrollment and teaching rights. */
enum CourseAuthorAccess: string {
	case Owner = 'owner';
	case Edit = 'edit';
	case View = 'view';

	public function canEdit(): bool {
		return self::View !== $this;
	}

	public function label(): string {
		return match ( $this ) {
			self::Owner => 'Автор',
			self::Edit  => 'Полный доступ',
			self::View  => 'Только чтение',
		};
	}
}
