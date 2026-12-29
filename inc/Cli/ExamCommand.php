<?php

declare( strict_types=1 );

namespace Inc\Cli;

use Inc\Contracts\ServiceInterface;
use Inc\Controllers\System\CronController;
use Inc\Services\Exam\ExamAudienceResolver;
use Inc\Services\Exam\ExamAccessGuard;
use Inc\Repositories\WPDBRepositories\ExamSessionRepository;
use Inc\Enums\Exam\ExamEventStatus;
use Inc\Enums\Exam\ExamSessionStatus;
use Inc\Services\Exam\ExamTickLock;
use Inc\Services\Exam\ExamTickService;
use Inc\Repositories\WPDBRepositories\StudentRecordRepository;
use Inc\Repositories\WPDBRepositories\GroupsRepository;
use WP_CLI;

/**
 * WP-CLI команды для экзаменов.
 *
 * @package Inc\Cli
 */
class ExamCommand implements ServiceInterface {

	public function __construct(
		private readonly ExamAudienceResolver     $audience,
		private readonly StudentRecordRepository  $records,
		private readonly GroupsRepository         $groups,
		private readonly ExamTickLock             $tickLock,
		private readonly ExamTickService          $ticks,
		private readonly ExamSessionRepository $sessions,
		private readonly ExamAccessGuard $access,
	) {}

	public function register(): void {
		if ( ! defined( 'WP_CLI' ) ) {
			return;
		}

		WP_CLI::add_command( 'fs-lms exam audience', array( $this, 'audience' ) );
		WP_CLI::add_command( 'fs-lms exam tick', array( $this, 'tick' ) );
		WP_CLI::add_command( 'fs-lms exam responsibility-audit', array( $this, 'responsibilityAudit' ) );
	}

	/** Инвентаризирует ответственных и незавершённые работы без изменения данных. */
	public function responsibilityAudit(): void {
		$rows = $this->sessions->responsibilityRows();
		$eligible = array();
		foreach ( $rows as &$row ) {
			$userId = (int) $row['responsible_user_id'];
			$subject = (string) $row['subject_key'];
			$eligible[ $subject ][ $userId ] ??= $this->access->canBeResponsible( $userId, $subject );
			$row['eligible'] = $eligible[ $subject ][ $userId ];
			$row['needs_assignment'] = ! $row['eligible']
				&& ExamEventStatus::Cancelled->value !== $row['event_status']
				&& ExamSessionStatus::Cancelled->value !== $row['session_status'];
		}
		unset( $row );
		WP_CLI::line( json_encode( array(
			'session_count' => count( $rows ),
			'needs_assignment' => count( array_filter( $rows, static fn( array $row ): bool => $row['needs_assignment'] ) ),
			'sessions' => $rows,
		), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR ) );
	}

	/**
	 * Выполнить минутный тик экзаменов вручную: автоистечение попыток, неявки и напоминания; либо освобождение истёкших броней гостей; либо доставка событий в ленту уведомлений.
	 *
	 * Тот же код и та же блокировка, что у cron: второй одновременный запуск не выполняется.
	 *
	 * ## OPTIONS
	 *
	 * [--name=<name>]
	 * : Какой тик запускать.
	 * ---
	 * default: auto-expire
	 * options:
	 *   - auto-expire
	 *   - hold-release
	 *   - outbox
	 * ---
	 *
	 * [--at=<unix>]
	 * : Подождать до этого момента (секунды Unix) и только потом запустить тик — для стенда start-vs-missed.
	 *
	 * ## EXAMPLES
	 *
	 *     wp fs-lms exam tick
	 *     wp fs-lms exam tick --name=auto-expire
	 *     wp fs-lms exam tick --name=hold-release
	 *     wp fs-lms exam tick --name=outbox
	 *
	 * @param array $args       Позиционные аргументы
	 * @param array $assoc_args Именованные аргументы
	 */
	public function tick( array $args, array $assoc_args ): void {
		$name   = (string) ( $assoc_args['name'] ?? 'auto-expire' );
		$result = null;

		// Стенд: все процессы загружают WordPress заранее и стартуют в одну секунду.
		$at = (float) ( $assoc_args['at'] ?? 0 );
		if ( $at > microtime( true ) ) {
			usleep( (int) ( ( $at - microtime( true ) ) * 1_000_000 ) );
		}

		if ( 'hold-release' === $name ) {
			$lock = CronController::EXAM_HOLD_RELEASE_LOCK;
			$run  = function () use ( &$result ): void {
				$result = sprintf( 'Освобождено броней: %d.', $this->ticks->releaseHolds() );
			};
		} elseif ( 'outbox' === $name ) {
			$lock = CronController::EXAM_OUTBOX_LOCK;
			$run  = function () use ( &$result ): void {
				$result = sprintf( 'Доставлено событий: %d.', $this->ticks->deliverEvents() );
			};
		} elseif ( 'auto-expire' === $name ) {
			$lock = CronController::EXAM_AUTO_EXPIRE_LOCK;
			$run  = function () use ( &$result ): void {
				$counts = $this->ticks->autoExpireTick();
				$result = sprintf( 'Завершено попыток: %d, проставлено неявок: %d, завершено проведений: %d, напоминаний: %d.', $counts['expired'], $counts['missed'], $counts['completed'], $counts['reminders'] );
			};
		} else {
			WP_CLI::error( sprintf( 'Неизвестный тик «%s»: допустимы auto-expire, hold-release и outbox.', $name ) );
			return;
		}

		if ( ! $this->tickLock->run( $lock, $run ) ) {
			WP_CLI::warning( 'Тик уже выполняется.' );
			return;
		}

		if ( null === $result ) {
			// Исключение тика поглощено ExamTickLock (cron не должен падать) и записано в журнал.
			WP_CLI::error( 'Тик завершился с ошибкой — подробности в журнале.' );
		}

		WP_CLI::success( $result );
	}

	/**
	 * Вывести аудиторию предмета (активные ученики групп).
	 *
	 * ## OPTIONS
	 *
	 * <subject_key>
	 * : Ключ предмета (например, inf_ege)
	 *
	 * [--format=<table|count>]
	 * : Формат вывода (table или count)
	 * ---
	 * default: table
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp fs-lms exam audience inf_ege
	 *     wp fs-lms exam audience inf_oge --format=count
	 *
	 * @param array $args       Позиционные аргументы
	 * @param array $assoc_args Именованные аргументы
	 */
	public function audience( array $args, array $assoc_args ): void {
		$subjectKey = $args[0] ?? '';
		$format = $assoc_args['format'] ?? 'table';

		$studentIds = $this->audience->studentPersonIds( $subjectKey );

		if ( empty( $studentIds ) ) {
			if ( 0 === count( $this->groups->findBySubjectKey( $subjectKey ) ) ) {
				WP_CLI::warning( 'Групп предмета нет.' );
			}

			if ( 'count' === $format ) {
				WP_CLI::line( '0' );
			} else {
				WP_CLI::line( 'Всего: 0' );
			}
			return;
		}

		if ( 'count' === $format ) {
			WP_CLI::line( (string) count( $studentIds ) );
			return;
		}

		// Таблица: person_id, ФИО, группы
		$rows = array();
		foreach ( $studentIds as $personId ) {
			$records = $this->records->findActiveByStudent( $personId );

			$fullName = '';
			$groups = array();

			foreach ( $records as $record ) {
				if ( empty( $fullName ) ) {
					$fullName = trim( $record->snapshotLastName . ' ' . $record->snapshotFirstName );
				}

				$group = $this->groups->findById( $record->groupId );
				if ( null !== $group && null === $group->deleted_at ) {
					$groups[] = $group->name;
				}
			}

			$rows[] = array(
				'person_id' => $personId,
				'full_name' => $fullName,
				'groups'    => implode( ', ', array_unique( $groups ) ),
			);
		}

		WP_CLI\Utils\format_items( 'table', $rows, array( 'person_id', 'full_name', 'groups' ) );

		WP_CLI::line( 'Всего: ' . count( $studentIds ) );
	}
}
