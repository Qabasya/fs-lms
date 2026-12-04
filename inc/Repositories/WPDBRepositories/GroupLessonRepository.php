<?php

declare( strict_types=1 );

namespace Inc\Repositories\WPDBRepositories;

use Inc\DTO\Course\GroupLessonDTO;
use Inc\DTO\Course\GroupLessonInputDTO;
use Inc\Enums\Course\LessonKind;
use Inc\Enums\Course\LessonStatus;
use Inc\Enums\Course\AttemptSource;
use Inc\Enums\Settings\TableName;

class GroupLessonRepository {

	/**
	 * Вычисляемый флаг «по занятию отмечена посещаемость» для выборок с алиасом
	 * `gl`; первым плейсхолдером запроса идёт таблица посещаемости.
	 */
	/** Занятие без записи: пусты и указатель хранилища, и внешняя ссылка. */
	/** Записи нет и не ожидается: `recording_skipped` — преподаватель отменил шаг «Трансляция» (запись общая с соседним занятием). */
	private const NO_RECORDING = "( recording_url IS NULL OR recording_url = '' ) AND ( recording_link IS NULL OR recording_link = '' ) AND recording_skipped = 0";

	private const HAS_ATTENDANCE = 'EXISTS( SELECT 1 FROM %i a WHERE a.group_lesson_id = gl.id ) AS has_attendance';

	private \wpdb  $wpdb;
	private string $table;

	public function __construct( ?\wpdb $wpdb = null ) {
		$this->wpdb  = $wpdb ?? $GLOBALS['wpdb'];
		$this->table = TableName::GroupLessons->prefixed();
	}

	/** Две активные групповые темы с одним временем начала относятся к одному занятию. */
	private const SAME_SESSION = "gl.kind = 'group' AND gl.status IN ('scheduled','held')
		AND topic.kind = gl.kind AND topic.status IN ('scheduled','held')
		AND topic.group_id = gl.group_id AND topic.scheduled_at = gl.scheduled_at";

	/** Первая тема того же группового занятия по порядку КТП. NULL для самостоятельной строки. */
	private function sessionHeadSql(): string {
		return "(SELECT topic.id FROM `{$this->table}` topic WHERE " . self::SAME_SESSION . "
			AND (topic.position < gl.position OR (topic.position = gl.position AND topic.id < gl.id))
			ORDER BY topic.position, topic.id LIMIT 1)";
	}

	/** Старые отметки на любой теме закрывают напоминание о незаполненном журнале занятия. */
	private function sessionAttendanceSql(): string {
		return "EXISTS( SELECT 1 FROM %i a JOIN `{$this->table}` topic ON topic.id = a.group_lesson_id
			WHERE topic.id = gl.id OR (" . self::SAME_SESSION . ') )';
	}

	private function topicColumns(): string {
		return 'gl.*, ' . self::HAS_ATTENDANCE . ', ' . $this->sessionHeadSql() . ' AS session_head_id';
	}

	/**
	 * Строки программы группы по порядку. Каждая несёт `has_attendance` —
	 * отмечена ли по занятию посещаемость ({@see GroupLessonDTO::isFact()}).
	 *
	 * @return GroupLessonDTO[]
	 */
	public function listByGroup( int $groupId, bool $strict = false ): array {
		$rows = $this->wpdb->get_results(
			$this->wpdb->prepare(
				'SELECT ' . $this->topicColumns() . ' FROM %i gl WHERE gl.group_id = %d ORDER BY gl.position ASC, gl.id ASC',
				TableName::Attendance->prefixed(),
				$this->table,
				$groupId
			),
			ARRAY_A
		);
		if ( $strict && ( '' !== $this->wpdb->last_error || ! is_array( $rows ) ) ) {
			throw new \RuntimeException( 'Не удалось прочитать занятия группы.' );
		}
		return array_map( [ GroupLessonDTO::class, 'fromArray' ], $rows ?: array() );
	}

	/**
	 * Все строки доставки конкретного урока (по всем группам). D17.3: нужно для
	 * orphan-aware учёта использования и reconcile при удалении урока из курса.
	 *
	 * @return GroupLessonDTO[]
	 */
	public function listByLesson( int $lessonId ): array {
		$rows = $this->wpdb->get_results(
			$this->wpdb->prepare(
				'SELECT * FROM %i WHERE lesson_id = %d',
				$this->table,
				$lessonId
			),
			ARRAY_A
		);
		return array_map( [ GroupLessonDTO::class, 'fromArray' ], $rows ?: array() );
	}

	/** @return GroupLessonDTO[] Занятия предмета, включая группы без активных учеников. */
	public function listBySubject( string $subject ): array {
		$rows = $this->wpdb->get_results( $this->wpdb->prepare(
			'SELECT gl.* FROM %i gl JOIN %i g ON g.id = gl.group_id WHERE g.subject_key = %s',
			$this->table,
			TableName::Groups->prefixed(),
			$subject
		), ARRAY_A );
		if ( '' !== $this->wpdb->last_error || ! is_array( $rows ) ) {
			throw new \RuntimeException( 'Не удалось получить занятия предмета.' );
		}
		return array_map( [ GroupLessonDTO::class, 'fromArray' ], $rows );
	}

	/** @return GroupLessonDTO[] */
	public function listOpenByGroup( int $groupId ): array {
		$rows = $this->wpdb->get_results(
			$this->wpdb->prepare(
				"SELECT * FROM %i WHERE group_id = %d AND visibility IN ('open','archived') ORDER BY position ASC",
				$this->table,
				$groupId
			),
			ARRAY_A
		);
		return array_map( [ GroupLessonDTO::class, 'fromArray' ], $rows ?: array() );
	}

	/**
	 * Страница занятий для экрана «Работы» кабинета: прошедшие занятия групп, новые сверху.
	 *
	 * Занятие с датой попадает в ленту, когда оно уже началось. У занятия без даты (открытая группа,
	 * где даты не ставятся) «датой» служит последняя сдача по нему, а без сдач оно в ленте не нужно.
	 * Порядок и курсор — по этой «дате» и ID занятия: при одинаковых датах страницы не рвутся.
	 *
	 * @param int[]       $groupIds Группы, доступные преподавателю
	 * @param string      $now      Текущее время в формате `scheduled_at`
	 * @param string|null $cursorAt «Дата» последнего просмотренного занятия; null — с начала
	 * @param int         $cursorId ID последнего просмотренного занятия
	 * @param int         $limit    Сколько занятий отдать
	 *
	 * @return array<int, array{row: GroupLessonDTO, at: string}>
	 */
	public function listFeedPage( array $groupIds, string $now, ?string $cursorAt, int $cursorId, int $limit ): array {
		if ( array() === $groupIds ) {
			return array();
		}

		$groupPlaceholders = implode( ', ', array_fill( 0, count( $groupIds ), '%d' ) );
		$feedAt            = 'COALESCE( gl.scheduled_at, sm.last_at )';
		$args              = array_merge( array( $this->table, TableName::Submissions->prefixed() ), $groupIds, array( $now ) );
		$cursorSql         = '';

		if ( null !== $cursorAt ) {
			$cursorSql = " AND ( $feedAt < %s OR ( $feedAt = %s AND gl.id < %d ) )";
			array_push( $args, $cursorAt, $cursorAt, $cursorId );
		}
		$args[] = $limit;

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$sql = $this->wpdb->prepare(
			"SELECT gl.*, $feedAt AS feed_at
			 FROM %i gl
			 LEFT JOIN ( SELECT group_lesson_id, MAX( submitted_at ) AS last_at FROM %i WHERE task_id IS NULL AND submitted_at IS NOT NULL GROUP BY group_lesson_id ) sm
			        ON sm.group_lesson_id = gl.id
			 WHERE gl.group_id IN ($groupPlaceholders)
			   AND ( ( gl.scheduled_at IS NOT NULL AND gl.scheduled_at <= %s ) OR ( gl.scheduled_at IS NULL AND sm.last_at IS NOT NULL ) )
			   $cursorSql
			 ORDER BY feed_at DESC, gl.id DESC
			 LIMIT %d",
			$args
		);
		// phpcs:enable

		$rows = $this->wpdb->get_results( $sql, ARRAY_A );

		return array_map(
			static fn( array $r ): array => array( 'row' => GroupLessonDTO::fromArray( $r ), 'at' => (string) $r['feed_at'] ),
			$rows ?: array()
		);
	}

	public function find( int $id ): ?GroupLessonDTO {
		$row = $this->wpdb->get_row(
			$this->wpdb->prepare(
				'SELECT ' . $this->topicColumns() . ' FROM %i gl WHERE gl.id = %d LIMIT 1',
				TableName::Attendance->prefixed(),
				$this->table,
				$id
			),
			ARRAY_A
		);
		return $row ? GroupLessonDTO::fromArray( $row ) : null;
	}

	/**
	 * Selected delivery rows, including the same attendance projection as find().
	 *
	 * @param int[] $lessonIds Delivery IDs.
	 * @return array<int, GroupLessonDTO> Rows keyed by ID; missing rows are omitted.
	 */
	public function findByIds( array $lessonIds ): array {
		$result    = array();
		$lessonIds = array_values( array_unique( array_filter( array_map( 'intval', $lessonIds ), static fn( int $id ): bool => $id > 0 ) ) );
		foreach ( array_chunk( $lessonIds, 500 ) as $ids ) {
			$placeholders = implode( ', ', array_fill( 0, count( $ids ), '%d' ) );
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- Generated numeric placeholders only.
			$rows = $this->wpdb->get_results( $this->wpdb->prepare( 'SELECT ' . $this->topicColumns() . " FROM %i gl WHERE gl.id IN ($placeholders)", array_merge( array( TableName::Attendance->prefixed(), $this->table ), $ids ) ), ARRAY_A );
			foreach ( $rows ?? array() as $row ) {
				$lesson                = GroupLessonDTO::fromArray( $row );
				$result[ $lesson->id ] = $lesson;
			}
		}
		return $result;
	}

	public function add( GroupLessonInputDTO $dto ): int {
		if ( false === $this->wpdb->insert( $this->table, $dto->toArray() ) ) {
			throw new \RuntimeException( 'Не удалось создать строку программы группы.' );
		}
		return (int) $this->wpdb->insert_id;
	}

	public function nextPosition( int $groupId ): int {
		$max = $this->wpdb->get_var(
			$this->wpdb->prepare(
				'SELECT MAX(position) FROM %i WHERE group_id = %d',
				$this->table,
				$groupId
			)
		);
		return null === $max ? 0 : (int) $max + 1;
	}

	/**
	 * Освобождает позицию под вставку в середину программы: строки группы с
	 * `position >= $fromPosition` сдвигаются на одну вниз.
	 */
	public function shiftPositions( int $groupId, int $fromPosition ): void {
		$this->wpdb->query(
			$this->wpdb->prepare(
				'UPDATE %i SET position = position + 1 WHERE group_id = %d AND position >= %d',
				$this->table,
				$groupId,
				$fromPosition
			)
		);
	}

	/** Bulk-update position по упорядоченному массиву ID. */
	public function reorder( int $groupId, array $orderedIds ): void {
		foreach ( $orderedIds as $pos => $id ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$this->wpdb->update(
				$this->table,
				array( 'position' => $pos ),
				array( 'id' => (int) $id, 'group_id' => $groupId )
			);
		}
	}

	public function updateSchedule( int $id, ?string $scheduledAt, ?int $teacherUserId, ?string $endsAt = null ): bool {
		$result = $this->wpdb->update(
			$this->table,
			array_merge(
				array(
					'scheduled_at'    => $scheduledAt,
					'ends_at'         => $endsAt,
					'teacher_user_id' => $teacherUserId,
				),
				$this->deadlinesFollowing( $this->find( $id ), $scheduledAt )
			),
			array( 'id' => $id )
		);
		return false !== $result;
	}

	public function setPinned( int $id, bool $pinned ): bool {
		$result = $this->wpdb->update(
			$this->table,
			array( 'is_pinned' => (int) $pinned ),
			array( 'id' => $id )
		);
		return false !== $result;
	}

	/**
	 * Переносит строку на освободившееся окно занятия целиком: начало, конец и
	 * кабинет того занятия, которое это окно освободило. В отличие от
	 * {@see updateSchedule()} кабинет тоже едет за датой — окно принадлежит дню
	 * расписания, а не строке программы (сдвиг хвоста после возврата темы в пул,
	 * {@see \Inc\Services\Group\ScheduleReflowService::returnToPool()}).
	 *
	 * @param array{scheduled_at:string, ends_at:?string, room_id:?int} $slot Освободившееся окно
	 */
	public function moveToSlot( int $id, array $slot ): bool {
		$result = $this->wpdb->update(
			$this->table,
			array_merge(
				array(
					'scheduled_at' => $slot['scheduled_at'],
					'ends_at'      => $slot['ends_at'],
					'room_id'      => $slot['room_id'],
				),
				$this->deadlinesFollowing( $this->find( $id ), $slot['scheduled_at'] )
			),
			array( 'id' => $id )
		);
		return false !== $result;
	}

	/**
	 * Дедлайны работ едут вместе с занятием: при переносе с одной даты на другую
	 * per-work дедлайны и legacy `homework_due_at` сдвигаются на ту же разницу —
	 * «сдать к следующему занятию» остаётся ровно таким. Первая постановка на
	 * дату (строка была в пуле) и снятие даты дедлайнов не касаются: сдвигать
	 * не от чего.
	 *
	 * @return array<string, string|null> Поля для UPDATE (пусто — менять нечего).
	 */
	private function deadlinesFollowing( ?GroupLessonDTO $row, ?string $newStart ): array {
		if ( null === $row || null === $row->scheduledAt || null === $newStart || $row->scheduledAt === $newStart ) {
			return array();
		}
		if ( array() === $row->workDeadlines && null === $row->homeworkDueAt ) {
			return array();
		}

		$delta = ( new \DateTimeImmutable( $newStart ) )->getTimestamp()
			- ( new \DateTimeImmutable( $row->scheduledAt ) )->getTimestamp();
		$shift = static fn( string $at ): string => ( new \DateTimeImmutable( $at ) )
			->modify( sprintf( '%+d seconds', $delta ) )
			->format( 'Y-m-d H:i:s' );

		$fields = array();
		if ( array() !== $row->workDeadlines ) {
			$fields['work_deadlines'] = wp_json_encode( array_map( $shift, $row->workDeadlines ) );
		}
		if ( null !== $row->homeworkDueAt ) {
			$fields['homework_due_at'] = $shift( $row->homeworkDueAt );
		}

		return $fields;
	}

	/**
	 * Снимает дату/закрепление/кабинет со строки — возвращает тему в пул «Темы
	 * курса». Используется при вытеснении занятой даты (Этап 3: строгая замена)
	 * и обнулении хвоста сверх слотов (Этап 1: {@see applySlots()}).
	 * `teacher_user_id` не трогаем — назначение преподавателя не привязано к дате.
	 */
	public function clearSchedule( int $id ): bool {
		$result = $this->wpdb->update(
			$this->table,
			array(
				'scheduled_at' => null,
				'ends_at'      => null,
				'room_id'      => null,
				'is_pinned'    => 0,
			),
			array( 'id' => $id )
		);
		return false !== $result;
	}

	/** Bulk-assign slots from SessionCalendarService::generate(); skips pinned rows. */
	public function applySlots( int $groupId, array $slots, bool $strict = false ): void {
		$rows = $strict ? $this->listByGroup( $groupId, true ) : $this->listByGroup( $groupId );
		$i    = 0;
		foreach ( $rows as $row ) {
			// Индивидуальные и пиннутые привязаны к своей дате, а не к последовательности — не двигаем.
			if ( $row->isPinned || $row->kind->isIndividual() ) {
				// Пиннутая строка — курсор слотов сдвигаем за её дату, чтобы следующие
				// непиннутые темы раскладывались ПОСЛЕ неё, а не с начала периода.
				if ( $row->isPinned && $row->scheduledAt ) {
					while ( isset( $slots[ $i ] ) && $slots[ $i ]['scheduled_at'] <= $row->scheduledAt ) {
						++$i;
					}
				}
				continue;
			}
			$status = LessonStatus::fromValueOrDefault( $row->status );
			// T11.6: состоявшееся занятие (проведено или отмечена посещаемость) фиксирует
			// свою дату — это факт журнала, но ЗАНИМАЕТ слот в последовательности —
			// нерассказанный хвост раскладывается после него.
			if ( $row->isFact() ) {
				$previous = $i;
				if ( $row->scheduledAt ) {
					while ( isset( $slots[ $i ] ) && $slots[ $i ]['scheduled_at'] <= $row->scheduledAt ) {
						++$i;
					}
				}
				if ( $i === $previous ) {
					++$i;
				}
				continue;
			}
			// T11.6: отменённое/перенесённое ОСВОБОЖДАЕТ слот — хвост сдвигается вперёд
			// (слот не тратится, дата не переписывается).
			if ( $status->freesSlot() ) {
				continue;
			}
			if ( ! isset( $slots[ $i ] ) ) {
				// Слотов меньше, чем строк (курс больше периода, T1): хвост не «зависает»
				// на старой дате (напр. после укорачивания периода) — возвращается в пул
				// «Темы курса» без даты и закрепления, чтобы автор мог разместить его вручную
				// или вне расписания (Этап 4). held/индивидуальные сюда не попадают — они уже
				// отфильтрованы выше.
				if ( ! $this->clearSchedule( $row->id ) && $strict ) {
					throw new \RuntimeException( 'Не удалось снять дату занятия.' );
				}
				continue;
			}
			$updated = $this->wpdb->update(
				$this->table,
				array_merge(
					array(
						'scheduled_at' => $slots[ $i ]['scheduled_at'],
						'ends_at'      => $slots[ $i ]['ends_at'],
						// Кабинет дня недели (Эпик 10): переносится из расписания в занятие.
						'room_id'      => ! empty( $slots[ $i ]['room'] ) ? (int) $slots[ $i ]['room'] : null,
					),
					$this->deadlinesFollowing( $row, $slots[ $i ]['scheduled_at'] )
				),
				array( 'id' => $row->id )
			);
			if ( false === $updated && $strict ) {
				throw new \RuntimeException( 'Не удалось изменить дату занятия.' );
			}
			$i++;
		}
	}

	/**
	 * Отменяет распределение группы: снимает дату/закрепление/кабинет со всех
	 * непроведённых групповых занятий (индивидуальные, проведённые и с отмеченной
	 * посещаемостью — не трогаем, это исторический факт журнала). Темы возвращаются
	 * в пул «Темы курса».
	 *
	 * @return int Количество затронутых строк.
	 */
	public function unscheduleAll( int $groupId, bool $strict = false ): int {
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		$result = $this->wpdb->query(
			$this->wpdb->prepare(
				"UPDATE %i gl SET gl.scheduled_at = NULL, gl.ends_at = NULL, gl.room_id = NULL, gl.is_pinned = 0, gl.status = 'scheduled'
				 WHERE gl.group_id = %d AND gl.kind != %s AND gl.status != 'held'
				   AND NOT EXISTS( SELECT 1 FROM %i a WHERE a.group_lesson_id = gl.id )",
				$this->table,
				$groupId,
				LessonKind::Individual->value,
				TableName::Attendance->prefixed()
			)
		);
		if ( false === $result && $strict ) {
			throw new \RuntimeException( 'Не удалось снять распределение занятий.' );
		}
		return (int) $result;
	}

	public function setVisibility( int $id, string $visibility, ?string $openedAt ): bool {
		$data = array( 'visibility' => $visibility );
		if ( null !== $openedAt ) {
			$data['opened_at'] = $openedAt;
		}
		$result = $this->wpdb->update( $this->table, $data, array( 'id' => $id ) );
		return false !== $result;
	}

	public function setWorkIdsSnapshot( int $id, array $workIds ): bool {
		$result = $this->wpdb->update(
			$this->table,
			array( 'work_ids_snapshot' => json_encode( $workIds ) ),
			array( 'id' => $id )
		);
		return false !== $result;
	}

	public function setExtraWorkIds( int $id, array $workIds ): bool {
		$result = $this->wpdb->update(
			$this->table,
			array( 'extra_work_ids' => json_encode( $workIds ) ),
			array( 'id' => $id )
		);
		return false !== $result;
	}

	public function setStepSettingsOverrides( int $id, array $overrides ): bool {
		$result = $this->wpdb->update(
			$this->table,
			array( 'step_settings_overrides' => wp_json_encode( $overrides ) ),
			array( 'id' => $id )
		);
		return false !== $result;
	}

	/**
	 * Дедлайны работ занятия (T12.2, D13): work_id => 'Y-m-d H:i:s'.
	 *
	 * @param array<int,string> $deadlines
	 */
	public function setWorkDeadlines( int $id, array $deadlines ): bool {
		$result = $this->wpdb->update(
			$this->table,
			array( 'work_deadlines' => wp_json_encode( $deadlines ) ),
			array( 'id' => $id )
		);
		return false !== $result;
	}

	public function setRoom( int $id, ?int $roomId ): bool {
		return false !== $this->wpdb->update(
			$this->table,
			array( 'room_id' => $roomId ),
			array( 'id' => $id )
		);
	}

	/** Своя ссылка на трансляцию занятия; null — вернуться к ссылке группы. */
	public function setBroadcastUrl( int $id, ?string $url ): bool {
		return false !== $this->wpdb->update(
			$this->table,
			array( 'broadcast_url' => $url ),
			array( 'id' => $id )
		);
	}

	/**
	 * ID строк одного дополнительного занятия для части группы (`extra_key`): по строке на ученика,
	 * время и ссылки общие. Запись занятия принадлежит всем строкам сразу. Включает саму строку;
	 * у занятия без `extra_key` — только она.
	 *
	 * @return int[]
	 */
	public function extraSiblingIds( GroupLessonDTO $lesson ): array {
		if ( null === $lesson->extraKey ) {
			return array( $lesson->id );
		}
		$ids = $this->wpdb->get_col(
			$this->wpdb->prepare(
				'SELECT id FROM %i WHERE group_id = %d AND extra_key = %s ORDER BY id ASC',
				$this->table,
				$lesson->groupId,
				$lesson->extraKey
			)
		);
		return array() !== $ids ? array_map( 'intval', $ids ) : array( $lesson->id );
	}

	/**
	 * Сами строки одного дополнительного занятия для части группы (`extra_key`), а не только их ID
	 * ({@see self::extraSiblingIds()}): экран «Работы» считает по ним сдачи каждого ученика. Включает
	 * саму строку; у занятия без `extra_key` — только она.
	 *
	 * @return GroupLessonDTO[]
	 */
	public function listExtraSiblings( GroupLessonDTO $lesson ): array {
		if ( null === $lesson->extraKey ) {
			return array( $lesson );
		}
		$rows = $this->wpdb->get_results(
			$this->wpdb->prepare(
				'SELECT * FROM %i WHERE group_id = %d AND extra_key = %s ORDER BY id ASC',
				$this->table,
				$lesson->groupId,
				$lesson->extraKey
			),
			ARRAY_A
		);
		return $rows ? array_map( [ GroupLessonDTO::class, 'fromArray' ], $rows ) : array( $lesson );
	}

	/** Указатель записи занятия (модуль VideoLibrary пишет `s3://{bucket}/{key}`). */
	public function setRecordingUrl( int $id, ?string $url ): bool {
		return false !== $this->wpdb->update(
			$this->table,
			array( 'recording_url' => $url ),
			array( 'id' => $id )
		);
	}

	/** Внешняя ссылка на запись занятия (облако; вставляет преподаватель). */
	public function setRecordingLink( int $id, ?string $url ): bool {
		return false !== $this->wpdb->update(
			$this->table,
			array( 'recording_link' => $url ),
			array( 'id' => $id )
		);
	}

	/** Отмена шага «Трансляция» занятия: записи не будет, напоминание «без записи» не показывается. */
	public function setRecordingSkipped( int $id, bool $skipped ): bool {
		return false !== $this->wpdb->update(
			$this->table,
			array( 'recording_skipped' => $skipped ? 1 : 0 ),
			array( 'id' => $id )
		);
	}

	/** План/факт занятия (V4: `held` при привязке записи фиксирует дату от reflow). */
	public function setStatus( int $id, LessonStatus $status ): bool {
		return false !== $this->wpdb->update(
			$this->table,
			array( 'status' => $status->value ),
			array( 'id' => $id )
		);
	}

	/**
	 * Занятия группы в календарный день (кандидаты резолва записи, V4).
	 *
	 * @param string $day День 'Y-m-d' в TZ сайта (scheduled_at — локальный wall-clock).
	 *
	 * @return GroupLessonDTO[]
	 */
	public function listByGroupAndDay( int $groupId, string $day ): array {
		$rows = $this->wpdb->get_results(
			$this->wpdb->prepare(
				'SELECT ' . $this->topicColumns() . ' FROM %i gl WHERE gl.group_id = %d AND DATE(gl.scheduled_at) = %s ORDER BY gl.scheduled_at ASC',
				TableName::Attendance->prefixed(),
				$this->table,
				$groupId,
				$day
			),
			ARRAY_A
		);
		return array_map( [ GroupLessonDTO::class, 'fromArray' ], $rows ?: array() );
	}

	/**
	 * Проведённые занятия без записи (З3): `status = held`, пусты и `recording_url`, и `recording_link`.
	 * Источник алёрта «запись не привязалась» в админке — авто-матч VideoLibrary
	 * мог не сработать, ссылку вставляют вручную. Свежие сверху.
	 *
	 * @return GroupLessonDTO[]
	 */
	public function listHeldWithoutRecording( int $limit = 50 ): array {
		$rows = $this->wpdb->get_results(
			$this->wpdb->prepare(
				"SELECT * FROM %i gl WHERE status = 'held' AND " . $this->noRecordingCondition() . "
				 ORDER BY scheduled_at DESC LIMIT %d",
				$this->table,
				$limit
			),
			ARRAY_A
		);
		return array_map( [ GroupLessonDTO::class, 'fromArray' ], $rows ?: array() );
	}

	/** Сколько проведённых занятий осталось без записи (счётчик алёрта, З3). */
	public function countHeldWithoutRecording(): int {
		return (int) $this->wpdb->get_var(
			$this->wpdb->prepare(
				"SELECT COUNT(*) FROM %i gl WHERE status = 'held' AND " . $this->noRecordingCondition(),
				$this->table
			)
		);
	}

	/** Завершившиеся занятия без записи, включая не отмеченные как проведённые.
	 *
	 * @return GroupLessonDTO[]
	 */
	public function listPastWithoutRecording( string $now, int $limit = 50 ): array {
		$rows = $this->wpdb->get_results(
			$this->wpdb->prepare(
				'SELECT * FROM %i gl WHERE ' . $this->missingRecordingCondition() . ' ORDER BY scheduled_at DESC LIMIT %d',
				$this->table,
				$now,
				$limit
			),
			ARRAY_A
		);
		return array_map( array( GroupLessonDTO::class, 'fromArray' ), $rows ?: array() );
	}

	public function countPastWithoutRecording( string $now ): int {
		return (int) $this->wpdb->get_var(
			$this->wpdb->prepare(
				'SELECT COUNT(DISTINCT IF( extra_key IS NULL, CONCAT( \'i\', id ), CONCAT( group_id, \':\', extra_key ) )) FROM %i gl WHERE ' . $this->missingRecordingCondition(),
				$this->table,
				$now
			)
		);
	}

	private function noRecordingCondition(): string {
		return self::NO_RECORDING . ' AND ' . $this->sessionHeadSql() . ' IS NULL';
	}

	private function missingRecordingCondition(): string {
		return "(status = 'held' OR (status = 'scheduled' AND COALESCE(ends_at, DATE_ADD(scheduled_at, INTERVAL 3 HOUR)) < %s))
			AND " . $this->noRecordingCondition();
	}

	/**
	 * Занятия (любого вида), закончившиеся в интервале ($from, $to], без записи — кандидаты
	 * «не прикреплена запись» преподавателю. Отменённые и перенесённые не в счёт; без `ends_at`
	 * конец — час от начала (как в {@see listGroupEndedBetween()}).
	 *
	 * @return GroupLessonDTO[]
	 */
	public function listEndedBetweenWithoutRecording( string $from, string $to ): array {
		$rows = $this->wpdb->get_results(
			$this->wpdb->prepare(
				"SELECT * FROM %i gl
				 WHERE status IN ('scheduled','held') AND scheduled_at IS NOT NULL
				   AND COALESCE( ends_at, DATE_ADD( scheduled_at, INTERVAL 60 MINUTE ) ) > %s
				   AND COALESCE( ends_at, DATE_ADD( scheduled_at, INTERVAL 60 MINUTE ) ) <= %s
				   AND " . $this->noRecordingCondition(),
				$this->table,
				$from,
				$to
			),
			ARRAY_A
		);
		return array_map( array( GroupLessonDTO::class, 'fromArray' ), $rows ?: array() );
	}

	/**
	 * Индивидуальные занятия преподавателя в календарный день по всем его группам (V4).
	 * Эффективный препод: `teacher_user_id` занятия, иначе `teacher_id` группы.
	 *
	 * @param string $day День 'Y-m-d' в TZ сайта.
	 *
	 * @return GroupLessonDTO[]
	 */
	public function listIndividualByTeacherAndDay( int $teacherUserId, string $day ): array {
		$groups = TableName::Groups->prefixed();
		$rows   = $this->wpdb->get_results(
			$this->wpdb->prepare(
				"SELECT gl.* FROM %i gl
				 JOIN %i g ON g.id = gl.group_id
				 WHERE gl.kind = %s
				   AND DATE(gl.scheduled_at) = %s
				   AND ( gl.teacher_user_id = %d OR ( gl.teacher_user_id IS NULL AND g.teacher_id = %d ) )
				 ORDER BY gl.scheduled_at ASC",
				$this->table,
				$groups,
				LessonKind::Individual->value,
				$day,
				$teacherUserId,
				$teacherUserId
			),
			ARRAY_A
		);
		return array_map( [ GroupLessonDTO::class, 'fromArray' ], $rows ?: array() );
	}

	public function setLessonId( int $id, int $lessonId ): bool {
		$result = $this->wpdb->update(
			$this->table,
			array( 'lesson_id' => $lessonId ),
			array( 'id' => $id ),
			array( '%d' ),
			array( '%d' )
		);
		return false !== $result;
	}

	/**
	 * Меняет местами данные учеников двух строк программы: сдачи, прогресс шагов, попытки заданий,
	 * проверки ответа и попытки контрольных (не экзаменов вне курса). Нужны для замены темы: решения
	 * и оценки принадлежат теме и едут вместе с ней, посещаемость остаётся на занятии.
	 * Через временный ID 0 — уникальный ключ прогресса не должен совпасть посреди обмена.
	 * Вызывать внутри транзакции.
	 */
	public function swapLearningData( int $a, int $b ): void {
		$tables = array(
			TableName::Submissions->prefixed()        => '',
			TableName::LessonProgress->prefixed()     => '',
			TableName::TaskAttempts->prefixed()       => '',
			TableName::WorkTaskChecks->prefixed()     => '',
			TableName::AssessmentAttempts->prefixed() => ' AND exam_participation_id IS NULL',
		);

		foreach ( $tables as $table => $extra ) {
			$this->reassign( $table, $a, 0, $extra );
			$this->reassign( $table, $b, $a, $extra );
			$this->reassign( $table, 0, $b, $extra );
		}
	}

	/** Перемещает только результаты темы; дополнительные работы остаются на своей дате. */
	public function swapLearningDataForTopics( int $a, int $b, array $firstExtras, array $secondExtras ): void {
		$tables = array(
			array( TableName::Submissions->prefixed(), 'work' ),
			array( TableName::LessonProgress->prefixed(), 'lesson' ),
			array( TableName::TaskAttempts->prefixed(), 'attempt' ),
			array( TableName::WorkTaskChecks->prefixed(), 'work' ),
			array( TableName::AssessmentAttempts->prefixed(), 'assessment' ),
		);
		foreach ( $tables as [ $table, $kind ] ) {
			$count = $this->wpdb->get_var( $this->wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE group_lesson_id = %d', $table, 0 ) );
			if ( null === $count || (int) $count > 0 ) {
				throw new \RuntimeException( 'Временное место для переноса результатов занято или недоступно.' );
			}
		}
		foreach ( $tables as [ $table, $kind ] ) {
			$this->reassignTopic( $table, $kind, $a, 0, $firstExtras );
			$this->reassignTopic( $table, $kind, $b, $a, $secondExtras );
			$this->reassignTopic( $table, $kind, 0, $b, array() );
		}
	}

	private function reassignTopic( string $table, string $kind, int $from, int $to, array $extraIds ): void {
		$extraIds = array_values( array_unique( array_filter( array_map( 'intval', $extraIds ), static fn( int $id ): bool => $id > 0 ) ) );
		$sql = 'UPDATE %i SET group_lesson_id = %d WHERE group_lesson_id = %d';
		$args = array( $table, $to, $from );
		if ( 'assessment' === $kind ) {
			$sql .= ' AND exam_participation_id IS NULL';
		} elseif ( $extraIds && 'work' === $kind ) {
			$sql .= ' AND work_id NOT IN (' . implode( ',', $extraIds ) . ')';
		} elseif ( $extraIds && 'attempt' === $kind ) {
			$sql .= ' AND step_key NOT IN (' . implode( ',', array_fill( 0, count( $extraIds ), '%s' ) ) . ')';
			array_push( $args, ...array_map( static fn( int $id ): string => AttemptSource::workStepKey( $id ), $extraIds ) );
		}
		if ( false === $this->wpdb->query( $this->wpdb->prepare( $sql, ...$args ) ) ) {
			throw new \RuntimeException( 'Не удалось перенести результаты темы.' );
		}
	}

	private function reassign( string $table, int $from, int $to, string $extra ): void {
		// $extra — константный фрагмент из swapLearningData(), не пользовательский ввод.
		$this->wpdb->query(
			$this->wpdb->prepare( 'UPDATE %i SET group_lesson_id = %d WHERE group_lesson_id = %d' . $extra, $table, $to, $from ) // phpcs:ignore WordPress.DB.PreparedSQL
		);
	}

	/** Сколько разных учеников имеют по строке сдачи, прогресс или попытки (для предупреждений). */
	public function countLearningStudents( int $id ): int {
		$sub  = TableName::Submissions->prefixed();
		$prog = TableName::LessonProgress->prefixed();
		$att  = TableName::TaskAttempts->prefixed();

		return (int) $this->wpdb->get_var(
			$this->wpdb->prepare(
				'SELECT COUNT(*) FROM (
					SELECT student_person_id FROM %i WHERE group_lesson_id = %d
					UNION SELECT student_person_id FROM %i WHERE group_lesson_id = %d
					UNION SELECT student_person_id FROM %i WHERE group_lesson_id = %d
				) u',
				$sub, $id, $prog, $id, $att, $id
			)
		);
	}

	/** B2: смена ученика индивидуального занятия. */
	public function setStudentPersonId( int $id, int $personId ): bool {
		return false !== $this->wpdb->update(
			$this->table,
			array( 'student_person_id' => $personId ),
			array( 'id' => $id ),
			array( '%d' ),
			array( '%d' )
		);
	}

	public function remove( int $id ): bool {
		return (bool) $this->wpdb->delete( $this->table, array( 'id' => $id ) );
	}

	/** @return GroupLessonDTO[] Все строки программы (всех групп), ссылающиеся на эталонный урок. */
	public function listByLessonId( int $lessonId, bool $strict = false ): array {
		$rows = $this->wpdb->get_results(
			$this->wpdb->prepare(
				'SELECT * FROM %i WHERE lesson_id = %d',
				$this->table,
				$lessonId
			),
			ARRAY_A
		);
		if ( $strict && ( '' !== $this->wpdb->last_error || ! is_array( $rows ) ) ) {
			throw new \RuntimeException( 'Не удалось прочитать занятия урока.' );
		}
		return array_map( [ GroupLessonDTO::class, 'fromArray' ], $rows ?: array() );
	}

	public function countUsageByLesson( int $lessonId ): int {
		return (int) $this->wpdb->get_var(
			$this->wpdb->prepare(
				'SELECT COUNT(*) FROM %i WHERE lesson_id = %d',
				$this->table,
				$lessonId
			)
		);
	}

	public function deleteAllByGroup( int $groupId ): int {
		return (int) $this->wpdb->delete( $this->table, array( 'group_id' => $groupId ) );
	}

	/**
	 * ID уроков курса, у которых в любой из его групп групповое занятие уже наступило
	 * по дате ($now включительно). Отменённые/перенесённые слоты не считаются.
	 * Нужен странице курса преподавателя: «проведённые» уроки не сворачиваются.
	 *
	 * @return int[]
	 */
	public function listHeldLessonIdsByCourse( int $courseId, string $now ): array {
		$ids = $this->wpdb->get_col(
			$this->wpdb->prepare(
				"SELECT DISTINCT gl.lesson_id FROM %i gl
				 INNER JOIN %i g ON g.id = gl.group_id
				 WHERE g.course_id = %d AND gl.kind = 'group' AND gl.lesson_id IS NOT NULL
				   AND gl.status IN ('scheduled','held')
				   AND gl.scheduled_at IS NOT NULL AND gl.scheduled_at <= %s",
				$this->table,
				TableName::Groups->prefixed(),
				$courseId,
				$now
			)
		);
		return array_map( 'intval', $ids ?: array() );
	}

	/** Снимает ссылку на удаляемый кабинет со всех занятий (RoomAssignmentService). */
	public function clearRoomId( int $roomId ): int {
		return (int) $this->wpdb->update( $this->table, array( 'room_id' => null ), array( 'room_id' => $roomId ) );
	}

	/**
	 * Запланированные занятия, начинающиеся в интервале ($from, $to] — используется
	 * для уведомлений о дедлайне ДЗ к следующему занятию.
	 * `visibility` намеренно не фильтруется — расписание ученику видно всегда.
	 *
	 * @return GroupLessonDTO[]
	 */
	public function listStartingBetween( string $from, string $to ): array {
		$rows = $this->wpdb->get_results(
			$this->wpdb->prepare(
				"SELECT * FROM %i WHERE status = 'scheduled' AND scheduled_at > %s AND scheduled_at <= %s",
				$this->table,
				$from,
				$to
			),
			ARRAY_A
		);
		return array_map( [ GroupLessonDTO::class, 'fromArray' ], $rows ?: array() );
	}

	/**
	 * Занятия, открывшиеся ученикам в интервале ($since, $until] — кандидаты
	 * уведомления «Открыт урок»: либо открыты явно (`visibility = open`,
	 * `opened_at` в окне — ручное открытие, строка открытой группы), либо
	 * открываются лениво по дате (`hidden`, `scheduled_at` в окне; `visibility`
	 * в БД при этом не переписывается —
	 * {@see \Inc\Services\Course\LessonVisibilityService::effectiveVisibility()}),
	 * поэтому сервис различает «уже уведомляли» через `dedupe_key`, а не выборку.
	 *
	 * @return GroupLessonDTO[]
	 */
	public function listRecentlyOpened( string $since, string $until ): array {
		$rows = $this->wpdb->get_results(
			$this->wpdb->prepare(
				"SELECT * FROM %i
				 WHERE ( visibility = 'hidden' AND scheduled_at > %s AND scheduled_at <= %s )
				    OR ( visibility = 'open' AND opened_at > %s AND opened_at <= %s )",
				$this->table,
				$since,
				$until,
				$since,
				$until
			),
			ARRAY_A
		);
		return array_map( [ GroupLessonDTO::class, 'fromArray' ], $rows ?: array() );
	}

	/**
	 * Групповые занятия, начавшиеся в интервале ($from, $to] и не отменённые —
	 * момент «пришло следующее занятие»: дедлайн домашней работы прошлого
	 * занятия и проверка пропуска.
	 *
	 * @return GroupLessonDTO[]
	 */
	public function listGroupBeganBetween( string $from, string $to ): array {
		$rows = $this->wpdb->get_results(
			$this->wpdb->prepare(
				"SELECT * FROM %i WHERE kind != %s AND status IN ('scheduled','held') AND scheduled_at > %s AND scheduled_at <= %s",
				$this->table,
				LessonKind::Individual->value,
				$from,
				$to
			),
			ARRAY_A
		);
		return array_map( [ GroupLessonDTO::class, 'fromArray' ], $rows ?: array() );
	}

	/**
	 * Закончившиеся занятия индивидуальных групп (`groups.access_mode = 'individual'`), по которым нет ни одной отметки посещаемости.
	 * Отменённые и перенесённые не в счёт; без `ends_at` конец — час от начала (как в {@see listGroupEndedBetween()}).
	 *
	 * @return GroupLessonDTO[]
	 */
	public function listEndedInIndividualGroupsWithoutAttendance( string $now, int $limit = 200 ): array {
		$rows = $this->wpdb->get_results(
			$this->wpdb->prepare(
				"SELECT gl.* FROM %i gl
				 INNER JOIN %i g ON g.id = gl.group_id AND g.access_mode = 'individual'
				 WHERE gl.status IN ('scheduled','held') AND gl.scheduled_at IS NOT NULL
				   AND COALESCE( gl.ends_at, DATE_ADD( gl.scheduled_at, INTERVAL 60 MINUTE ) ) <= %s
				   AND " . $this->sessionHeadSql() . " IS NULL
				   AND NOT " . $this->sessionAttendanceSql() . "
				 ORDER BY gl.scheduled_at ASC LIMIT %d",
				$this->table,
				TableName::Groups->prefixed(),
				$now,
				TableName::Attendance->prefixed(),
				$limit
			),
			ARRAY_A
		);
		return array_map( [ GroupLessonDTO::class, 'fromArray' ], $rows ?: array() );
	}

	/**
	 * Групповые занятия, закончившиеся в интервале ($from, $to], с флагом
	 * отметок посещаемости — кандидаты «не заполнен журнал». Без `ends_at`
	 * конец — час от начала.
	 *
	 * @return GroupLessonDTO[]
	 */
	public function listGroupEndedBetween( string $from, string $to ): array {
		$rows = $this->wpdb->get_results(
			$this->wpdb->prepare(
				'SELECT gl.*, ' . $this->sessionAttendanceSql() . " AS has_attendance FROM %i gl
				 WHERE gl.kind != %s AND gl.status IN ('scheduled','held') AND gl.scheduled_at IS NOT NULL
				   AND " . $this->sessionHeadSql() . " IS NULL
				   AND COALESCE( gl.ends_at, DATE_ADD( gl.scheduled_at, INTERVAL 60 MINUTE ) ) > %s
				   AND COALESCE( gl.ends_at, DATE_ADD( gl.scheduled_at, INTERVAL 60 MINUTE ) ) <= %s",
				TableName::Attendance->prefixed(),
				$this->table,
				LessonKind::Individual->value,
				$from,
				$to
			),
			ARRAY_A
		);
		return array_map( [ GroupLessonDTO::class, 'fromArray' ], $rows ?: array() );
	}

	/**
	 * Открытые (видимые ученику) занятия с каким-либо дедлайном — кандидаты cron-продюсера
	 * «дедлайн скоро/просрочен» ({@see \Inc\Services\Profile\NotificationCronService}).
	 * Per-work разбор (какие именно работы и какой у них эффективный дедлайн) — на сервисе.
	 *
	 * @return GroupLessonDTO[]
	 */
	public function listWithDeadlines(): array {
		$rows = $this->wpdb->get_results(
			$this->wpdb->prepare(
				"SELECT * FROM %i WHERE visibility = 'open' AND ( homework_due_at IS NOT NULL OR work_deadlines IS NOT NULL )",
				$this->table
			),
			ARRAY_A
		);
		return array_map( [ GroupLessonDTO::class, 'fromArray' ], $rows ?: array() );
	}

	/**
	 * Program rows for the authorized groups, preserving position within each group.
	 * @param int[] $groupIds Group IDs.
	 * @return array<int, GroupLessonDTO[]>
	 */
	public function listByGroups( array $groupIds ): array {
		$result = array();
		foreach ( array_chunk( array_values( array_unique( $groupIds ) ), 500 ) as $ids ) {
			$placeholders = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
			$rows = $this->wpdb->get_results( $this->wpdb->prepare(
				'SELECT ' . $this->topicColumns() . " FROM %i gl WHERE gl.group_id IN ($placeholders) ORDER BY gl.group_id ASC, gl.position ASC",
				array_merge( array( TableName::Attendance->prefixed(), $this->table ), $ids )
			), ARRAY_A );
			foreach ( $rows ?: array() as $row ) {
				$dto = GroupLessonDTO::fromArray( $row );
				$result[ $dto->groupId ][] = $dto;
			}
		}
		return $result;
	}

}
