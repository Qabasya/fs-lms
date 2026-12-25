<?php
/** Подпись локального сеанса для серверных списков выбора. */

declare( strict_types=1 );

namespace Inc\Services\Exam;

final class ExamSessionLabel {

	/** Дата и время уже переведены в часовой пояс сайта. */
	public static function fromLocal( string $local, string $roomName ): string {
		$date = new \DateTimeImmutable( $local, wp_timezone() );
		$days = array( 'Вс', 'Пн', 'Вт', 'Ср', 'Чт', 'Пт', 'Сб' );
		$room = trim( $roomName );
		return $days[ (int) $date->format( 'w' ) ] . ' · ' . ( '' === $room ? 'Кабинет не указан' : $room ) . ' · ' . $date->format( 'd.m.Y, H:i' );
	}
}
