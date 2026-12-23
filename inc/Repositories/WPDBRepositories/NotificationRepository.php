<?php

declare( strict_types=1 );

namespace Inc\Repositories\WPDBRepositories;

use Inc\DTO\Profile\NotificationDTO;
use Inc\Enums\Profile\NotificationType;
use Inc\Enums\Settings\TableName;

/**
 * Class NotificationRepository
 *
 * Доступ к таблице fs_lms_notifications. Идемпотентная вставка (`INSERT IGNORE`
 * по `UNIQUE(recipient_user_id, dedupe_key)`) — повторный cron-тик или
 * перепривязка одной и той же сущности не плодят дубли уведомлений.
 *
 * @package Inc\Repositories\WPDBRepositories
 */
class NotificationRepository {

	private \wpdb  $wpdb;
	private string $table;

	public function __construct( ?\wpdb $wpdb = null ) {
		$this->wpdb  = $wpdb ?? $GLOBALS['wpdb'];
		$this->table = TableName::Notifications->prefixed();
	}

	/**
	 * Идемпотентная вставка. Возвращает true, если строка реально вставлена
	 * (false — уже существовала такая (recipient, dedupe_key) пара).
	 *
	 * @param array<string,mixed> $payload
	 */
	public function insertIgnore(
		int     $recipientUserId,
		string  $type,
		string  $dedupeKey,
		array   $payload = array(),
		string  $url = '',
		?int    $groupId = null,
		?string $entityType = null,
		?int    $entityId = null
	): bool {
		// group_id/entity_type/entity_id — колонки NULLABLE; %d/%s из prepare() превращают
		// PHP null в 0/'', поэтому для null-значений подставляем литерал NULL, а не плейсхолдер
		// (значения выбираются здесь же по === null, не пользовательским вводом).
		$groupSql  = null === $groupId ? 'NULL' : '%d';
		$entTypeSql = null === $entityType ? 'NULL' : '%s';
		$entIdSql  = null === $entityId ? 'NULL' : '%d';

		$values = array( $this->table, $recipientUserId, $type );
		if ( null !== $groupId ) {
			$values[] = $groupId;
		}
		if ( null !== $entityType ) {
			$values[] = $entityType;
		}
		if ( null !== $entityId ) {
			$values[] = $entityId;
		}
		$values[] = wp_json_encode( $payload );
		$values[] = $url;
		$values[] = $dedupeKey;
		$values[] = current_time( 'mysql', true );

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $groupSql/$entTypeSql/$entIdSql — 'NULL' либо плейсхолдер, не пользовательский ввод
		$sql = $this->wpdb->prepare(
			"INSERT IGNORE INTO %i
			 (recipient_user_id, type, group_id, entity_type, entity_id, payload, url, dedupe_key, created_at)
			 VALUES (%d, %s, $groupSql, $entTypeSql, $entIdSql, %s, %s, %s, %s)",
			$values
		);

		return (int) $this->wpdb->query( $sql ) > 0;
	}

	/**
	 * Уведомления типа, созданные в окне [from, to) — у всех получателей.
	 * Границы — GMT, как и `created_at`.
	 *
	 * @return NotificationDTO[]
	 */
	public function listByTypeCreatedBetween( string $type, string $fromGmt, string $toGmt ): array {
		$rows = $this->wpdb->get_results(
			$this->wpdb->prepare(
				'SELECT * FROM %i WHERE type = %s AND created_at >= %s AND created_at < %s ORDER BY created_at ASC',
				$this->table,
				$type,
				$fromGmt,
				$toGmt
			),
			ARRAY_A
		);
		return array_map( array( NotificationDTO::class, 'fromArray' ), $rows ?: array() );
	}

	/** @return NotificationDTO[] Последние N уведомлений получателя, свежие сверху. */
	public function listRecent( int $userId, int $limit = 30, bool $includeMissingTopic = true ): array {
		$args = array( $this->table, $userId, (int) $includeMissingTopic, NotificationType::MissingTopic->value, $limit );
		$rows = $this->wpdb->get_results(
			$this->wpdb->prepare(
				'SELECT * FROM %i WHERE recipient_user_id = %d AND (%d = 1 OR type <> %s)
				 ORDER BY created_at DESC LIMIT %d',
				$args
			),
			ARRAY_A
		);

		return array_map( array( NotificationDTO::class, 'fromArray' ), $rows ?: array() );
	}

	/**
	 * Уведомления получателя заданных типов за последние дни, свежие сверху — источник
	 * закреплённых плашек ({@see \Inc\Services\Profile\PinnedNotificationService}).
	 *
	 * @param string[] $types Значения {@see \Inc\Enums\Profile\NotificationType}
	 *
	 * @return NotificationDTO[]
	 */
	public function listByTypes( int $userId, array $types, int $days = 14, int $limit = 20 ): array {
		if ( array() === $types ) {
			return array();
		}

		$placeholders = implode( ', ', array_fill( 0, count( $types ), '%s' ) );
		$rows         = $this->wpdb->get_results(
			$this->wpdb->prepare(
				"SELECT * FROM %i WHERE recipient_user_id = %d AND type IN ({$placeholders})
				 AND created_at > DATE_SUB(NOW(), INTERVAL %d DAY) ORDER BY id DESC LIMIT %d",
				array_merge( array( $this->table, $userId ), array_values( $types ), array( $days, $limit ) )
			),
			ARRAY_A
		);

		return array_map( array( NotificationDTO::class, 'fromArray' ), $rows ?: array() );
	}

	/**
	 * Новые (ещё не увиденные в колокольчике) уведомления с id больше `$afterId`,
	 * старые сверху — источник браузерных уведомлений между поллингами.
	 *
	 * @return NotificationDTO[]
	 */
	public function listUnseenAfter( int $userId, int $afterId, int $limit = 5, bool $includeMissingTopic = true ): array {
		$args = array( $this->table, $userId, (int) $includeMissingTopic, NotificationType::MissingTopic->value, $afterId, $limit );
		$rows = $this->wpdb->get_results(
			$this->wpdb->prepare(
				'SELECT * FROM %i WHERE recipient_user_id = %d AND (%d = 1 OR type <> %s)
				 AND seen_at IS NULL AND id > %d ORDER BY id ASC LIMIT %d',
				$args
			),
			ARRAY_A
		);

		return array_map( array( NotificationDTO::class, 'fromArray' ), $rows ?: array() );
	}

	/** Самый свежий id уведомлений получателя (0 — нет ни одного). */
	public function latestId( int $userId, bool $includeMissingTopic = true ): int {
		$args = array( $this->table, $userId, (int) $includeMissingTopic, NotificationType::MissingTopic->value );
		return (int) $this->wpdb->get_var(
			$this->wpdb->prepare(
				'SELECT MAX(id) FROM %i WHERE recipient_user_id = %d AND (%d = 1 OR type <> %s)',
				$args
			)
		);
	}

	/** Уведомление получателя по dedupe-ключу (накопительные плитки). */
	public function findByDedupe( int $userId, string $dedupeKey ): ?NotificationDTO {
		$row = $this->wpdb->get_row(
			$this->wpdb->prepare(
				'SELECT * FROM %i WHERE recipient_user_id = %d AND dedupe_key = %s LIMIT 1',
				$this->table,
				$userId,
				$dedupeKey
			),
			ARRAY_A
		);

		return $row ? NotificationDTO::fromArray( $row ) : null;
	}

	/** Число непросмотренных уведомлений для счётчика колокольчика. */
	public function unseenCount( int $userId, bool $includeMissingTopic = true ): int {
		$args = array( $this->table, $userId, (int) $includeMissingTopic, NotificationType::MissingTopic->value );
		return (int) $this->wpdb->get_var(
			$this->wpdb->prepare(
				'SELECT COUNT(*) FROM %i WHERE recipient_user_id = %d AND (%d = 1 OR type <> %s) AND seen_at IS NULL',
				$args
			)
		);
	}

	public function markAllSeen( int $userId ): void {
		$this->wpdb->query(
			$this->wpdb->prepare(
				'UPDATE %i SET seen_at = %s WHERE recipient_user_id = %d AND seen_at IS NULL',
				$this->table,
				current_time( 'mysql', true ),
				$userId
			)
		);
	}

	/** `WHERE recipient_user_id = %d` — чужое уведомление недостижимо по чужому id. */
	public function markRead( int $userId, int $id ): void {
		$this->wpdb->query(
			$this->wpdb->prepare(
				'UPDATE %i SET read_at = %s WHERE id = %d AND recipient_user_id = %d AND read_at IS NULL',
				$this->table,
				current_time( 'mysql', true ),
				$id,
				$userId
			)
		);
	}

	public function markAllRead( int $userId ): void {
		$this->wpdb->query(
			$this->wpdb->prepare(
				'UPDATE %i SET read_at = %s WHERE recipient_user_id = %d AND read_at IS NULL',
				$this->table,
				current_time( 'mysql', true ),
				$userId
			)
		);
	}

	/**
	 * Отзывает (удаляет) непрочитанные уведомления по dedupe-ключу — например,
	 * при исправлении ошибочной отметки «отсутствовал» на «присутствовал».
	 *
	 * @param int[] $userIds
	 */
	public function deleteByDedupe( array $userIds, string $dedupeKey ): void {
		if ( empty( $userIds ) ) {
			return;
		}
		$placeholders = implode( ', ', array_fill( 0, count( $userIds ), '%d' ) );
		$values       = array_merge( array( $this->table ), $userIds, array( $dedupeKey ) );

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$this->wpdb->query(
			$this->wpdb->prepare(
				"DELETE FROM %i WHERE recipient_user_id IN ($placeholders) AND dedupe_key = %s",
				$values
			)
		);
	}

	/** Прочитанные и непрочитанные уведомления имеют отдельные сроки хранения в UTC. */
	public function purge( int $readOlderDays = 7, int $unreadOlderDays = 30 ): void {
		$this->wpdb->query(
			$this->wpdb->prepare(
				'DELETE FROM %i WHERE
				 (read_at IS NOT NULL AND read_at <= DATE_SUB(UTC_TIMESTAMP(), INTERVAL %d DAY))
				 OR (read_at IS NULL AND created_at <= DATE_SUB(UTC_TIMESTAMP(), INTERVAL %d DAY))',
				$this->table,
				$readOlderDays,
				$unreadOlderDays
			)
		);
	}
}
