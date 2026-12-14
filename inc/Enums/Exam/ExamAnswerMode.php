<?php

declare( strict_types=1 );

namespace Inc\Enums\Exam;

enum ExamAnswerMode: string {
	case Numeric = 'numeric';
	case Text = 'text';
	case Paper = 'paper';

	public function label(): string {
		return match ( $this ) {
			self::Numeric => 'Число',
			self::Text => 'Текст',
			self::Paper => 'На бумаге',
		};
	}
}
