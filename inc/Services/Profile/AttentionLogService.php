<?php

declare( strict_types=1 );

namespace Inc\Services\Profile;

use Inc\Repositories\WPDBRepositories\Log\AttentionLogRepository;

/** История появления строк административного блока, независимо от доставки уведомлений. */
class AttentionLogService {
	public const LABELS = array(
		'journal' => 'Преподаватель не заполнил журнал',
		'absence' => 'Ученик не посещает занятия',
		'homework' => 'Ученик не сдаёт работы',
		'review' => 'Работа не проверена 48 часов',
		'missing_topic' => 'Преподаватель не назначил тему',
		'fill' => 'Заполнить посещаемость',
		'queue' => 'Проверить работы',
	);

	public function __construct( private readonly AttentionLogRepository $repository ) {}

	/** Описание события с контекстом группы. ФИО участника уже находится в отдельной колонке. */
	public static function describe( array $row ): string {
		$date = ! empty( $row['date'] ) ? substr( $row['date'], 8, 2 ) . '.' . substr( $row['date'], 5, 2 ) : '';
		$group = 'Группа: ' . ( ( $row['group_name'] ?? '' ) ?: 'не указана' );
		$topic = (string) ( $row['topic'] ?? '' );
		$details = match ( $row['kind'] ) {
			'journal', 'fill' => array( $topic, $date ),
			'absence' => array( 'Пропущено подряд: ' . (int) ( $row['count'] ?? 0 ) ),
			'homework' => array( 'Не сдано подряд ДЗ: ' . (int) ( $row['count'] ?? 0 ) ),
			'review' => array( ! empty( $row['student_name'] ) ? 'Ученик: ' . $row['student_name'] : '', $topic ),
			'missing_topic' => array( $date, $row['start'] ?? '' ),
			'queue' => array( 'Работ на проверке: ' . (int) ( $row['count'] ?? 0 ) ),
			default => array(),
		};
		return implode( ' · ', array_filter( array_merge( array( $group ), $details ), static fn( $value ) => '' !== $value ) );
	}

	/** Старые закрытые события не содержат название группы. Не подставляем догадки. */
	public static function displayDescription( string $description, string $actorName, string $kind ): string {
		if ( str_starts_with( $description, 'Группа: ' ) ) {
			return $description;
		}
		if ( '' !== $actorName ) {
			foreach ( array( ' — ', ' · ', ': ' ) as $separator ) {
				$prefix = $actorName . $separator;
				if ( str_starts_with( $description, $prefix ) ) {
					$description = substr( $description, strlen( $prefix ) );
					break;
				}
			}
			if ( $description === $actorName ) {
				$description = '';
			}
		}
		if ( 'missing_topic' === $kind || 'queue' === $kind ) {
			return 'Группа не зафиксирована' . ( '' !== $description ? ' · ' . $description : '' );
		}
		return $description ?: '—';
	}

	public function record( array $worklist, bool $missingOnly = false ): void {
		// Incomplete snapshots must not close events missing from the response.
		foreach ( array( 'alerts', 'to_fill', 'to_review' ) as $field ) {
			if ( ! isset( $worklist[ $field ] ) || ! is_array( $worklist[ $field ] ) ) {
				return;
			}
		}

		$rows = $worklist['alerts'];
		foreach ( $worklist['to_fill'] as $row ) {
			$rows[] = array( 'kind' => 'fill' ) + $row;
		}
		foreach ( $worklist['to_review'] as $row ) {
			$rows[] = array( 'kind' => 'queue' ) + $row;
		}

		$events = array();
		foreach ( $rows as $row ) {
			$kind = $row['kind'];
			$student = in_array( $kind, array( 'absence', 'homework' ), true );
			$id = (int) ( $row[ $student ? 'person_id' : 'teacher_id' ] ?? 0 );
			$identity = $row['key'] ?? $row['group_lesson_id'] ?? $row['submission_id'] ?? $row['first_key'] ?? $row['first_lesson_id'] ?? '';
			$key = hash( 'sha256', implode( '|', array( $kind, $row['group_id'], $student ? $id : 0, $identity ) ) );
			if ( isset( $events[ $key ] ) ) {
				continue;
			}
			$events[ $key ] = array(
				'actor_role' => $student ? 'student' : 'staff',
				'actor_id' => $id,
				'actor_name' => ( (string) ( $row[ $student ? 'student_name' : 'teacher_name' ] ?? '' ) ) ?: 'Не назначен',
				'event_type' => $kind,
				'description' => self::describe( $row ),
			);
		}
		$this->repository->synchronize( $events, $missingOnly );
	}
}
