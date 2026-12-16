<?php

declare( strict_types=1 );

namespace Inc\Services\Profile;

use Inc\Enums\Settings\TableName;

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
		global $wpdb;
		$table = TableName::AttentionLog->prefixed();
		$lock = 'fs_attention_' . md5( $table );
		if ( '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 0)', $lock ) ) ) {
			return;
		}
		try {
			$rows = $worklist['alerts'];
			foreach ( $worklist['to_fill'] as $row ) {
				$rows[] = array( 'kind' => 'fill' ) + $row;
			}
			foreach ( $worklist['to_review'] as $row ) {
				$rows[] = array( 'kind' => 'queue' ) + $row;
			}
			$keys = array();
			foreach ( $rows as $row ) {
				$kind = $row['kind'];
				$student = in_array( $kind, array( 'absence', 'homework' ), true );
				$name = (string) ( $row[ $student ? 'student_name' : 'teacher_name' ] ?? '' );
				$id = (int) ( $row[ $student ? 'person_id' : 'teacher_id' ] ?? 0 );
				$description = self::describe( $row );
				$identity = $row['key'] ?? $row['group_lesson_id'] ?? $row['submission_id'] ?? $row['first_key'] ?? $row['first_lesson_id'] ?? '';
				$key = hash( 'sha256', implode( '|', array( $kind, $row['group_id'], $student ? $id : 0, $identity ) ) );
				$keys[] = $key;
				if ( false === $wpdb->query( $wpdb->prepare(
					"INSERT INTO %i (created_at, active_key, actor_role, actor_id, actor_name, event_type, description)
					VALUES (%s,%s,%s,%d,%s,%s,%s) ON DUPLICATE KEY UPDATE description = IF( description LIKE %s, description, VALUES(description) )",
					$table, gmdate( 'Y-m-d H:i:s' ), $key, $student ? 'student' : 'staff', $id, $name ?: 'Не назначен', $kind, $description, 'Группа: %'
				) ) ) {
					return;
				}
			}
			$active = $missingOnly
				? $wpdb->get_col( $wpdb->prepare( 'SELECT active_key FROM %i WHERE active_key IS NOT NULL AND event_type = %s', $table, 'missing_topic' ) )
				: $wpdb->get_col( $wpdb->prepare( 'SELECT active_key FROM %i WHERE active_key IS NOT NULL', $table ) );
			foreach ( array_diff( $active, $keys ) as $key ) {
				$wpdb->query( $wpdb->prepare( 'UPDATE %i SET active_key = NULL WHERE active_key = %s', $table, $key ) );
			}
		} finally {
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
		}
	}
}
