<?php

declare( strict_types=1 );

namespace Inc\Repositories\WPDBRepositories;

use Inc\DTO\Enrollment\StudentRecordDTO;
use Inc\DTO\Enrollment\StudentRecordInputDTO;
use Inc\Enums\Enrollment\EnrollmentStatus;
use Inc\Enums\Settings\TableName;

/**
 * Class StudentRecordRepository
 *
 * Репозиторий для работы с записями студентов (StudentRecord).
 *
 * @package Inc\Repositories\WPDBRepositories
 *
 * ### Основные обязанности:
 *
 * 1. **CRUD-операции** — создание, чтение, обновление записей студентов.
 * 2. **Поиск по различным критериям** — по студенту, родителю, группе, статусу.
 * 3. **Удаление групп** — массовое удаление записей группы с возвратом ID студентов и родителей.
 * 4. **Отчисление** — обновление статуса на Expelled с фиксацией причины.
 *
 * ### Архитектурная роль:
 *
 * Инкапсулирует вызовы $wpdb для прямых SQL-запросов.
 * Использует DTO StudentRecordDTO для типобезопасной передачи данных.
 * Таблица содержит информацию о зачислении студента: группа, период, статус,
 * а также ссылки на родителя и данные договора/приказа.
 */
class StudentRecordRepository {

	private \wpdb $wpdb;
	private string $table;

	/**
	 * Конструктор репозитория.
	 *
	 * @param \wpdb|null $wpdb Глобальный объект базы данных WordPress
	 */
	public function __construct( ?\wpdb $wpdb = null ) {
		$this->wpdb  = $wpdb ?? $GLOBALS['wpdb'];
		$this->table = TableName::StudentRecords->prefixed();
	}

	/**
	 * Находит запись студента по ID.
	 *
	 * @param int $id ID записи
	 *
	 * @return StudentRecordDTO|null
	 */
	public function find( int $id ): ?StudentRecordDTO {
		$row = $this->wpdb->get_row(
			$this->wpdb->prepare( 'SELECT * FROM %i WHERE id = %d LIMIT 1', $this->table, $id ),
			ARRAY_A
		);

		return $row ? StudentRecordDTO::fromArray( $row ) : null;
	}

	public function findForUpdate( int $id ): ?StudentRecordDTO {
		$row = $this->wpdb->get_row(
			$this->wpdb->prepare( 'SELECT * FROM %i WHERE id = %d FOR UPDATE', $this->table, $id ),
			ARRAY_A
		);
		return $row ? StudentRecordDTO::fromArray( $row ) : null;
	}

	/**
	 * Условие «запись не в общей (дополнительной) группе» (`groups.is_shared`). Запись общей группы — доступ к курсу
	 * поверх основной, а не зачисление: «группа ученика», «оставшиеся записи» и аудитория экзамена её не учитывают.
	 * Плейсхолдер `%i` — таблица групп.
	 */
	private const NOT_SHARED_SQL = ' AND ( group_id IS NULL OR group_id NOT IN ( SELECT id FROM %i WHERE is_shared = 1 OR self_paced_course_id IS NOT NULL ) )';

	/**
	 * Находит все записи студента (включая архивные).
	 *
	 * @param int  $studentPersonId ID студента
	 * @param bool $includeShared   false — без записей общих и служебных самостоятельных групп (основное зачисление)
	 *
	 * @return StudentRecordDTO[]
	 */
	public function findByStudent( int $studentPersonId, bool $includeShared = true ): array {
		$sql  = 'SELECT * FROM %i WHERE student_person_id = %d' . ( $includeShared ? '' : self::NOT_SHARED_SQL ) . ' ORDER BY enrolled_at DESC';
		$args = array( $this->table, $studentPersonId );
		if ( ! $includeShared ) {
			$args[] = TableName::Groups->prefixed();
		}

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		$rows = $this->wpdb->get_results( $this->wpdb->prepare( $sql, $args ), ARRAY_A );

		return array_map( fn( array $r ) => StudentRecordDTO::fromArray( $r ), $rows ?: array() );
	}

	/**
	 * Находит активные записи студента (статус Active).
	 *
	 * @param int  $studentPersonId ID студента
	 * @param bool $includeShared   false — без записей общих и служебных самостоятельных групп (основное зачисление)
	 *
	 * @return StudentRecordDTO[]
	 */
	public function findActiveByStudent( int $studentPersonId, bool $includeShared = true ): array {
		$sql  = 'SELECT * FROM %i WHERE student_person_id = %d AND status = %s' . ( $includeShared ? '' : self::NOT_SHARED_SQL ) . ' ORDER BY enrolled_at DESC';
		$args = array( $this->table, $studentPersonId, EnrollmentStatus::Active->value );
		if ( ! $includeShared ) {
			$args[] = TableName::Groups->prefixed();
		}

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		$rows = $this->wpdb->get_results( $this->wpdb->prepare( $sql, $args ), ARRAY_A );

		return array_map( fn( array $r ) => StudentRecordDTO::fromArray( $r ), $rows ?: array() );
	}

	/**
	 * Находит «основную» активную запись студента: последнюю по дате зачисления, не в общей или служебной группе.
	 * Из неё берутся группа ученика, школа и ФИО в списках экзаменов и карточках.
	 *
	 * @param int $studentPersonId ID студента
	 *
	 * @return StudentRecordDTO|null
	 */
	public function findActiveByStudentFirst( int $studentPersonId ): ?StudentRecordDTO {
		$row = $this->wpdb->get_row(
			$this->wpdb->prepare(
				'SELECT * FROM %i WHERE student_person_id = %d AND status = %s' . self::NOT_SHARED_SQL . ' ORDER BY enrolled_at DESC LIMIT 1',
				$this->table,
				$studentPersonId,
				EnrollmentStatus::Active->value,
				TableName::Groups->prefixed()
			),
			ARRAY_A
		);

		return $row ? StudentRecordDTO::fromArray( $row ) : null;
	}

	/**
	 * Находит активные записи студентов в указанной группе.
	 *
	 * @param int $groupId ID группы
	 *
	 * @return StudentRecordDTO[]
	 */
	public function findActiveByGroupId( int $groupId ): array {
		$rows = $this->wpdb->get_results(
			$this->wpdb->prepare(
				'SELECT * FROM %i WHERE group_id = %d AND status = %s ORDER BY enrolled_at DESC',
				$this->table,
				$groupId,
				EnrollmentStatus::Active->value
			),
			ARRAY_A
		);

		return array_map( fn( array $r ) => StudentRecordDTO::fromArray( $r ), $rows ?: array() );
	}

	/** @param int[] $groupIds @return array<int, StudentRecordDTO[]> */
	public function findActiveByGroups( array $groupIds ): array {
		$result = array();
		foreach ( array_chunk( array_values( array_unique( $groupIds ) ), 500 ) as $ids ) {
			$in = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
			$rows = $this->wpdb->get_results( $this->wpdb->prepare(
				"SELECT * FROM %i WHERE group_id IN ($in) AND status = %s ORDER BY group_id ASC, enrolled_at DESC",
				array_merge( array( $this->table ), $ids, array( EnrollmentStatus::Active->value ) )
			), ARRAY_A );
			if ( ! is_array( $rows ) || '' !== $this->wpdb->last_error ) {
				throw new \RuntimeException( 'Не удалось прочитать активные записи учеников.' );
			}
			foreach ( $rows as $row ) {
				$record = StudentRecordDTO::fromArray( $row );
				$result[ $record->groupId ][] = $record;
			}
		}
		return $result;
	}

	/**
	 * Активный состав разрешённых групп для расписания: только поля подписи и подсчёта.
	 * @param int[] $groupIds
	 * @return array<int, array{count:int,names:array<int,string>}>
	 */
	public function activeRostersByGroups( array $groupIds ): array {
		$result = array();
		foreach ( array_chunk( array_values( array_unique( $groupIds ) ), 500 ) as $ids ) {
			$placeholders = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
			$rows = $this->wpdb->get_results( $this->wpdb->prepare(
				"SELECT group_id, student_person_id, snapshot_last_name, snapshot_first_name FROM %i WHERE group_id IN ($placeholders) AND status = %s ORDER BY group_id ASC, enrolled_at DESC",
				array_merge( array( $this->table ), $ids, array( EnrollmentStatus::Active->value ) )
			), ARRAY_A );
			if ( ! is_array( $rows ) || '' !== $this->wpdb->last_error ) {
				throw new \RuntimeException( 'Не удалось прочитать состав групп.' );
			}
			foreach ( $rows as $row ) {
				$gid = (int) $row['group_id'];
				$result[ $gid ] ??= array( 'count' => 0, 'names' => array() );
				++$result[ $gid ]['count'];
				$result[ $gid ]['names'][ (int) $row['student_person_id'] ] = trim( ( $row['snapshot_last_name'] ?? '' ) . ' ' . ( $row['snapshot_first_name'] ?? '' ) );
			}
		}
		return $result;
	}

	/**
	 * Находит активные записи, где указанный пользователь является родителем.
	 *
	 * @param int $parentPersonId ID родителя
	 *
	 * @return StudentRecordDTO[]
	 */
	public function findActiveByParent( int $parentPersonId ): array {
		$rows = $this->wpdb->get_results(
			$this->wpdb->prepare(
				'SELECT * FROM %i WHERE parent_person_id = %d AND status = %s ORDER BY enrolled_at DESC',
				$this->table,
				$parentPersonId,
				EnrollmentStatus::Active->value
			),
			ARRAY_A
		);

		return array_map( fn( array $r ) => StudentRecordDTO::fromArray( $r ), $rows ?: array() );
	}

	/**
	 * Проверяет, есть ли у студента какие-либо записи (любой статус).
	 *
	 * @param int $studentPersonId ID студента
	 *
	 * @return bool
	 */
	public function hasAnyRecord( int $studentPersonId ): bool {
		return 0 < (int) $this->wpdb->get_var(
				$this->wpdb->prepare(
					'SELECT COUNT(*) FROM %i WHERE student_person_id = %d',
					$this->table,
					$studentPersonId
				)
			);
	}

	/**
	 * Проверяет, есть ли у родителя какие-либо записи (любой статус).
	 *
	 * @param int $parentPersonId ID родителя
	 *
	 * @return bool
	 */
	public function hasAnyRecordForParent( int $parentPersonId ): bool {
		return 0 < (int) $this->wpdb->get_var(
				$this->wpdb->prepare(
					'SELECT COUNT(*) FROM %i WHERE parent_person_id = %d',
					$this->table,
					$parentPersonId
				)
			);
	}

	/**
	 * Находит все записи родителя (любой статус).
	 *
	 * @param int $parentPersonId ID родителя
	 *
	 * @return StudentRecordDTO[]
	 */
	public function findAllByParent( int $parentPersonId ): array {
		$rows = $this->wpdb->get_results(
			$this->wpdb->prepare(
				'SELECT * FROM %i WHERE parent_person_id = %d ORDER BY enrolled_at DESC',
				$this->table,
				$parentPersonId
			),
			ARRAY_A
		);
		return array_map( fn( array $r ) => StudentRecordDTO::fromArray( $r ), $rows ?: array() );
	}

	/**
	 * Находит все записи группы (любой статус).
	 *
	 * @param int $groupId ID группы
	 *
	 * @return StudentRecordDTO[]
	 */
	public function findAllByGroup( int $groupId ): array {
		$rows = $this->wpdb->get_results(
			$this->wpdb->prepare(
				'SELECT * FROM %i WHERE group_id = %d ORDER BY enrolled_at DESC',
				$this->table,
				$groupId
			),
			ARRAY_A
		);
		return array_map( fn( array $r ) => StudentRecordDTO::fromArray( $r ), $rows ?: array() );
	}

	/**
	 * Удаляет все записи группы и возвращает уникальные IDs затронутых учеников и родителей.
	 * Используется при удалении группы.
	 *
	 * @param int $groupId ID группы
	 *
	 * @return array{ students: int[], parents: int[] }
	 */
	public function deleteAllByGroupAndCollect( int $groupId ): array {
		// Получаем список студентов и родителей в группе
		$rows = $this->wpdb->get_results(
			$this->wpdb->prepare(
				'SELECT student_person_id, parent_person_id FROM %i WHERE group_id = %d AND is_trial = 0',
				$this->table,
				$groupId
			),
			ARRAY_A
		);

		// Ученики с временным доступом в сироты не идут: их физлицом и учёткой владеет
		// заявка (каскад удаления ученика снёс бы и её) — снимается доступ вместе с ней.
		$studentIds = array_values( array_unique( array_column( $rows ?: array(), 'student_person_id' ) ) );
		$parentIds  = array_values( array_unique( array_filter( array_column( $rows ?: array(), 'parent_person_id' ) ) ) );

		$hasTrial = 0 < (int) $this->wpdb->get_var(
			$this->wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE group_id = %d AND is_trial = 1', $this->table, $groupId )
		);

		// Удаляем все записи группы
		if ( ! empty( $rows ) || $hasTrial ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			$this->wpdb->query(
				$this->wpdb->prepare( 'DELETE FROM %i WHERE group_id = %d', $this->table, $groupId )
			);
		}

		return array(
			'students' => array_map( 'intval', $studentIds ),
			'parents'  => array_map( 'intval', $parentIds ),
		);
	}

	/**
	 * Удаляет все записи ученика (любой статус, любая группа).
	 *
	 * @param int $studentPersonId ID студента
	 *
	 * @return int Количество удалённых записей
	 */
	public function deleteAllByStudent( int $studentPersonId ): int {
		return (int) $this->wpdb->query(
			$this->wpdb->prepare( 'DELETE FROM %i WHERE student_person_id = %d', $this->table, $studentPersonId )
		);
	}

	/**
	 * Количество уникальных учеников в группе (для UI-предупреждения перед удалением).
	 *
	 * @param int $groupId ID группы
	 *
	 * @return int
	 */
	public function countUniqueStudentsByGroup( int $groupId ): int {
		return (int) $this->wpdb->get_var(
			$this->wpdb->prepare(
				'SELECT COUNT(DISTINCT student_person_id) FROM %i WHERE group_id = %d',
				$this->table,
				$groupId
			)
		);
	}

	/**
	 * Число активных записей группы.
	 *
	 * @param int $groupId       ID группы
	 * @param int $exceptTrialOf Не считать запись временного доступа этого ученика: зачисление заменяет её
	 *                           настоящей, поэтому индивидуальная группа с его же доступом свободна для него (0 — считать все)
	 */
	public function countActiveByGroup( int $groupId, int $exceptTrialOf = 0 ): int {
		return (int) $this->wpdb->get_var(
			$this->wpdb->prepare(
				"SELECT COUNT(*) FROM %i WHERE group_id = %d AND status = 'active' AND NOT ( is_trial = 1 AND student_person_id = %d )",
				$this->table,
				$groupId,
				$exceptTrialOf
			)
		);
	}

	/** Active roster sizes without hydrating student records; zero-count groups are included. */
	public function countActiveByGroups( array $groupIds ): array {
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $groupIds ), static fn( int $id ): bool => $id > 0 ) ) );
		$counts = array_fill_keys( $ids, 0 );
		foreach ( array_chunk( $ids, 500 ) as $batch ) {
			$placeholders = implode( ', ', array_fill( 0, count( $batch ), '%d' ) );
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- Generated integer placeholders only.
			$rows = $this->wpdb->get_results( $this->wpdb->prepare( "SELECT group_id, COUNT(*) AS total FROM %i WHERE group_id IN ($placeholders) AND status = %s GROUP BY group_id", array_merge( array( $this->table ), $batch, array( EnrollmentStatus::Active->value ) ) ), ARRAY_A );
			foreach ( $rows ?? array() as $row ) {
				$counts[ (int) $row['group_id'] ] = (int) $row['total'];
			}
		}
		return $counts;
	}

	/**
	 * Проверяет наличие активной записи студента в группе.
	 *
	 * @param int $studentPersonId ID студента
	 * @param int  $groupId         ID группы
	 * @param bool $includeTrial    Учитывать запись временного доступа (зачисление её заменяет — там false)
	 *
	 * @return bool
	 */
	public function existsActive( int $studentPersonId, int $groupId, bool $includeTrial = true ): bool {
		return 0 < (int) $this->wpdb->get_var(
				$this->wpdb->prepare(
					'SELECT COUNT(*) FROM %i WHERE student_person_id = %d AND group_id = %d AND status = %s AND is_trial <= %d',
					$this->table,
					$studentPersonId,
					$groupId,
					EnrollmentStatus::Active->value,
					$includeTrial ? 1 : 0
				)
			);
	}

	/**
	 * Записи временного доступа ученика (до зачисления, без родителя и договора).
	 *
	 * @param int $studentPersonId ID ученика
	 *
	 * @return StudentRecordDTO[]
	 */
	public function findTrialByStudent( int $studentPersonId ): array {
		$rows = $this->wpdb->get_results(
			$this->wpdb->prepare(
				'SELECT * FROM %i WHERE student_person_id = %d AND is_trial = 1 ORDER BY id',
				$this->table,
				$studentPersonId
			),
			ARRAY_A
		);

		return array_map( fn( array $r ) => StudentRecordDTO::fromArray( $r ), $rows ?: array() );
	}

	/**
	 * Все действующие записи временного доступа.
	 *
	 * @return StudentRecordDTO[]
	 */
	public function findActiveTrials(): array {
		$rows = $this->wpdb->get_results(
			$this->wpdb->prepare( 'SELECT * FROM %i WHERE is_trial = 1 AND status = %s ORDER BY id', $this->table, EnrollmentStatus::Active->value ),
			ARRAY_A
		);

		return array_map( fn( array $r ) => StudentRecordDTO::fromArray( $r ), $rows ?: array() );
	}

	/**
	 * Записи временного доступа нескольких учеников одним запросом (таблица заявок).
	 *
	 * @param int[] $studentPersonIds ID учеников
	 *
	 * @return array<int, StudentRecordDTO> ученик → его запись временного доступа
	 */
	public function findTrialByStudents( array $studentPersonIds ): array {
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $studentPersonIds ) ) ) );
		if ( empty( $ids ) ) {
			return array();
		}

		$placeholders = implode( ', ', array_fill( 0, count( $ids ), '%d' ) );

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $this->wpdb->get_results(
			$this->wpdb->prepare(
				"SELECT * FROM %i WHERE is_trial = 1 AND student_person_id IN ($placeholders) ORDER BY id",
				array_merge( array( $this->table ), $ids )
			),
			ARRAY_A
		);

		$result = array();
		foreach ( $rows ?: array() as $row ) {
			$record                              = StudentRecordDTO::fromArray( $row );
			$result[ $record->studentPersonId ] ??= $record;
		}

		return $result;
	}

	/**
	 * Удаляет записи временного доступа ученика: они не история обучения,
	 * а допуск до зачисления, поэтому не отчисляются, а стираются.
	 *
	 * @param int $studentPersonId ID ученика
	 *
	 * @return int Количество удалённых записей
	 */
	public function deleteTrialByStudent( int $studentPersonId ): int {
		return (int) $this->wpdb->query(
			$this->wpdb->prepare( 'DELETE FROM %i WHERE student_person_id = %d AND is_trial = 1', $this->table, $studentPersonId )
		);
	}

	/**
	 * Проверяет наличие записи студента в группе с указанным номером договора.
	 *
	 * Дедупликация при импорте: повторная загрузка того же файла не должна
	 * создавать дубль (проверка по любому статусу записи).
	 *
	 * @param int    $studentPersonId ID студента
	 * @param int    $groupId         ID группы
	 * @param string $contractNo      Номер договора
	 *
	 * @return bool
	 */
	public function existsByContract( int $studentPersonId, int $groupId, string $contractNo ): bool {
		return 0 < (int) $this->wpdb->get_var(
				$this->wpdb->prepare(
					'SELECT COUNT(*) FROM %i WHERE student_person_id = %d AND group_id = %d AND contract_no = %s',
					$this->table,
					$studentPersonId,
					$groupId,
					$contractNo
				)
			);
	}

	/**
	 * Создаёт новую запись студента.
	 *
	 * @param StudentRecordInputDTO $dto DTO с полями для вставки
	 *
	 * @return int ID созданной записи
	 */
	public function create( StudentRecordInputDTO $dto ): int {
		if ( EnrollmentStatus::Active->value === $dto->status && null !== $dto->groupId ) {
			$this->assertIndividualGroupHasRoom( $dto->groupId );
		}

		$this->wpdb->insert( $this->table, $dto->toArray() );
		return (int) $this->wpdb->insert_id;
	}

	/**
	 * В индивидуальной группе (`access_mode = 'individual'`) — не более одной активной записи.
	 *
	 * Проверка живёт здесь, потому что активные записи создают все пути зачисления (заявка, временный
	 * доступ, CSV-импорт, пакет предмета), и ни один не должен её обойти. Строка группы читается с
	 * `FOR UPDATE`: в транзакции зачисления два параллельных запроса встают в очередь, и второй
	 * видит первого.
	 *
	 * @throws \DomainException Если группа индивидуальная и ученик в ней уже есть.
	 */
	private function assertIndividualGroupHasRoom( int $groupId ): void {
		$row = $this->wpdb->get_row(
			$this->wpdb->prepare(
				"SELECT g.access_mode, ( SELECT COUNT(*) FROM %i r WHERE r.group_id = g.id AND r.status = 'active' ) AS active_count
				 FROM %i g WHERE g.id = %d FOR UPDATE",
				$this->table,
				TableName::Groups->prefixed(),
				$groupId
			)
		);

		if ( $row && 'individual' === $row->access_mode && (int) $row->active_count >= 1 ) {
			throw new \DomainException( 'В индивидуальной группе может быть только один ученик.' );
		}
	}

	/**
	 * Обновляет существующую запись студента.
	 *
	 * @param int   $id   ID записи
	 * @param array $data Массив обновляемых полей
	 *
	 * @return bool
	 */
	public function update( int $id, array $data ): bool {
		return false !== $this->wpdb->update( $this->table, $data, array( 'id' => $id ) );
	}

	/**
	 * Переводит запись студента в статус Expelled (отчислен).
	 *
	 * @param int         $id         ID записи
	 * @param string      $expelledAt Дата отчисления
	 * @param int         $userId     ID пользователя, выполнившего отчисление
	 * @param string|null $reason     Причина отчисления
	 *
	 * @return bool
	 */
	public function setExpelled( int $id, string $expelledAt, int $userId, ?string $reason ): bool {
		return $this->update( $id, array(
			'status'              => EnrollmentStatus::Expelled->value,
			'expelled_at'         => $expelledAt,
			'expelled_by_user_id' => $userId,
			'expel_reason'        => $reason,
			'updated_at'          => current_time( 'mysql', true ),
		) );
	}

	/**
	 * Закрывает запись общей группы: статус Finished (доступ к курсу закончился), без архива отчисленных.
	 *
	 * @param int $id ID записи
	 *
	 * @return bool
	 */
	public function setFinished( int $id ): bool {
		return $this->update( $id, array(
			'status'     => EnrollmentStatus::Finished->value,
			'updated_at' => current_time( 'mysql', true ),
		) );
	}

	/**
	 * Получает список записей с фильтрацией, пагинацией и сортировкой.
	 *
	 * @param array  $filters Массив фильтров (status, student_person_id, group_id, subject_key, reason)
	 * @param int    $page    Номер страницы
	 * @param int    $perPage Количество записей на странице
	 * @param string $orderby Поле сортировки: student_name|status|subject|group|enrolled_at
	 * @param string $order   Направление: ASC|DESC
	 *
	 * @return StudentRecordDTO[]
	 */
	public function list( array $filters = array(), int $page = 1, int $perPage = 20, string $orderby = 'enrolled_at', string $order = 'DESC' ): array {
		$offset = ( max( 1, $page ) - 1 ) * $perPage;
		[ $where, $args ] = $this->buildWhereClause( $filters, 'sr.' );

		$order       = 'ASC' === strtoupper( $order ) ? 'ASC' : 'DESC';
		$joinPersons = 'student_name' === $orderby;
		$orderExpr   = match ( $orderby ) {
			'student_name' => 'p.last_name, p.first_name',
			'status'       => 'sr.status',
			'subject'      => 'g.subject_key',
			'group'        => 'g.name',
			default        => 'sr.enrolled_at',
		};

		$joinsSql = 'LEFT JOIN %i g ON g.id = sr.group_id';
		$joinArgs = array( TableName::Groups->prefixed() );
		if ( $joinPersons ) {
			$joinsSql  .= ' LEFT JOIN %i p ON p.id = sr.student_person_id';
			$joinArgs[] = TableName::Persons->prefixed();
		}

		$sqlArgs = array_merge( array( $this->table ), $joinArgs, array_slice( $args, 1 ), array( $perPage, $offset ) );

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		$rows = $this->wpdb->get_results(
			$this->wpdb->prepare(
				"SELECT sr.* FROM %i sr {$joinsSql} {$where} ORDER BY {$orderExpr} {$order} LIMIT %d OFFSET %d",
				...$sqlArgs
			),
			ARRAY_A
		);

		return array_map( fn( array $r ) => StudentRecordDTO::fromArray( $r ), $rows ?: array() );
	}

	/**
	 * Получает количество записей по фильтрам.
	 *
	 * @param array $filters Массив фильтров
	 *
	 * @return int
	 */
	public function count( array $filters = array() ): int {
		[ $where, $args ] = $this->buildWhereClause( $filters, 'sr.' );
		$sqlArgs = array_merge( array( $this->table, TableName::Groups->prefixed() ), array_slice( $args, 1 ) );

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		return (int) $this->wpdb->get_var(
			$this->wpdb->prepare( "SELECT COUNT(*) FROM %i sr LEFT JOIN %i g ON g.id = sr.group_id {$where}", ...$sqlArgs )
		);
	}

	/**
	 * Возвращает уникальные student_person_id с пагинацией и сортировкой.
	 *
	 * @param array  $filters Массив фильтров (status, group_id, subject_key, student_name)
	 * @param int    $page    Номер страницы
	 * @param int    $perPage Количество записей на странице; 0 — без пагинации (все)
	 * @param string $orderby Поле сортировки: student_name|enrolled_at
	 * @param string $order   Направление: ASC|DESC
	 *
	 * @return int[]
	 */
	public function listDistinctStudentIds( array $filters = array(), int $page = 1, int $perPage = 20, string $orderby = 'enrolled_at', string $order = 'DESC' ): array {
		$offset = ( max( 1, $page ) - 1 ) * $perPage;
		[ $where, $args ] = $this->buildWhereClause( $filters, 'sr.' );

		$order     = 'ASC' === strtoupper( $order ) ? 'ASC' : 'DESC';
		$orderExpr = 'student_name' === $orderby ? 'MIN(p.last_name), MIN(p.first_name)' : 'MAX(sr.enrolled_at)';

		$joinsSql = 'LEFT JOIN %i g ON g.id = sr.group_id';
		$joinArgs = array( TableName::Groups->prefixed() );
		if ( $this->needsPersonsJoin( $filters, $orderby ) ) {
			$joinsSql  .= ' LEFT JOIN %i p ON p.id = sr.student_person_id';
			$joinArgs[] = TableName::Persons->prefixed();
		}

		$limitSql  = $perPage > 0 ? 'LIMIT %d OFFSET %d' : '';
		$limitArgs = $perPage > 0 ? array( $perPage, $offset ) : array();
		$sqlArgs   = array_merge( array( $this->table ), $joinArgs, array_slice( $args, 1 ), $limitArgs );

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		$rows = $this->wpdb->get_col(
			$this->wpdb->prepare(
				"SELECT sr.student_person_id FROM %i sr {$joinsSql} {$where} GROUP BY sr.student_person_id ORDER BY {$orderExpr} {$order} {$limitSql}",
				...$sqlArgs
			)
		);

		return array_map( 'intval', $rows ?: array() );
	}

	/**
	 * Все уникальные person_id активных зачислений (status=active), без пагинации.
	 *
	 * @return int[]
	 */
	public function allActiveStudentPersonIds(): array {
		$rows = $this->wpdb->get_col(
			$this->wpdb->prepare(
				'SELECT DISTINCT student_person_id FROM %i WHERE status = %s',
				$this->table,
				'active'
			)
		);

		return array_map( 'intval', $rows ?: array() );
	}

	/**
	 * Количество уникальных учеников по фильтрам.
	 *
	 * @param array $filters Массив фильтров
	 *
	 * @return int
	 */
	public function countDistinctStudents( array $filters = array() ): int {
		[ $where, $args ] = $this->buildWhereClause( $filters, 'sr.' );

		$joinsSql = 'LEFT JOIN %i g ON g.id = sr.group_id';
		$joinArgs = array( TableName::Groups->prefixed() );
		if ( $this->needsPersonsJoin( $filters ) ) {
			$joinsSql  .= ' LEFT JOIN %i p ON p.id = sr.student_person_id';
			$joinArgs[] = TableName::Persons->prefixed();
		}

		$sqlArgs = array_merge( array( $this->table ), $joinArgs, array_slice( $args, 1 ) );

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		return (int) $this->wpdb->get_var(
			$this->wpdb->prepare( "SELECT COUNT(DISTINCT sr.student_person_id) FROM %i sr {$joinsSql} {$where}", ...$sqlArgs )
		);
	}

	/**
	 * Нужен ли JOIN таблицы лиц: по ней идёт и сортировка по ФИО, и поиск.
	 * Счётчик и выборка обязаны решать это одинаково, иначе номера страниц
	 * считаются по одному набору строк, а показывается другой.
	 *
	 * @param array  $filters Фильтры выборки
	 * @param string $orderby Поле сортировки (у счётчика сортировки нет)
	 *
	 * @return bool
	 */
	private function needsPersonsJoin( array $filters, string $orderby = '' ): bool {
		return 'student_name' === $orderby || '' !== trim( (string) ( $filters['student_name'] ?? '' ) );
	}

	/**
	 * Формирует WHERE-условие и массив параметров для prepare.
	 *
	 * @param array $filters Массив фильтров
	 *
	 * @return array{0: string, 1: array}
	 */
	public function countByGroupAndPerson( int $groupId, int $personId ): int {
		return (int) $this->wpdb->get_var(
			$this->wpdb->prepare(
				'SELECT COUNT(*) FROM %i WHERE group_id = %d AND student_person_id = %d',
				$this->table,
				$groupId,
				$personId
			)
		);
	}

	public function countByGroupAndParent( int $groupId, int $parentPersonId ): int {
		return (int) $this->wpdb->get_var(
			$this->wpdb->prepare(
				'SELECT COUNT(*) FROM %i WHERE group_id = %d AND parent_person_id = %d',
				$this->table,
				$groupId,
				$parentPersonId
			)
		);
	}

	/** @return object[] Все записи ученика в группе (любые статусы). */
	/** @return \Inc\DTO\Enrollment\StudentRecordDTO[] Все записи ученика в группе (любые статусы). */
	public function findAllByStudentAndGroup( int $studentPersonId, int $groupId ): array {
		$rows = $this->wpdb->get_results(
			$this->wpdb->prepare(
				'SELECT * FROM %i WHERE student_person_id = %d AND group_id = %d ORDER BY enrolled_at ASC',
				$this->table,
				$studentPersonId,
				$groupId
			),
			ARRAY_A
		);
		return array_map( fn( array $r ) => StudentRecordDTO::fromArray( $r ), $rows ?: array() );
	}

	/**
	 * Формирует WHERE-условие и массив параметров для prepare.
	 *
	 * @param array  $filters Массив фильтров (status, student_person_id, group_id, subject_key, reason)
	 * @param string $prefix  Префикс алиаса основной таблицы в SQL (напр. 'sr.'), пусто — без алиаса
	 *
	 * @return array{0: string, 1: array}
	 */
	private function buildWhereClause( array $filters, string $prefix = '' ): array {
		$where = 'WHERE 1=1';
		$args  = array( $this->table );

		// Фильтр по статусу (поддерживает массив статусов)
		if ( ! empty( $filters['status'] ) ) {
			$status = $filters['status'];
			if ( is_array( $status ) ) {
				$placeholders = implode( ', ', array_fill( 0, count( $status ), '%s' ) );
				$where       .= " AND {$prefix}status IN ({$placeholders})";
				array_push( $args, ...$status );
			} else {
				$where  .= " AND {$prefix}status = %s";
				$args[] = $status;
			}
		}

		// Фильтр по ID студента
		if ( ! empty( $filters['student_person_id'] ) ) {
			$where  .= " AND {$prefix}student_person_id = %d";
			$args[] = (int) $filters['student_person_id'];
		}

		// Фильтр по группе
		if ( ! empty( $filters['group_id'] ) ) {
			$where  .= " AND {$prefix}group_id = %d";
			$args[] = (int) $filters['group_id'];
		}

		// Фильтр по предмету (требует LEFT JOIN groups g на стороне вызывающего метода)
		if ( ! empty( $filters['subject_key'] ) ) {
			$where  .= ' AND g.subject_key = %s';
			$args[] = (string) $filters['subject_key'];
		}

		// Поиск по ФИО ученика — по строке «Фамилия Имя Отчество» целиком, а не
		// по отдельным колонкам: в таблице показано именно оно, и вводят его же.
		// Требует JOIN лиц как `p` на стороне вызывающего метода
		// ({@see needsPersonsJoin()}).
		$studentName = trim( (string) ( $filters['student_name'] ?? '' ) );
		if ( '' !== $studentName ) {
			$where .= " AND CONCAT_WS(' ', p.last_name, p.first_name, p.middle_name) LIKE %s";
			$args[] = '%' . $this->wpdb->esc_like( $studentName ) . '%';
		}

		// Фильтр по причине отчисления (совпадение по префиксу — учитывает "Другое:<текст>")
		if ( ! empty( $filters['reason'] ) ) {
			$where  .= " AND {$prefix}expel_reason LIKE %s";
			$args[] = $this->wpdb->esc_like( (string) $filters['reason'] ) . '%';
		}

		return array( $where, $args );
	}
}