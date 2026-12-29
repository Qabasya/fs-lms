<?php
/**
 * Проведения экзаменов и их сеансы: черновик, правка, публикация со снимком варианта, отмена (SPEC §3, §12).
 *
 * @package FS_LMS
 */

declare( strict_types=1 );

namespace Inc\Services\Exam;

use Inc\DTO\Exam\ExamEventDTO;
use Inc\DTO\Exam\ExamSessionDTO;
use Inc\Enums\Exam\ExamEventStatus;
use Inc\Enums\Exam\ExamLogAction;
use Inc\Enums\Exam\ExamOutboxEvent;
use Inc\Enums\Exam\ExamRegistrationStatus;
use Inc\Enums\Exam\ExamSessionStatus;
use Inc\Enums\Exam\GuestApplicationState;
use Inc\Enums\Log\ErrorCode;
use Inc\Managers\Assessment\AssessmentManager;
use Inc\Repositories\WPDBRepositories\AssessmentAttemptRepository;
use Inc\Repositories\WPDBRepositories\ExamAccessTokenRepository;
use Inc\Repositories\WPDBRepositories\ExamEventRepository;
use Inc\Repositories\WPDBRepositories\ExamGuestApplicationRepository;
use Inc\Repositories\WPDBRepositories\ExamRegistrationRepository;
use Inc\Repositories\WPDBRepositories\ExamSessionRepository;
use Inc\Shared\CodedException;
use Inc\Shared\Traits\TransactionRunner;

/**
 * Проведения экзаменов и их сеансы: черновик, правка, публикация со снимком варианта, отмена (SPEC §3, §12).
 *
 * **Права.** Каждый публичный метод первой строкой проверяет право: `canManageSubject` для создания, `canManageEvent` для остального.
 * Отказ — `CodedException( ExamAccess )`.
 *
 * **Транзакции и блокировки.** Тело каждой операции — одна транзакция с повтором при взаимной блокировке, поэтому оно не имеет
 * внешних побочных эффектов. Первый оператор — блокирующее чтение проведения; всё, что нужно для его выбора, читается до `START TRANSACTION`
 * (раннее чтение — только для отказа по праву). Порядок блокировок: проведение → кабинет → сеанс(ы) по возрастанию ID.
 * Регистрации идут другим путём (участие → сеансы) и проведение не блокируют, поэтому цикла нет.
 *
 * **Время.** Дата, время и «запись открыта/закрыта» приходят местными, хранятся в UTC; перевод — только через {@see ExamTime}.
 *
 * **Версии.** Правка принимает `expectedVersion` из формы; расхождение — `ExamStale`.
 */
class ExamEventService {

	use TransactionRunner;

	/** Получает политику вариантов, кабинеты и связанные записи для согласованных изменений проведения. */
	public function __construct(
		private readonly ExamEventRepository $events,
		private readonly ExamSessionRepository $sessions,
		private readonly ExamRegistrationRepository $registrations,
		private readonly AssessmentAttemptRepository $attempts,
		private readonly ExamAccessGuard $guard,
		private readonly ExamVariantPolicy $variants,
		private readonly ExamRoomService $rooms,
		private readonly ExamFormatRegistry $formats,
		private readonly AssessmentManager $assessments,
		private readonly ExamOutbox $outbox,
		private readonly ExamTime $time,
		private readonly ExamRegistrationService $registrationService,
		private readonly ExamHoldService $holds,
		private readonly ExamGuestApplicationRepository $guestApplications,
		private readonly ExamLaunchChecklist $checklist,
		private readonly ExamAccessTokenRepository $tokens,
		private readonly ExamVariantMutex $variantMutex,
	) {}

	/**
	 * Создаёт черновик проведения; владелец — вызывающий.
	 *
	 * @param array<string, mixed> $input `subject_key`, `title`, `description`, `period_from`, `period_to`, `registration_opens_at`,
	 *                                    `registration_closes_at`, `default_assessment_id`, `guest_registration_enabled`.
	 *
	 * @throws CodedException Предмет недоступен пользователю или поля проведения некорректны.
	 */
	public function createDraft( int $actorUserId, array $input ): ExamEventDTO {
		$subjectKey = trim( (string) ( $input['subject_key'] ?? '' ) );
		if ( '' === $subjectKey || ! $this->guard->canManageSubject( $actorUserId, $subjectKey ) ) {
			throw $this->noAccess();
		}

		$fields = $this->eventFields( $input, $subjectKey );
		$now    = $this->time->nowUtc();

		$id = $this->events->insert(
			array_merge(
				$fields,
				array(
					'subject_key'   => $subjectKey,
					'owner_user_id' => $actorUserId,
					'status'        => ExamEventStatus::Draft->value,
					'version'       => 1,
					'created_at'    => $now,
					'updated_at'    => $now,
				)
			)
		);

		ExamLogAction::EventCreated->record(
			array(
				'event_id' => $id,
				'actor'    => $actorUserId,
				'context'  => array( 'title' => (string) ( $fields['title'] ?? '' ) ),
			)
		);

		return $this->reload( $id );
	}

	/**
	 * Правит проведение: те же проверки, что при создании; предмет не меняется.
	 *
	 * @param array<string, mixed> $input Те же поля, что у {@see createDraft()}; `subject_key` игнорируется.
	 *
	 * @throws CodedException Нет доступа, проведение недоступно для правки, версия устарела или сеансы вне нового периода.
	 */
	public function updateEvent( int $actorUserId, int $eventId, array $input, int $expectedVersion ): ExamEventDTO {
		$early = $this->requireEvent( $eventId );
		$this->assertCanManage( $actorUserId, $early );

		$fields = $this->eventFields( $input, $early->subjectKey );
		if ( 1 === (int) $fields['guest_registration_enabled'] ) {
			$this->assertGuestLaunchReady( $early );
		}

		$updated = $this->inTransactionWithRetry(
			function () use ( $eventId, $fields, $expectedVersion ): ExamEventDTO {
				$event = $this->lockEvent( $eventId );
				$this->assertEditable( $event );
				$this->assertVersion( $event->version, $expectedVersion );

				foreach ( $this->sessions->findByEvent( $eventId ) as $session ) {
					if ( ExamSessionStatus::Cancelled->value === $session->status ) {
						continue;
					}
					$day = substr( $this->time->toLocal( $session->scheduledAt ), 0, 10 );
					if ( $day < $fields['period_from'] || $day > $fields['period_to'] ) {
						throw new CodedException( ErrorCode::ExamInput, 'Есть сеансы вне нового периода проведения.' );
					}
					// Сеанс только для гостей без записи гостей — запись на него невозможна: сначала покажите его ученикам.
					if ( 0 === (int) $fields['guest_registration_enabled'] && ! $session->visibleToStudents ) {
						throw new CodedException( ErrorCode::ExamInput, 'Есть сеансы только для гостей: включите их показ ученикам или оставьте запись гостей по ссылкам школ.' );
					}
				}

				if ( ! $this->events->update( $eventId, $fields, $expectedVersion ) ) {
					throw $this->stale();
				}

				// Срок ссылок школ равен закрытию записи: сдвинули закрытие — выданные ссылки сдвигаются вместе с ним.
				if ( $fields['registration_closes_at'] !== $event->registrationClosesAt ) {
					$this->tokens->setInvitationExpiryByEvent( $eventId, $fields['registration_closes_at'] );
				}

				return $this->reload( $eventId );
			}
		);

		ExamLogAction::EventUpdated->record( array( 'event_id' => $eventId, 'actor' => $actorUserId ) );

		return $updated;
	}

	/**
	 * Создаёт или правит сеанс. Конец и вместимость во входе нет: конец — начало плюс длительность формата, вместимость — места кабинета.
	 *
	 * @param array<string, mixed> $input `date` (`Y-m-d`), `time` (`H:i`) — местные; `assessment_id`; `room_id`; `visible_to_students?` (false — сеанс только для гостей; не прислан — не меняется, у нового — виден).
	 * @param ?int                 $sessionId       null — новый сеанс.
	 * @param ?int                 $expectedVersion Версия сеанса из формы (для правки обязательна).
	 *
	 * @throws CodedException Нет доступа, поля сеанса некорректны, версия устарела или изменение нарушает правила варианта и кабинета.
	 * @throws \RuntimeException Сохранённый сеанс не найден при повторном чтении.
	 */
	public function saveSession( int $actorUserId, int $eventId, array $input, ?int $sessionId, ?int $expectedVersion ): ExamSessionDTO {
		return $this->variantMutex->run( fn (): ExamSessionDTO => $this->saveSessionLocked( $actorUserId, $eventId, $input, $sessionId, $expectedVersion ) );
	}

	/** Передача уже назначенного сеанса, включая начатые или завершённые работы. */
	public function reassignResponsible( int $actorUserId, int $eventId, int $sessionId, int $responsible, int $expectedVersion ): ExamSessionDTO {
		$event = $this->requireEvent( $eventId );
		$this->assertCanManage( $actorUserId, $event );
		$this->assertResponsible( $actorUserId, $responsible, $event->subjectKey );
		$previous = 0;
		$saved = $this->inTransactionWithRetry( function () use ( $actorUserId, $eventId, $sessionId, $responsible, $expectedVersion, &$previous ): ExamSessionDTO {
			$event = $this->lockEvent( $eventId );
			$session = $this->sessions->findForUpdate( $sessionId );
			if ( null === $session || $session->eventId !== $eventId ) {
				throw new CodedException( ErrorCode::ExamNotFound, 'Сеанс не найден.' );
			}
			$this->assertVersion( $session->version, $expectedVersion );
			if ( ExamEventStatus::Cancelled->value === $event->status || ExamSessionStatus::Cancelled->value === $session->status ) {
				throw new CodedException( ErrorCode::ExamState, 'Сеанс отменён: изменить его нельзя.' );
			}
			$this->assertResponsible( $actorUserId, $responsible, $event->subjectKey );
			$previous = $session->responsibleUserId;
			if ( $previous === $responsible ) {
				return $session;
			}
			if ( ! $this->sessions->update( $sessionId, array( 'responsible_user_id' => $responsible ), $expectedVersion ) ) {
				throw $this->stale();
			}
			return $this->sessions->find( $sessionId ) ?? throw new \RuntimeException( 'Сеанс не найден после сохранения.' );
		} );
		if ( $previous !== $responsible ) {
			ExamLogAction::SessionUpdated->record( array(
				'event_id' => $eventId, 'session_id' => $sessionId, 'actor' => $actorUserId,
				'context' => array( 'changes' => array( 'responsible_user_id' => array( $previous, $responsible ) ) ),
			) );
		}
		return $saved;
	}

	private function assertResponsible( int $actorUserId, int $responsible, string $subjectKey ): void {
		if ( ! $this->guard->canAssignResponsible( $actorUserId ) ) {
			throw $this->noAccess();
		}
		if ( ! $this->guard->canBeResponsible( $responsible, $subjectKey ) ) {
			throw new CodedException( ErrorCode::ExamInput, 'Выберите действующего преподавателя этого направления.' );
		}
	}

	private function saveSessionLocked( int $actorUserId, int $eventId, array $input, ?int $sessionId, ?int $expectedVersion ): ExamSessionDTO {
		$early = $this->requireEvent( $eventId );
		$this->assertCanManage( $actorUserId, $early );

		if ( null !== $sessionId ) {
			$current = $this->sessions->find( $sessionId );
			if ( null === $current || $current->eventId !== $eventId ) {
				throw new CodedException( ErrorCode::ExamNotFound, 'Сеанс не найден.' );
			}
			if ( null === $expectedVersion ) {
				throw $this->stale();
			}
		}

		$responsible = array_key_exists( 'responsible_user_id', $input ) ? (int) $input['responsible_user_id'] : null;
		if ( null === $sessionId && null === $responsible ) {
			throw new CodedException( ErrorCode::ExamInput, 'Выберите действующего преподавателя этого направления.' );
		}
		if ( null !== $responsible ) {
			$this->assertResponsible( $actorUserId, $responsible, $early->subjectKey );
		}

		$date         = $this->dateOf( $input['date'] ?? '', 'Укажите дату сеанса.' );
		$time         = $this->timeOf( $input['time'] ?? '' );
		$assessmentId = (int) ( $input['assessment_id'] ?? 0 );
		$roomId       = (int) ( $input['room_id'] ?? 0 );

		if ( $date < $early->periodFrom || $date > $early->periodTo ) {
			throw new CodedException( ErrorCode::ExamInput, 'Дата сеанса вне периода проведения.' );
		}
		if ( $roomId <= 0 ) {
			throw new CodedException( ErrorCode::ExamRoom, 'Выберите кабинет.' );
		}
		// Скрыть сеанс от учеников можно, только если на него есть кому записываться: гости по ссылкам школ включены.
		$visible = array_key_exists( 'visible_to_students', $input ) ? (bool) $input['visible_to_students'] : null;
		if ( false === $visible && ! $early->guestRegistrationEnabled ) {
			throw new CodedException( ErrorCode::ExamInput, 'Чтобы скрыть сеанс от учеников, включите запись гостей по ссылкам школ в настройках проведения.' );
		}

		$this->variants->assert( $assessmentId, $early->subjectKey );
		$assessment = $this->assessments->get( $assessmentId );
		$format     = null !== $assessment ? $this->formats->for( $assessment->kind, $assessment->subjectKey ) : null;
		if ( null === $format ) {
			throw new CodedException( ErrorCode::ExamState, 'Формат экзамена недоступен: модуль экзаменов выключен.' );
		}

		$rawAdditional = $input['additional_assessment_ids'] ?? ( $current->additionalAssessmentIds ?? array() );
		if ( ! is_array( $rawAdditional ) || count( $rawAdditional ) > 20 ) {
			throw new CodedException( ErrorCode::ExamInput, 'Некорректный список дополнительных вариантов.' );
		}
		$additional = ExamSessionDTO::decodeAdditionalIds( $rawAdditional, $assessmentId );
		if ( $additional && ! $assessment->kind->isHybridExam() ) {
			throw new CodedException( ErrorCode::ExamState, 'Несколько вариантов доступны только для бумажного экзамена.' );
		}
		foreach ( $additional as $id ) {
			$this->variants->assert( $id, $early->subjectKey );
			$other = $this->assessments->get( $id );
			if ( null === $other || $other->kind !== $assessment->kind ) {
				throw new CodedException( ErrorCode::ExamState, 'Все варианты сеанса должны иметь одинаковый формат.' );
			}
		}

		$startUtc = $this->time->toUtc( $date . ' ' . $time . ':00' );
		$endUtc   = $this->time->addMinutes( $startUtc, $format->durationMinutes );

		// Меняется только показ (вариант, начало и кабинет те же): время, вместимость и кабинет не пересчитываются и не проверяются,
		// иначе начатый или прошедший сеанс нельзя было бы скрыть, а смена длительности формата считалась бы переносом.
		$peek        = null !== $sessionId ? $this->sessions->find( $sessionId ) : null;
		$visibleOnly = null !== $visible && null !== $peek && $peek->assessmentId === $assessmentId && $peek->additionalAssessmentIds === $additional && $peek->scheduledAt === $startUtc && $peek->roomId === $roomId;

		$saved = $this->inTransactionWithRetry(
			function () use ( $actorUserId, $eventId, $sessionId, $expectedVersion, $assessmentId, $additional, $roomId, $startUtc, $endUtc, $visible, $visibleOnly, $responsible ): ExamSessionDTO {
				$event = $this->lockEvent( $eventId );
				$this->assertEditable( $event );

				$room = null;
				if ( ! $visibleOnly ) {
					$this->rooms->lock( $roomId );
					$room = $this->rooms->assertUsable( $roomId, $event->subjectKey );
				}

				$current = null;
				if ( null !== $sessionId ) {
						$current = $this->sessions->findForUpdate( $sessionId );
					if ( null === $current || $current->eventId !== $eventId ) {
						throw new CodedException( ErrorCode::ExamNotFound, 'Сеанс не найден.' );
					}
					$this->assertVersion( $current->version, (int) $expectedVersion );
					if ( $visibleOnly ) {
						if ( ExamSessionStatus::Cancelled->value === $current->status ) {
							throw new CodedException( ErrorCode::ExamState, 'Сеанс отменён: изменить его нельзя.' );
						}
						if ( $current->assessmentId !== $assessmentId || $current->additionalAssessmentIds !== $additional || $current->scheduledAt !== $startUtc || $current->roomId !== $roomId ) {
							throw $this->stale();
						}
					} else {
						$this->assertSessionEditable( $current, $assessmentId, $startUtc, $endUtc, $roomId, $room->seats, $additional );
					}
				}

				if ( $visibleOnly ) {
					$fields = array();
				} else {
					$this->rooms->assertFree( $roomId, $startUtc, $endUtc, $current->id ?? 0 );

					$fields = array(
						'assessment_id'       => $assessmentId,
						'scheduled_at'        => $startUtc,
						'planned_end_at'      => $endUtc,
						'room_id'             => $roomId,
						'capacity'            => $room->seats,
					);
				}
				if ( null !== $responsible ) {
					$this->assertResponsible( $actorUserId, $responsible, $event->subjectKey );
					$fields['responsible_user_id'] = $responsible;
				}
				if ( ! $visibleOnly && ( $additional || ( $current?->additionalAssessmentIds ?? array() ) ) ) {
					$fields['additional_assessment_ids'] = (string) wp_json_encode( $additional );
				}
				if ( null !== $visible ) {
					$fields['visible_to_students'] = $visible ? 1 : 0;
				}

				if ( null === $current ) {
					$now = $this->time->nowUtc();
					$id  = $this->sessions->insert(
						array_merge(
							$fields,
							array(
								'event_id'       => $eventId,
								'occupied_count' => 0,
								'status'         => ExamSessionStatus::Open->value,
								'version'        => 1,
								'created_at'     => $now,
								'updated_at'     => $now,
							)
						)
					);
				} else {
						$id = $current->id;
					if ( ! $this->sessions->update( $id, $fields, (int) $expectedVersion ) ) {
						throw $this->stale();
					}
				}

				$this->addVariantsToPublishedSnapshot( $event, array_merge( array( $assessmentId ), $additional ) );

				$saved = $this->sessions->find( $id );
				if ( null === $saved ) {
					throw new \RuntimeException( 'Сеанс не найден после сохранения.' );
				}
				return $saved;
			}
		);

		( null === $sessionId ? ExamLogAction::SessionCreated : ExamLogAction::SessionUpdated )->record(
			array(
				'event_id'   => $eventId,
				'session_id' => $saved->id,
				'actor'      => $actorUserId,
				'context'    => array_filter(
					array(
						'scheduled_at_utc' => $startUtc,
						'room_id'          => $roomId,
						'responsible_user_id' => $saved->responsibleUserId,
						// Правка сеанса: что было до неё (создание — без «было»).
						'changes'          => null !== $peek ? array_filter(
							array(
								'scheduled_at_utc' => array( $peek->scheduledAt, $startUtc ),
								'room_id'          => array( $peek->roomId, $roomId ),
								'assessment_id'    => array( $peek->assessmentId, $assessmentId ),
								'responsible_user_id' => array( $peek->responsibleUserId, $responsible ?? $peek->responsibleUserId ),
								'visible_to_students' => array( (int) $peek->visibleToStudents, null === $visible ? (int) $peek->visibleToStudents : (int) $visible ),
							),
							static fn ( array $pair ): bool => (string) $pair[0] !== (string) $pair[1]
						) : array(),
					)
				),
			)
		);

		return $saved;
	}

	/**
	 * Удаляет сеанс, в котором нет действующих записей: пустой, отменённый или такой, где все записи
	 * отменены самими участниками. Отменённые и перенесённые записи (история) удаляются вместе с сеансом.
	 *
	 * Нельзя удалить: сеанс с попыткой, завершённый, с подтверждёнными/пропущенными записями, с бронями и
	 * действующими заявками гостей, а также пока не разосланы уведомления об отмене (иначе они потеряются).
	 *
	 * @throws CodedException Нет доступа, сеанс недоступен для правки либо в нём ещё есть записи.
	 */
	public function deleteSession( int $actorUserId, int $sessionId ): void {
		$this->variantMutex->run( fn () => $this->deleteSessionLocked( $actorUserId, $sessionId ) );
	}

	private function deleteSessionLocked( int $actorUserId, int $sessionId ): void {
		$session = $this->sessions->find( $sessionId );
		if ( null === $session ) {
			throw new CodedException( ErrorCode::ExamNotFound, 'Сеанс не найден.' );
		}
		$this->assertCanManage( $actorUserId, $this->requireEvent( $session->eventId ) );

		$this->inTransactionWithRetry(
			function () use ( $session ): void {
				$event = $this->lockEvent( $session->eventId );
				$this->assertEditable( $event );

				$locked = $this->sessions->findForUpdate( $session->id );
				if ( null === $locked ) {
						throw new CodedException( ErrorCode::ExamNotFound, 'Сеанс не найден.' );
				}
				if ( $locked->isLocked() ) {
					throw new CodedException( ErrorCode::ExamStarted, 'Сеанс уже начат: удалить его нельзя.' );
				}
				if ( ExamSessionStatus::Completed->value === $locked->status ) {
					throw new CodedException( ErrorCode::ExamState, 'Сеанс завершён: удалить его нельзя.' );
				}

				$rows = $this->registrations->listBySession( $locked->id );
				// У отменённого сеанса счётчик мест мог устареть после отмены записей.
				// Действующие записи и заявки при этом по-прежнему блокируют удаление.
				$occupiedOpenSession = ExamSessionStatus::Cancelled->value !== $locked->status && $locked->occupiedCount > 0;
				if ( $occupiedOpenSession || $this->hasLiveRegistration( $rows ) || $this->guestApplications->countActiveBySession( $locked->id ) > 0 ) {
					throw new CodedException( ErrorCode::ExamState, 'В сеансе есть записи: используйте отмену сеанса.' );
				}

				$registrationIds = array_map( static fn ( object $row ): int => (int) ( $row->id ?? 0 ), $rows );
				if ( $this->outbox->hasPending( 'session', array( $locked->id ) ) || $this->outbox->hasPending( 'registration', $registrationIds ) ) {
					throw new CodedException( ErrorCode::ExamState, 'Участникам ещё отправляются уведомления об отмене: повторите через минуту.' );
				}

				if ( array() !== $rows ) {
					$this->registrations->deleteBySession( $locked->id );
				}
				$this->sessions->delete( $locked->id );
			}
		);

		ExamLogAction::SessionDeleted->record( array( 'event_id' => $session->eventId, 'session_id' => $session->id, 'actor' => $actorUserId, 'context' => array( 'scheduled_at_utc' => $session->scheduledAt, 'room_id' => $session->roomId ) ) );
	}

	/**
	 * Есть ли среди записей сеанса те, что нельзя удалять: любые, кроме отменённых и перенесённых.
	 *
	 * @param object[] $rows
	 */
	private function hasLiveRegistration( array $rows ): bool {
		$history = array( ExamRegistrationStatus::Cancelled->value, ExamRegistrationStatus::Transferred->value );
		foreach ( $rows as $row ) {
			if ( ! in_array( (string) ( $row->status ?? '' ), $history, true ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Публикует черновик: проверяет сеансы и запись, фиксирует снимок каждого варианта, пишет событие в outbox — одной транзакцией.
	 *
	 * @throws CodedException Нет доступа, версия устарела или черновик, сеансы и окно записи не готовы к публикации.
	 */
	public function publish( int $actorUserId, int $eventId, int $expectedVersion ): ExamEventDTO {
		return $this->variantMutex->run( fn (): ExamEventDTO => $this->publishLocked( $actorUserId, $eventId, $expectedVersion ) );
	}

	private function publishLocked( int $actorUserId, int $eventId, int $expectedVersion ): ExamEventDTO {
		$early = $this->requireEvent( $eventId );
		$this->assertCanManage( $actorUserId, $early );
		if ( $early->guestRegistrationEnabled ) {
			$this->assertGuestLaunchReady( $early );
		}

		$published = $this->inTransactionWithRetry(
			function () use ( $eventId, $expectedVersion ): ExamEventDTO {
				$event = $this->lockEvent( $eventId );
				$this->assertVersion( $event->version, $expectedVersion );

				if ( ExamEventStatus::Draft->value !== $event->status ) {
						throw new CodedException( ErrorCode::ExamState, 'Опубликовать можно только черновик.' );
				}

				$now      = $this->time->nowUtc();
				$sessions = array_filter(
					$this->sessions->findByEvent( $eventId ),
					static fn ( ExamSessionDTO $s ): bool => ExamSessionStatus::Cancelled->value !== $s->status
				);

				$hasFutureOpen = false;
				foreach ( $sessions as $session ) {
					if ( ExamSessionStatus::Open->value === $session->status && $session->scheduledAt > $now ) {
						$hasFutureOpen = true;
						break;
					}
				}
				if ( ! $hasFutureOpen ) {
					throw new CodedException( ErrorCode::ExamState, 'Добавьте хотя бы один сеанс в будущем.' );
				}
				if ( null === $event->registrationOpensAt || null === $event->registrationClosesAt ) {
					throw new CodedException( ErrorCode::ExamState, 'Задайте время открытия и закрытия записи.' );
				}

				$snapshot = array();
				foreach ( array_unique( array_merge( ...array_map( static fn ( ExamSessionDTO $s ): array => $s->assessmentIds(), $sessions ) ) ) as $assessmentId ) {
					$this->variants->assert( $assessmentId, $event->subjectKey );
					$snapshot[ (string) $assessmentId ] = $this->buildSnapshot( $assessmentId );
				}

				$updated = $this->events->update(
					$eventId,
					array(
						'status'           => ExamEventStatus::Published->value,
						'published_at'     => $now,
						'variant_snapshot' => (string) wp_json_encode( $snapshot ),
					),
					$event->version
				);
				if ( ! $updated ) {
					throw $this->stale();
				}

				$this->outbox->add( ExamOutboxEvent::EventPublished, 'event', $eventId, $event->version + 1, array( 'event_id' => $eventId ) );

				return $this->reload( $eventId );
			}
		);

		ExamLogAction::EventPublished->record( array( 'event_id' => $eventId, 'actor' => $actorUserId ) );

		return $published;
	}

	/**
	 * Снимок варианта: небольшой конфиг, а не копия банка (SPEC §12). Состав и длительность фиксируются при публикации,
	 * чтобы правка работы после старта не меняла условия тем, кто уже её решает.
	 *
	 * @return array<string, mixed>
	 *
	 * @throws CodedException Вариант отсутствует или его экзаменный формат недоступен.
	 */
	public function buildSnapshot( int $assessmentId ): array {
		$assessment = $this->assessments->get( $assessmentId );
		$format     = null !== $assessment ? $this->formats->for( $assessment->kind, $assessment->subjectKey ) : null;
		if ( null === $assessment || null === $format ) {
			throw new CodedException( ErrorCode::ExamNotFound, 'Вариант не найден или формат экзамена недоступен.' );
		}

		$taskNumbers = array();
		$taskPoints  = array();
		foreach ( $assessment->taskIds as $taskId ) {
			if ( isset( $assessment->taskNumbers[ $taskId ] ) ) {
				$taskNumbers[ $taskId ] = $assessment->taskNumbers[ $taskId ];
			}
			if ( isset( $assessment->taskPoints[ $taskId ] ) ) {
				$taskPoints[ $taskId ] = $assessment->taskPoints[ $taskId ];
			}
		}

		$snapshot = array(
			'assessment_id'    => $assessmentId,
			'kind'             => $assessment->kind->value,
			'task_ids'         => $assessment->taskIds,
			'task_numbers'     => $taskNumbers,
			'task_points'      => $taskPoints,
			'duration_minutes' => $format->durationMinutes,
			'primary_max'      => $format->primaryMax,
			'secondary_max'    => $format->secondaryMax,
			'scale'            => $format->scale,
			'built_at'         => $this->time->nowUtc(),
		);
		if ( $assessment->kind->isHybridExam() ) {
			$paper = $this->variants->paperTasksForSnapshot( $assessment );
			$snapshot['paper_tasks'] = $paper;
			$structure = $this->formats->hybridStructure( $assessment->kind, $assessment->subjectKey );
			$snapshot['scale_year'] = $structure['year'];
			$snapshot['scale_test'] = $format->testScale;
			$snapshot['direction'] = $format->direction->value;
			$snapshot['assessment_title'] = $assessment->title;
			$snapshot['requires_pdf'] = $structure['requires_pdf'];
			$snapshot['requires_approval'] = $structure['requires_approval'];
			$snapshot['unit_count'] = $format->unitCount;
			$snapshot['task_ids'] = array_column( $paper, 'task_id' );
			$snapshot['task_numbers'] = array();
			$snapshot['task_points'] = array();
			foreach ( $paper as $number => $task ) {
				$snapshot['task_numbers'][ $task['task_id'] ] = (string) $number;
				$snapshot['task_points'][ $task['task_id'] ] = $task['max'];
			}
		}
		return $snapshot;
	}

	/**
	 * Пересобирает снимок варианта только до начала первого сеанса с ним.
	 * После старта общий снимок используется историческими результатами и больше не меняется.
	 *
	 * @throws CodedException Нет доступа, вариант не используется, сеанс или попытка ещё идут либо версия изменилась.
	 */
	public function rebuildSnapshot( int $actorUserId, int $eventId, int $assessmentId ): void {
		$this->assertCanManage( $actorUserId, $this->requireEvent( $eventId ) );
		$this->variantMutex->run( fn () => $this->inTransactionWithRetry( fn () => $this->rebuildSnapshotInTransaction( $eventId, $assessmentId ) ) );
		ExamLogAction::SnapshotRebuilt->record( array( 'event_id' => $eventId, 'actor' => $actorUserId, 'context' => array( 'assessment_id' => $assessmentId ) ) );
	}

	/** Обновляет снимок под общей блокировкой в уже открытой транзакции. */
	public function rebuildSnapshotInTransaction( int $eventId, int $assessmentId ): void {
		$event = $this->lockEvent( $eventId );
		$this->assertEditable( $event );

		$now  = $this->time->nowUtc();
		$used = false;
		foreach ( $this->sessions->findByEvent( $eventId ) as $session ) {
			if ( ! $session->allowsAssessment( $assessmentId ) || ( ExamSessionStatus::Cancelled->value === $session->status && null === $session->firstStartedAt ) ) {
				continue;
			}
			$used = true;
			if ( null !== $session->firstStartedAt || $session->scheduledAt <= $now ) {
				throw new CodedException( ErrorCode::ExamState, 'Сеанс с этим вариантом уже начался: снимок менять нельзя.' );
			}
		}
		if ( ! $used ) {
			throw new CodedException( ErrorCode::ExamState, 'В проведении нет сеансов с этим вариантом.' );
		}
		if ( $this->attempts->countInProgressExamByEvent( $eventId, $assessmentId ) > 0 ) {
			throw new CodedException( ErrorCode::ExamState, 'Идёт сеанс с этим вариантом: снимок менять нельзя.' );
		}

		$snapshot                           = $this->snapshotOf( $event );
		$snapshot[ (string) $assessmentId ] = $this->buildSnapshot( $assessmentId );

		if ( ! $this->events->update( $eventId, array( 'variant_snapshot' => (string) wp_json_encode( $snapshot ) ), $event->version ) ) {
			throw $this->stale();
		}
	}

	/**
	 * Переносит сеанс **с участниками** на другие дату, время или кабинет: причина обязательна, записи остаются на сеансе.
	 *
	 * Вариант не меняется (участники записывались на конкретный). Сеанс без записей по-прежнему правится {@see saveSession()} без причины.
	 * Уведомления участников строит этап 9 из события `SessionMoved`.
	 *
	 * @param array<string, mixed> $input `date` (`Y-m-d`), `time` (`H:i`) — местные; `room_id`.
	 *
	 * @throws CodedException Нет доступа, причина или новое время некорректны, версия устарела либо перенос нарушает ограничения.
	 * @throws \RuntimeException Перенесённый сеанс не найден при повторном чтении.
	 */
	public function moveSession( int $actorUserId, int $sessionId, array $input, string $reason, int $expectedVersion ): ExamSessionDTO {
		return $this->variantMutex->run( fn (): ExamSessionDTO => $this->moveSessionLocked( $actorUserId, $sessionId, $input, $reason, $expectedVersion ) );
	}

	private function moveSessionLocked( int $actorUserId, int $sessionId, array $input, string $reason, int $expectedVersion ): ExamSessionDTO {
		$reason = trim( $reason );
		if ( '' === $reason ) {
			throw new CodedException( ErrorCode::ExamInput, 'Укажите причину переноса.' );
		}

		$peek  = $this->sessions->find( $sessionId );
		$early = null !== $peek ? $this->requireEvent( $peek->eventId ) : null;
		if ( null === $peek || null === $early ) {
			throw new CodedException( ErrorCode::ExamNotFound, 'Сеанс не найден.' );
		}
		$this->assertCanManage( $actorUserId, $early );

		$date   = $this->dateOf( $input['date'] ?? '', 'Укажите дату сеанса.' );
		$time   = $this->timeOf( $input['time'] ?? '' );
		$roomId = (int) ( $input['room_id'] ?? 0 );
		if ( $date < $early->periodFrom || $date > $early->periodTo ) {
			throw new CodedException( ErrorCode::ExamInput, 'Дата сеанса вне периода проведения.' );
		}
		if ( $roomId <= 0 ) {
			throw new CodedException( ErrorCode::ExamRoom, 'Выберите кабинет.' );
		}

		$startUtc = $this->time->toUtc( $date . ' ' . $time . ':00' );

		$moved = $this->inTransactionWithRetry(
			function () use ( $sessionId, $peek, $roomId, $startUtc, $reason, $expectedVersion ): ExamSessionDTO {
				$event = $this->lockEvent( $peek->eventId );
				$this->assertEditable( $event );

				$this->rooms->lock( $roomId );
				$room = $this->rooms->assertUsable( $roomId, $event->subjectKey );

				$current = $this->sessions->findForUpdate( $sessionId );
				if ( null === $current || $current->eventId !== $event->id ) {
						throw new CodedException( ErrorCode::ExamNotFound, 'Сеанс не найден.' );
				}
				$this->assertVersion( $current->version, $expectedVersion );
				$this->assertSessionMovable( $current, $room->seats );

				// Длительность сохраняется: конец переносится вместе с началом.
				$endUtc = $this->time->addMinutes( $startUtc, $this->durationMinutes( $current ) );
				$this->rooms->assertFree( $roomId, $startUtc, $endUtc, $current->id );

				$fields = array(
					'scheduled_at'   => $startUtc,
					'planned_end_at' => $endUtc,
					'room_id'        => $roomId,
					'capacity'       => $room->seats,
				);
				if ( ! $this->sessions->update( $current->id, $fields, $expectedVersion ) ) {
					throw $this->stale();
				}

				$this->outbox->add(
					ExamOutboxEvent::SessionMoved,
					'session',
					$current->id,
					$expectedVersion + 1,
					array(
						'session_id'       => $current->id,
						'event_id'         => $event->id,
						'old_scheduled_at' => $current->scheduledAt,
						'new_scheduled_at' => $startUtc,
						'old_room_id'      => $current->roomId,
						'new_room_id'      => $roomId,
						'reason'           => $reason,
					)
				);

				$saved = $this->sessions->find( $current->id );
				if ( null === $saved ) {
					throw new \RuntimeException( 'Сеанс не найден после переноса.' );
				}
				return $saved;
			}
		);

		ExamLogAction::SessionMoved->record(
			array(
				'event_id'   => $moved->eventId,
				'session_id' => $moved->id,
				'actor'      => $actorUserId,
				'context'    => array(
					'reason'              => $reason,
					'old_scheduled_utc'   => $peek->scheduledAt,
					'new_scheduled_utc'   => $moved->scheduledAt,
					'old_room_id'         => $peek->roomId,
					'new_room_id'         => $moved->roomId,
				),
			)
		);

		return $moved;
	}

	/**
	 * Отменяет сеанс: причина обязательна, сеанс не должен быть начат. Каждая действующая запись отменяется с той же причиной
	 * (место освобождается, участник может записаться на другой сеанс), брони гостей снимаются.
	 *
	 * Сначала сеанс помечается отменённым — это закрывает запись и старт новых попыток; затем отменяются записи, каждая в своей
	 * транзакции. Если на этом шаге произошёл сбой, повторный вызов доотменяет оставшиеся записи (сеанс уже отменён).
	 *
	 * @throws CodedException Нет доступа, причина пуста, версия устарела либо сеанс уже начат или завершён.
	 */
	public function cancelSession( int $actorUserId, int $sessionId, string $reason, int $expectedVersion ): void {
		$this->variantMutex->run( fn () => $this->cancelSessionLocked( $actorUserId, $sessionId, $reason, $expectedVersion ) );
	}

	private function cancelSessionLocked( int $actorUserId, int $sessionId, string $reason, int $expectedVersion ): void {
		$reason = trim( $reason );
		if ( '' === $reason ) {
			throw new CodedException( ErrorCode::ExamInput, 'Укажите причину отмены.' );
		}

		$peek  = $this->sessions->find( $sessionId );
		$early = null !== $peek ? $this->requireEvent( $peek->eventId ) : null;
		if ( null === $peek || null === $early ) {
			throw new CodedException( ErrorCode::ExamNotFound, 'Сеанс не найден.' );
		}
		$this->assertCanManage( $actorUserId, $early );

		// Уже отменённый сеанс — только доводка записей, версия и статус не проверяются.
		if ( ExamSessionStatus::Cancelled->value !== $peek->status ) {
			$this->inTransactionWithRetry(
				function () use ( $sessionId, $peek, $reason, $expectedVersion ): void {
					$event = $this->lockEvent( $peek->eventId );
					$this->assertEditable( $event );

					$current = $this->sessions->findForUpdate( $sessionId );
					if ( null === $current || $current->eventId !== $event->id ) {
							throw new CodedException( ErrorCode::ExamNotFound, 'Сеанс не найден.' );
					}
					$this->assertVersion( $current->version, $expectedVersion );
					if ( $current->isLocked() ) {
						throw new CodedException( ErrorCode::ExamStarted, 'Сеанс уже начат.' );
					}
					if ( ExamSessionStatus::Open->value !== $current->status ) {
						throw new CodedException( ErrorCode::ExamState, 'Сеанс завершён: отменить его нельзя.' );
					}

					if ( ! $this->sessions->update(
						$current->id,
						array(
							'status'        => ExamSessionStatus::Cancelled->value,
							'cancel_reason' => $reason,
						),
						$expectedVersion
					) ) {
							throw $this->stale();
					}
					$this->outbox->add(
						ExamOutboxEvent::SessionCancelled,
						'session',
						$current->id,
						$expectedVersion + 1,
						array(
							'session_id' => $current->id,
							'event_id'   => $event->id,
							'reason'     => $reason,
						)
					);
				}
			);
		}

		$this->closeParticipantsOf( $actorUserId, $sessionId, $reason );

		ExamLogAction::SessionCancelled->record( array( 'event_id' => $peek->eventId, 'session_id' => $sessionId, 'actor' => $actorUserId, 'context' => array( 'reason' => $reason ) ) );
	}

	/**
	 * Отменяет проведение: причина обязательна; сеансы закрываются, записи отменяются, в outbox — `EventCancelled`.
	 * Проведение, где уже начата хотя бы одна попытка, отменить нельзя.
	 *
	 * @throws CodedException Нет доступа, причина пуста, версия устарела либо в проведении уже начат экзамен.
	 */
	public function cancelEvent( int $actorUserId, int $eventId, string $reason, int $expectedVersion ): void {
		$this->variantMutex->run( fn () => $this->cancelEventLocked( $actorUserId, $eventId, $reason, $expectedVersion ) );
	}

	private function cancelEventLocked( int $actorUserId, int $eventId, string $reason, int $expectedVersion ): void {
		$this->assertCanManage( $actorUserId, $this->requireEvent( $eventId ) );

		$reason = trim( $reason );
		if ( '' === $reason ) {
			throw new CodedException( ErrorCode::ExamInput, 'Укажите причину отмены.' );
		}

		$sessionIds = $this->inTransactionWithRetry(
			function () use ( $eventId, $reason, $expectedVersion ): array {
				$event = $this->lockEvent( $eventId );
				$this->assertVersion( $event->version, $expectedVersion );
				$this->assertEditable( $event );

				$open = array();
				foreach ( $this->sessions->findByEvent( $eventId ) as $session ) {
					if ( $session->isLocked() ) {
						throw new CodedException( ErrorCode::ExamStarted, 'Экзамен уже начат: отмена невозможна.' );
					}
					if ( ExamSessionStatus::Cancelled->value !== $session->status ) {
						$open[] = $session->id;
					}
				}

				$now = $this->time->nowUtc();
				$this->sessions->cancelOpenByEvent( $eventId, $reason, $now );

				$updated = $this->events->update(
					$eventId,
					array(
						'status'        => ExamEventStatus::Cancelled->value,
						'cancel_reason' => $reason,
						'cancelled_at'  => $now,
					),
					$event->version
				);
				if ( ! $updated ) {
					throw $this->stale();
				}

				$this->outbox->add(
					ExamOutboxEvent::EventCancelled,
					'event',
					$eventId,
					$event->version + 1,
					array(
						'event_id' => $eventId,
						'reason'   => $reason,
					)
				);

				return $open;
			}
		);

		// Проведение и его сеансы уже закрыты: новые записи и старты невозможны, остаётся отменить действующие записи и брони.
		foreach ( $sessionIds as $sessionId ) {
			$this->closeParticipantsOf( $actorUserId, $sessionId, $reason );
		}

		ExamLogAction::EventCancelled->record( array( 'event_id' => $eventId, 'actor' => $actorUserId, 'context' => array( 'reason' => $reason, 'sessions' => count( $sessionIds ) ) ) );
	}

	/**
	 * Удаляет проведение, у которого нет данных участников (записей, участий, гостевых заявок) и не начат ни один сеанс.
	 * Остальные проведения отменяются: отмена не стирает записи, ответы и журнал действий.
	 *
	 * @throws CodedException Нет доступа, версия устарела, у проведения есть участники либо экзамен уже начат.
	 */
	public function deleteEvent( int $actorUserId, int $eventId, int $expectedVersion ): void {
		$this->variantMutex->run( fn () => $this->deleteEventLocked( $actorUserId, $eventId, $expectedVersion ) );
	}

	private function deleteEventLocked( int $actorUserId, int $eventId, int $expectedVersion ): void {
		$this->assertCanManage( $actorUserId, $this->requireEvent( $eventId ) );

		$this->inTransactionWithRetry(
			function () use ( $eventId, $expectedVersion ): bool {
				$event = $this->lockEvent( $eventId );
				$this->assertVersion( $event->version, $expectedVersion );

				foreach ( $this->sessions->findByEvent( $eventId ) as $session ) {
					if ( $session->isLocked() ) {
						throw new CodedException( ErrorCode::ExamStarted, 'Экзамен уже начат: удаление невозможно.' );
					}
				}
				if ( $this->events->hasParticipantData( $eventId ) ) {
					throw new CodedException( ErrorCode::ExamState, 'В проведении есть записи участников: удалить его нельзя, отмените проведение.' );
				}

				$this->events->deleteWithoutParticipants( $eventId );

				return true;
			}
		);

		ExamLogAction::EventDeleted->record( array( 'event_id' => $eventId, 'actor' => $actorUserId ) );
	}

	/**
	 * Завершает проведение, когда всё закончено: сеансы идут к концу или отменены, действующих записей без исхода нет, идущих попыток нет.
	 * Завершённое проведение остаётся доступным для проверки, утверждения и исправления результатов.
	 *
	 * Вызывается минутным тиком после неявок; прав не проверяет (системная операция).
	 *
	 * @return bool true — проведение завершено этим вызовом.
	 */
	public function completeIfDone( int $eventId ): bool {
		return $this->variantMutex->run( fn (): bool => $this->completeIfDoneLocked( $eventId ) );
	}

	private function completeIfDoneLocked( int $eventId ): bool {
		return (bool) $this->inTransactionWithRetry(
			function () use ( $eventId ): bool {
				$event = $this->events->findForUpdate( $eventId );
				if ( null === $event || ExamEventStatus::Published->value !== $event->status ) {
						return false;
				}

				$now      = $this->time->nowUtc();
				$sessions = array_filter(
					$this->sessions->findByEvent( $eventId ),
					static fn ( ExamSessionDTO $s ): bool => ExamSessionStatus::Cancelled->value !== $s->status
				);
				if ( array() === $sessions ) {
					return false;
				}
				foreach ( $sessions as $session ) {
					if ( $session->plannedEndAt > $now ) {
						return false;
					}
				}
				if ( $this->registrations->countActiveByEvent( $eventId ) > 0 || $this->attempts->countInProgressExamByEventAll( $eventId ) > 0 ) {
					return false;
				}

				$this->sessions->completeEndedByEvent( $eventId, $now );
				$updated = $this->events->update(
					$eventId,
					array(
						'status'       => ExamEventStatus::Completed->value,
						'completed_at' => $now,
					),
					$event->version
				);
				if ( ! $updated ) {
					throw $this->stale();
				}

				return true;
			}
		);
	}

	/**
	 * Проведения-кандидаты на завершение (все сеансы закончились) — для тика.
	 *
	 * @return int[]
	 */
	public function completionCandidates( int $limit = 100 ): array {
		return $this->events->listDueForCompletion( $this->time->nowUtc(), $limit );
	}

	/**
	 * Пересинхронизирует вместимость будущих открытых сеансов кабинета с его новым числом мест.
	 *
	 * Увеличение применяется всегда; уменьшение — только если ни в одном сеансе не занято больше мест, иначе отказ без изменений.
	 * `$persistRoom` выполняется в той же транзакции после синхронизации (сохранение самого кабинета): кабинет заблокирован,
	 * поэтому сеанс, назначаемый параллельно, возьмёт уже новое число мест.
	 *
	 * @param ?callable():void $persistRoom Сохранение кабинета; не вызывается, если синхронизация отказала.
	 *
	 * @throws CodedException Новая вместимость равна нулю или меньше числа занятых мест будущего сеанса.
	 */
	public function syncCapacityForRoom( int $roomId, int $newSeats, ?callable $persistRoom = null ): void {
		$this->inTransactionWithRetry(
			function () use ( $roomId, $newSeats, $persistRoom ): void {
				$this->rooms->lock( $roomId );

				$future = $this->sessions->listFutureOpenByRoom( $roomId, $this->time->nowUtc() );
				$locked = $this->sessions->lockInOrder( array_map( static fn ( ExamSessionDTO $s ): int => $s->id, $future ) );

				foreach ( $locked as $session ) {
					if ( ExamSessionStatus::Open->value !== $session->status ) {
						continue;
					}
					$title = $this->events->find( $session->eventId )->title ?? '№' . $session->eventId;

					if ( $newSeats < 1 ) {
						throw new CodedException( ErrorCode::ExamState, sprintf( 'В кабинете запланирован сеанс проведения «%s»: вместимость не может быть нулевой.', $title ) );
					}
					if ( $newSeats < $session->occupiedCount ) {
						throw new CodedException(
							ErrorCode::ExamState,
							sprintf( 'Нельзя уменьшить вместимость до %d: в проведении «%s» уже занято %d мест.', $newSeats, $title, $session->occupiedCount )
						);
					}
				}

				foreach ( $locked as $session ) {
					if ( ExamSessionStatus::Open->value === $session->status && $session->capacity !== $newSeats ) {
						$this->sessions->setCapacity( $session->id, $newSeats );
					}
				}

				if ( null !== $persistRoom ) {
					$persistRoom();
				}
			}
		);
	}

	// ---------------------------------------------------------------------------------------------------------------------------------

	/**
	 * Поля проведения из формы — проверенные и в виде для записи (время записи в UTC).
	 *
	 * @param array<string, mixed> $input
	 *
	 * @return array{title: string, description: ?string, period_from: string, period_to: string, registration_opens_at: ?string,
	 *               registration_closes_at: ?string, default_assessment_id: ?int, guest_registration_enabled: int}
	 *
	 * @throws CodedException Название, период, окно записи или выбранный вариант не соответствуют правилам проведения.
	 */
	private function eventFields( array $input, string $subjectKey ): array {
		$title = trim( (string) ( $input['title'] ?? '' ) );
		if ( '' === $title ) {
			throw new CodedException( ErrorCode::ExamInput, 'Укажите название проведения.' );
		}
		if ( mb_strlen( $title ) > 255 ) {
			throw new CodedException( ErrorCode::ExamState, 'Название проведения не длиннее 255 символов.' );
		}

		$from = $this->dateOf( $input['period_from'] ?? '', 'Укажите даты проведения.' );
		$to   = $this->dateOf( $input['period_to'] ?? '', 'Укажите даты проведения.' );
		if ( $from > $to ) {
			throw new CodedException( ErrorCode::ExamInput, 'Дата начала позже даты окончания.' );
		}

		$opens  = $this->localDateTimeToUtc( $input['registration_opens_at'] ?? '' );
		$closes = $this->localDateTimeToUtc( $input['registration_closes_at'] ?? '' );
		if ( null !== $opens && null !== $closes && $opens > $closes ) {
			throw new CodedException( ErrorCode::ExamState, 'Открытие записи позже её закрытия.' );
		}
		if ( null !== $closes && $closes > $this->time->endOfLocalDayUtc( $to ) ) {
			throw new CodedException( ErrorCode::ExamState, 'Запись не может закрываться позже последнего дня проведения.' );
		}

		$defaultAssessment = (int) ( $input['default_assessment_id'] ?? 0 );
		if ( $defaultAssessment > 0 ) {
			$this->variants->assert( $defaultAssessment, $subjectKey );
		}

		$description = trim( (string) ( $input['description'] ?? '' ) );

		return array(
			'title'                      => $title,
			'description'                => '' === $description ? null : $description,
			'period_from'                => $from,
			'period_to'                  => $to,
			'registration_opens_at'      => $opens,
			'registration_closes_at'     => $closes,
			'default_assessment_id'      => $defaultAssessment > 0 ? $defaultAssessment : null,
			'guest_registration_enabled' => filter_var( $input['guest_registration_enabled'] ?? false, FILTER_VALIDATE_BOOLEAN ) ? 1 : 0,
		);
	}

	/**
	 * Правка существующего сеанса: что можно менять.
	 *
	 * @throws CodedException Сеанс отменён, изменение затрагивает начатый сеанс или записи либо мест в новом кабинете недостаточно.
	 */
	private function assertSessionEditable( ExamSessionDTO $current, int $assessmentId, string $startUtc, string $endUtc, int $roomId, int $newSeats, array $additional = array() ): void {
		if ( ExamSessionStatus::Cancelled->value === $current->status ) {
			throw new CodedException( ErrorCode::ExamState, 'Сеанс отменён: изменить его нельзя.' );
		}

		$changed = $current->assessmentId !== $assessmentId || $current->additionalAssessmentIds !== $additional || $current->scheduledAt !== $startUtc
			|| $current->plannedEndAt !== $endUtc || $current->roomId !== $roomId;

		if ( $changed && $current->isLocked() ) {
			throw new CodedException( ErrorCode::ExamStarted, 'Сеанс уже начат: изменить можно только индивидуально.' );
		}
		// Перенос сеанса с записанными участниками — отдельная операция с причиной и уведомлением ({@see moveSession()}).
		if ( $changed && $current->occupiedCount > 0 ) {
			throw new CodedException( ErrorCode::ExamState, 'В сеансе есть участники: используйте перенос с причиной.' );
		}
		if ( $current->occupiedCount > $newSeats ) {
			throw new CodedException( ErrorCode::ExamState, sprintf( 'В сеансе уже занято %d мест, в кабинете их меньше.', $current->occupiedCount ) );
		}
	}

	/**
	 * Новый вариант опубликованного проведения получает запись в снимке: иначе его попытки считались бы по формату, а не по снимку.
	 *
	 * @throws CodedException Версия проведения изменилась до сохранения снимка.
	 */
	private function addVariantsToPublishedSnapshot( ExamEventDTO $event, array $assessmentIds ): void {
		if ( ExamEventStatus::Published->value !== $event->status ) {
			return;
		}
		$snapshot = $this->snapshotOf( $event );
		$changed = false;
		foreach ( $assessmentIds as $assessmentId ) {
			if ( null === $event->snapshotFor( $assessmentId ) ) {
				$snapshot[(string) $assessmentId] = $this->buildSnapshot( $assessmentId );
				$changed = true;
			}
		}
		if ( $changed && ! $this->events->update( $event->id, array( 'variant_snapshot' => (string) wp_json_encode( $snapshot ) ), $event->version ) ) {
			throw $this->stale();
		}
	}

	/**
	 * Декодирует сохранённый снимок варианта; отсутствующий или некорректный снимок даёт пустой массив.
	 *
	 * @return array<string, mixed>
	 */
	private function snapshotOf( ExamEventDTO $event ): array {
		$decoded = null === $event->variantSnapshot || '' === $event->variantSnapshot ? array() : json_decode( $event->variantSnapshot, true );
		return is_array( $decoded ) ? $decoded : array();
	}

	/**
	 * Перенос возможен, пока ни одна попытка не начата, сеанс открыт и вместимость нового кабинета вмещает занятые места.
	 *
	 * @throws CodedException Сеанс закрыт, попытка начата либо новый кабинет не вмещает записи.
	 */
	private function assertSessionMovable( ExamSessionDTO $current, int $newSeats ): void {
		if ( $current->isLocked() ) {
			throw new CodedException( ErrorCode::ExamStarted, 'Сеанс уже начат: перенести его нельзя.' );
		}
		if ( ExamSessionStatus::Open->value !== $current->status ) {
			throw new CodedException( ErrorCode::ExamState, 'Сеанс отменён или завершён: перенести его нельзя.' );
		}
		if ( $current->occupiedCount > $newSeats ) {
			throw new CodedException( ErrorCode::ExamState, sprintf( 'В сеансе уже занято %d мест, в кабинете их меньше.', $current->occupiedCount ) );
		}
	}

	/**
	 * Считает длительность сеанса по UTC-границам; минимум — одна минута.
	 */
	private function durationMinutes( ExamSessionDTO $session ): int {
		return max( 1, intdiv( $this->time->secondsUntil( $session->scheduledAt, $session->plannedEndAt ), 60 ) );
	}

	/**
	 * Закрывает участников отменённого сеанса: действующие записи отменяются с причиной (каждая в своей транзакции под блокировкой
	 * участия), брони гостей освобождаются. Запись с начатой попыткой отмену останавливает — это нарушение «сеанс не начат».
	 */
	private function closeParticipantsOf( int $actorUserId, int $sessionId, string $reason ): void {
		foreach ( $this->registrations->listBySession( $sessionId, array( ExamRegistrationStatus::Confirmed ) ) as $registration ) {
			if ( 1 === $registration->activeSlot ) {
				$this->registrationService->cancelByStaff( $actorUserId, $registration->id, $reason );
			}
		}
		foreach ( $this->guestApplications->listHeldIdsBySession( $sessionId ) as $applicationId ) {
			$this->holds->release( $applicationId, GuestApplicationState::Cancelled );
		}
	}

	/**
	 * Гостевая запись включается только при пройденном чек-листе запуска (11a.6.6); проведение без гостей чек-листу не подчиняется.
	 *
	 * @throws CodedException Чек-лист запуска гостевой записи не пройден.
	 */
	private function assertGuestLaunchReady( ExamEventDTO $event ): void {
		if ( ! $this->checklist->isReady( $event ) ) {
			throw new CodedException(
				ErrorCode::ExamState,
				trim( 'Запись гостей недоступна: настройки запуска не завершены. ' . $this->checklist->failedSummary( $event ) )
			);
		}
	}

	/**
	 * Читает проведение для операции.
	 *
	 * @throws CodedException Если проведение не найдено.
	 */
	private function requireEvent( int $eventId ): ExamEventDTO {
		$event = $this->events->find( $eventId );
		if ( null === $event ) {
			throw new CodedException( ErrorCode::ExamNotFound, 'Проведение не найдено.' );
		}
		return $event;
	}

	/**
	 * Блокирующее чтение проведения — первый оператор транзакции.
	 *
	 * @throws CodedException Проведение не найдено при блокирующем чтении.
	 */
	private function lockEvent( int $eventId ): ExamEventDTO {
		$event = $this->events->findForUpdate( $eventId );
		if ( null === $event ) {
			throw new CodedException( ErrorCode::ExamNotFound, 'Проведение не найдено.' );
		}
		return $event;
	}

	/**
	 * Перечитывает проведение после записи.
	 *
	 * @throws \RuntimeException Если сохранённое проведение не найдено.
	 */
	private function reload( int $eventId ): ExamEventDTO {
		$event = $this->events->find( $eventId );
		if ( null === $event ) {
			throw new \RuntimeException( 'Проведение не найдено после сохранения.' );
		}
		return $event;
	}

	/**
	 * Проверяет область управления сотрудника.
	 *
	 * @throws CodedException Если проведение недоступно сотруднику.
	 */
	private function assertCanManage( int $actorUserId, ExamEventDTO $event ): void {
		if ( ! $this->guard->canManageEvent( $actorUserId, $event ) ) {
			throw $this->noAccess();
		}
	}

	/**
	 * Проверяет возможность изменения проведения по его статусу.
	 *
	 * @throws CodedException Если проведение завершено или отменено.
	 */
	private function assertEditable( ExamEventDTO $event ): void {
		if ( ! ( ExamEventStatus::tryFrom( $event->status )?->isEditable() ?? false ) ) {
			throw new CodedException( ErrorCode::ExamState, 'Проведение завершено или отменено: изменить его нельзя.' );
		}
	}

	/**
	 * Сравнивает версию записи с версией, которую видел клиент.
	 *
	 * @throws CodedException При несовпадении версий.
	 */
	private function assertVersion( int $actual, int $expected ): void {
		if ( $actual !== $expected ) {
			throw $this->stale();
		}
	}

	/**
	 * Создаёт единый отказ доступа с машинным кодом для AJAX и журнала.
	 */
	private function noAccess(): CodedException {
		return new CodedException( ErrorCode::ExamAccess, 'Нет доступа к этому проведению.' );
	}

	/**
	 * Создаёт единый отказ устаревшей версии с предложением обновить страницу.
	 */
	private function stale(): CodedException {
		return new CodedException( ErrorCode::ExamStale, 'Данные изменились: обновите страницу и повторите.' );
	}

	/**
	 * Дата `Y-m-d` строго: «2026-02-30» и «10.03.2026» отвергаются.
	 *
	 * @throws CodedException Дата отсутствует или не соответствует допустимой календарной дате.
	 */
	private function dateOf( mixed $value, string $message ): string {
		$raw  = trim( (string) $value );
		$date = \DateTimeImmutable::createFromFormat( '!Y-m-d', $raw );
		if ( false === $date || $date->format( 'Y-m-d' ) !== $raw ) {
			throw new CodedException( ErrorCode::ExamInput, $message );
		}
		return $raw;
	}

	/**
	 * Время `H:i` строго.
	 *
	 * @throws CodedException Время отсутствует или не соответствует формату H:i.
	 */
	private function timeOf( mixed $value ): string {
		$raw  = trim( (string) $value );
		$time = \DateTimeImmutable::createFromFormat( '!H:i', $raw );
		if ( false === $time || $time->format( 'H:i' ) !== $raw ) {
			throw new CodedException( ErrorCode::ExamInput, 'Укажите время сеанса.' );
		}
		return $raw;
	}

	/**
	 * Местные дата и время (`Y-m-d H:i[:s]`, допускается разделитель `T` поля datetime-local) → UTC; пусто → null.
	 *
	 * @throws CodedException Местная дата и время имеют недопустимый формат.
	 */
	private function localDateTimeToUtc( mixed $value ): ?string {
		$raw = str_replace( 'T', ' ', trim( (string) $value ) );
		if ( '' === $raw ) {
			return null;
		}

		foreach ( array( 'Y-m-d H:i:s', 'Y-m-d H:i' ) as $format ) {
			$parsed = \DateTimeImmutable::createFromFormat( '!' . $format, $raw );
			if ( false !== $parsed && $parsed->format( $format ) === $raw ) {
				return $this->time->toUtc( $parsed->format( 'Y-m-d H:i:s' ) );
			}
		}

		throw new CodedException( ErrorCode::ExamState, 'Неверный формат даты и времени записи.' );
	}
}
