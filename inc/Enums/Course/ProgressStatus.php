<?php

declare( strict_types=1 );

namespace Inc\Enums\Course;

/**
 * Статус прохождения шага урока (таблица `fs_lms_lesson_progress`, ★).
 *
 * locked → недоступен (гейтинг), available → открыт, viewed → просмотрен (инлайн-шаг),
 * completed → пройден (для оцениваемых — резолвится из сдач/попыток, T1.5.9).
 *
 * @package Inc\Enums
 */
enum ProgressStatus: string {

	case Locked    = 'locked';
	case Available = 'available';
	case Viewed    = 'viewed';
	case Completed = 'completed';
	case Failed    = 'failed';
	// Read-only projection: practice submitted, but not fully reviewed.
	case AwaitingReview = 'awaiting_review';

	/** Пройден ли шаг (зачитывается в «урок завершён»). */
	public function isComplete(): bool {
		return self::Completed === $this;
	}

	public function allowsNextStep(): bool {
		return $this->isComplete() || self::AwaitingReview === $this;
	}

	/** Человекочитаемая подпись. */
	public function label(): string {
		return match ( $this ) {
			self::Locked    => 'Заблокирован',
			self::Available => 'Доступен',
			self::Viewed    => 'Просмотрен',
			self::Completed => 'Пройден',
			self::Failed    => 'Провален',
			self::AwaitingReview => 'На проверке',
		};
	}

	/** Безопасно приводит строку к статусу (по умолчанию — locked). */
	public static function fromValueOrDefault( string $value ): self {
		return self::tryFrom( $value ) ?? self::Locked;
	}
}
