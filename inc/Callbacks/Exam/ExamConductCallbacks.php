<?php
/**
 * AJAX проведения экзамена сотрудником (этап 8): доска сеанса и действия над участником.
 *
 * @package FS_LMS
 */

declare( strict_types=1 );

namespace Inc\Callbacks\Exam;

use Inc\Core\BaseController;
use Inc\Enums\Access\Capability;
use Inc\Enums\Export\ExportTarget;
use Inc\Enums\Log\ErrorCode;
use Inc\Enums\Wp\Nonce;
use Inc\Services\Exam\ExamApprovalService;
use Inc\Services\Exam\ExamAttemptService;
use Inc\Services\Exam\ExamConductService;
use Inc\Services\Exam\ExamGuestDeletionService;
use Inc\Services\Exam\ExamConductViewService;
use Inc\Services\Exam\ExamRegistrationService;
use Inc\Services\Exam\GuestOnSiteService;
use Inc\Services\Export\ExportService;
use Inc\Shared\CodedException;
use Inc\Services\Exam\ExamRetentionService;
use Inc\Shared\Traits\Authorizer;
use Inc\Shared\Traits\Sanitizer;
use Inc\Shared\Traits\RequestContextProvider;

/**
 * AJAX проведения экзамена сотрудником (этап 8): доска сеанса и действия над участником.
 *
 * Все действия — под `Capability::ManageExams` и nonce `ExamManage`; доступ к конкретному проведению проверяет сервис
 * (`ExamAccessGuard::canManageEvent()`). Каждое изменяющее действие отвечает обновлённой доской сеанса: клиент
 * перерисовывает экран одним ответом.
 */
class ExamConductCallbacks extends BaseController {

	use Authorizer;
	use Sanitizer;
	use RequestContextProvider;

	/** Допустимое продление, мин: границы совпадают с `ExamAttemptService::extend()`, здесь — ранний отказ. */
	private const MIN_EXTENSION = 1;
	private const MAX_EXTENSION = 120;

	/** Получает команды, доску и экспорт раздельно; формирование строк не входит в обработчик. */
	public function __construct(
		private readonly ExamConductService $conduct,
		private readonly ExamRegistrationService $registration,
		private readonly ExamAttemptService $attempts,
		private readonly ExamApprovalService $approval,
		private readonly ExportService $exports,
		private readonly GuestOnSiteService $onSite,
		private readonly ExamRetentionService $retention,
		private readonly ExamGuestDeletionService $guestDeletion,
		private readonly ExamConductViewService $board,
	) {
		parent::__construct();
	}

	/** Возвращает доску выбранного сеанса; при отсутствии выбора использует сеанс по умолчанию. */
	public function ajaxGetExamConduct(): void {
		$this->authorize( Nonce::ExamManage, Capability::ManageExams );

		$sessionId  = $this->sanitizeInt( 'session_id' );
		$subjectKey = $this->hasParam( 'subject_key' ) ? $this->sanitizeKey( 'subject_key' ) : '';
		$date       = $this->hasParam( 'date' ) ? $this->sanitizeText( 'date' ) : '';

		$this->run(
			function () use ( $sessionId, $subjectKey, $date ): array {
				$userId = get_current_user_id();
				$teacherView = $this->sanitizeBool( 'teacher_view' );
				// Смена предмета с выбранным сеансом: сеанс того же дня у нового предмета, нет его — «Все сеансы».
				$sameDay = ( 0 === $sessionId && '' !== $subjectKey && 1 === preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date ) )
					? $this->board->subjectSessionOnDate( $userId, $subjectKey, $date, $teacherView )
					: null;
				if ( null !== $sameDay ) {
					return array( 'board' => $this->board->sessionBoard( $userId, $sameDay, false, $teacherView ) );
				}

				$resolved = $sessionId > 0 ? $sessionId : $this->board->defaultSessionId( $userId, '' !== $subjectKey ? $subjectKey : null, $teacherView );
				if ( null === $resolved ) {
						return array( 'board' => null );
				}

				$all = '' !== $date && 0 === $sessionId ? true : $this->sanitizeBool( 'all' );

				return array( 'board' => $this->board->sessionBoard( $userId, $resolved, $all, $teacherView ) );
			}
		);
	}

	/** Передаёт отмену записи сотрудником сервису регистрации. */
	public function ajaxCancelExamRegistrationByStaff(): void {
		$this->authorize( Nonce::ExamManage, Capability::ManageExams );

		$sessionId      = $this->requireInt( 'session_id' );
		$registrationId = $this->requireInt( 'registration_id' );
		$reason         = $this->sanitizeMultilineText( 'reason' );

		$this->runOnBoard(
			$sessionId,
			function () use ( $registrationId, $reason ): void {
				$this->registration->cancelByStaff( get_current_user_id(), $registrationId, $reason, $this->sanitizeBool( 'teacher_view' ) );
			}
		);
	}

	/** Передаёт перенос записи сотрудником сервису регистрации. */
	public function ajaxTransferExamRegistration(): void {
		// Офис (`ResolveExamPayments`) переносит оплаченных гостей; кого именно — решает сервис.
		$this->authorizeAny( Nonce::ExamManage, array( Capability::ManageExams, Capability::ResolveExamPayments ) );

		$sessionId      = $this->requireInt( 'session_id' );
		$registrationId = $this->requireInt( 'registration_id' );
		$targetId       = $this->requireInt( 'target_session_id' );
		$reason         = $this->sanitizeMultilineText( 'reason' );

		$this->runOnBoard(
			$sessionId,
			function () use ( $registrationId, $targetId, $reason ): void {
				$this->registration->transferByStaff( get_current_user_id(), $registrationId, $targetId, $reason, $this->sanitizeBool( 'teacher_view' ) );
			}
		);
	}

	/** Передаёт продление попытки с причиной сервису попыток. */
	public function ajaxExtendExamAttempt(): void {
		$this->authorize( Nonce::ExamManage, Capability::ManageExams );

		$sessionId = $this->requireInt( 'session_id' );
		$attemptId = $this->requireInt( 'attempt_id' );
		$minutes   = $this->sanitizeInt( 'minutes' );
		$reason    = $this->sanitizeMultilineText( 'reason' );

		if ( $minutes < self::MIN_EXTENSION || $minutes > self::MAX_EXTENSION ) {
			$this->fail( ErrorCode::ExamInput, sprintf( 'Продлить можно на срок от %d до %d минут.', self::MIN_EXTENSION, self::MAX_EXTENSION ) );
			return;
		}

		$this->runOnBoard(
			$sessionId,
			function () use ( $attemptId, $minutes, $reason ): void {
				$this->attempts->extend( get_current_user_id(), $attemptId, $minutes, $reason, $this->sanitizeBool( 'teacher_view' ) );
			}
		);
	}

	/** Регистрирует отметку явки через сервис проведения. */
	public function ajaxMarkExamArrival(): void {
		$this->authorize( Nonce::ExamManage, Capability::ManageExams );

		$sessionId      = $this->requireInt( 'session_id' );
		$registrationId = $this->requireInt( 'registration_id' );
		$arrived        = $this->sanitizeBool( 'arrived' );

		$this->runOnBoard(
			$sessionId,
			function () use ( $registrationId, $arrived ): void {
				$this->conduct->markArrival( get_current_user_id(), $registrationId, $arrived, $this->sanitizeBool( 'teacher_view' ) );
			}
		);
	}

	/** Отмечает место ученика за компьютером; `seat_no = 0` снимает место. */
	public function ajaxSetExamSeat(): void {
		$this->authorize( Nonce::ExamManage, Capability::ManageExams );

		$sessionId      = $this->requireInt( 'session_id' );
		$registrationId = $this->requireInt( 'registration_id' );
		$seatNo         = $this->sanitizeInt( 'seat_no' );

		$this->runOnBoard(
			$sessionId,
			function () use ( $registrationId, $seatNo ): void {
				$this->conduct->setSeat( get_current_user_id(), $registrationId, $seatNo > 0 ? $seatNo : null, $this->sanitizeBool( 'teacher_view' ) );
			}
		);
	}

	/** Assign the individual paper variant, or restore the main variant with zero. */
	public function ajaxAssignExamPaperVariant(): void {
		$this->authorize( Nonce::ExamManage, Capability::ManageExams );
		$sessionId = $this->requireInt( 'session_id' );
		$registrationId = $this->requireInt( 'registration_id' );
		$assessmentId = $this->sanitizeInt( 'assessment_id' );
		$registrationSession = $this->sanitizeInt( 'registration_session_id' ) ?: $sessionId;
		$this->runOnBoard( $sessionId, fn() => $this->conduct->assignPaperVariant( get_current_user_id(), $registrationSession, $registrationId, $assessmentId > 0 ? $assessmentId : null, $this->sanitizeBool( 'teacher_view' ) ) );
	}

	/**
	 * Массовое утверждение (8.5.3): каждая работа — в своей транзакции, частичный успех допустим.
	 * Ответ — число утверждённых, список пропущенных с причинами и (если передан сеанс) обновлённая доска.
	 */
	public function ajaxApproveExamAttempts(): void {
		$this->authorize( Nonce::ExamManage, Capability::ManageExams );

		$sessionId = $this->sanitizeInt( 'session_id' );
		$items     = array();
		foreach ( $this->unslashArray( 'items' ) as $item ) {
			if ( is_array( $item ) ) {
				$items[] = array(
					'attempt_id'     => $this->sanitizeIntValue( $item['attempt_id'] ?? 0 ),
					'result_version' => $this->sanitizeIntValue( $item['result_version'] ?? 0 ),
				);
			}
		}
		if ( array() === $items ) {
			$this->error( 'Выберите работы для утверждения.' );
			return;
		}

		$this->run(
			function () use ( $items, $sessionId ): array {
				if ( $sessionId > 0 ) {
					$this->board->assertSessionAccess( get_current_user_id(), $sessionId, $this->sanitizeBool( 'teacher_view' ) );
				}
				$result = $this->approval->approveMany( get_current_user_id(), $items, $this->sanitizeBool( 'teacher_view' ) );
				if ( $sessionId > 0 ) {
						$result['board'] = $this->boardOf( $sessionId );
				}

				return $result;
			}
		);
	}

	/**
	 * Исправление утверждённого результата (8.6): баллы по заданиям, причина, версия результата.
	 * Ответ — новая версия и итог: экран проверки перечитывает работу сам.
	 */
	public function ajaxCorrectExamResult(): void {
		$this->authorize( Nonce::ExamManage, Capability::ManageExams );
		if ( $this->rejectTeacherView() ) {
			return;
		}

		$attemptId = $this->requireInt( 'attempt_id' );
		$reason    = $this->sanitizeMultilineText( 'reason' );
		$version   = $this->sanitizeInt( 'result_version' );
		$changes   = array();
		foreach ( $this->unslashArray( 'changes' ) as $change ) {
			if ( is_array( $change ) ) {
				$changes[] = array(
					'task_id'  => $this->sanitizeIntValue( $change['task_id'] ?? 0 ),
					'score'    => (float) str_replace( ',', '.', $this->sanitizeTextValue( $change['score'] ?? '0' ) ),
					'feedback' => $this->sanitizeMultilineTextValue( $change['feedback'] ?? '' ),
					... ( isset( $change['level'] ) ? array( 'level' => $this->sanitizeTextValue( $change['level'] ) ) : array() ),
					... ( isset( $change['not_started'] ) ? array( 'not_started' => 1 === $this->sanitizeIntValue( $change['not_started'] ) ) : array() ),
					... ( isset( $change['criteria_scores'] ) ? array( 'criteria_scores' => $change['criteria_scores'] ) : array() ),
				);
			}
		}

		$this->run(
			function () use ( $attemptId, $changes, $reason, $version ): array {
				$updated = $this->approval->correct( get_current_user_id(), $attemptId, $changes, $reason, $version );

				return array(
					'attempt_id'  => $attemptId,
					'total_score' => $updated->totalScore,
				);
			}
		);
	}

	/**
	 * CSV участников сеанса или выбранных участий (8.9): ПД, поэтому обе проверки — раздел и право на выгрузку, затем доступ к
	 * проведению. Контактов в файле нет. Ссылка одноразовая, факт выгрузки пишется в журнал экспорта.
	 */
	public function ajaxExportExamParticipants(): void {
		$this->authorizeAll( Nonce::ExamManage, array( Capability::ManageLmsPlatform, Capability::ExportPII ) );
		if ( $this->rejectTeacherView() ) {
			return;
		}

		$context = $this->exportContext();
		if ( array() === $context ) {
			$this->error( 'Выберите сеанс или участников.' );
			return;
		}

		$this->run(
			function () use ( $context ): array {
				// Провайдер проверяет доступ к проведению при единственной загрузке строк, до создания CSV.

				return array( 'url' => $this->exports->run( ExportTarget::ExamParticipants, $context + array( 'actor_user_id' => get_current_user_id() ), isset( $context['participation_ids'] ) ? 'single' : 'bulk' ) );
			}
		);
	}

	/**
	 * Список для печати (8.9): ФИО, источник, сеанс. Те же права, что у выгрузки; ссылки входа и результата в ответ не попадают.
	 */
	public function ajaxGetExamPrintList(): void {
		$this->authorizeAll( Nonce::ExamManage, array( Capability::ManageLmsPlatform, Capability::ExportPII ) );
		if ( $this->rejectTeacherView() ) {
			return;
		}

		$context = $this->exportContext();
		if ( array() === $context ) {
			$this->error( 'Выберите сеанс или участников.' );
			return;
		}

		$this->run(
			fn (): array => array(
				'rows' => array_map(
					static fn ( array $r ): array => array(
						'participation_id' => $r['participation_id'],
						'name'    => $r['name'],
						'source'  => $r['source'],
						'session' => $r['session'],
					),
					$this->board->exportRows( get_current_user_id(), $context )
				),
			)
		);
	}

	/**
	 * Выборка выгрузки из запроса: сеанс либо список участий.
	 *
	 * @return array<string, mixed>
	 */
	private function exportContext(): array {
		$sessionId = $this->sanitizeInt( 'session_id' );
		if ( $sessionId > 0 ) {
			return array(
				'session_id'       => $sessionId,
				'all'              => $this->sanitizeBool( 'all' ),
				// Выбор фильтрами экрана: пусто — весь сеанс.
				'registration_ids' => array_values( array_filter( $this->sanitizeIntList( 'registration_ids' ) ) ),
			);
		}

		$ids = array_values( array_filter( $this->sanitizeIntList( 'participation_ids' ) ) );

		return array() === $ids ? array() : array(
			'participation_ids' => $ids,
			'ids'               => $ids,
		);
	}

	/**
	 * «Добавить гостя на месте» (11a.7): право `ManageExamGuests` и доступ к проведению (проверяет сервис).
	 * При совпадении ФИО или телефона с участником проведения — ответ `needs_confirmation`; повтор с `confirmed = 1` создаёт заявку.
	 * Ссылка на оплату возвращается один раз. Кнопок «оплачено», «бесплатно» и «наличные» нет.
	 */
	public function ajaxAddExamGuestOnSite(): void {
		$this->authorize( Nonce::ExamManage, Capability::ManageExamGuests );

		$sessionId  = $this->requireInt( 'session_id' );
		$sourceId   = $this->requireInt( 'source_id' );
		$requestKey = $this->sanitizeText( 'request_key' );
		$form       = array(
			'last_name'   => $this->sanitizeText( 'last_name' ),
			'first_name'  => $this->sanitizeText( 'first_name' ),
			'middle_name' => $this->sanitizeText( 'middle_name' ),
			'phone'       => $this->sanitizeText( 'phone' ),
			'messenger'   => $this->sanitizeText( 'messenger' ),
			'consents'    => $this->sanitizeKeyList( 'consents' ),
		);
		$confirmed  = $this->sanitizeBool( 'confirmed' );
		$ctx        = $this->requestContext();

		try {
			$this->success( $this->onSite->add( get_current_user_id(), $sessionId, $sourceId, $form, $ctx, $requestKey, $confirmed, $this->sanitizeBool( 'teacher_view' ) ) );
		} catch ( \Inc\Shared\GuestFormException $e ) {
			$this->fail( $e->errorCode, $e->getMessage(), array(), array( 'field' => $e->field ) );
		} catch ( CodedException $e ) {
			$this->fail( $e->errorCode, $e->getMessage() );
		}
	}

	/**
	 * «Добавить участника → Ученик»: сотрудник записывает ученика на сеанс поверх правил самозаписи (окно, «сеанс начался»,
	 * скрытие от учеников, аудитория) и при необходимости сверх вместимости. Ответ — обновлённая доска.
	 */
	public function ajaxAddExamStudent(): void {
		$this->authorize( Nonce::ExamManage, Capability::ManageExams );

		$sessionId  = $this->requireInt( 'session_id' );
		$personId   = $this->requireInt( 'person_id' );
		$requestKey = $this->requireText( 'request_key' );

		$this->runOnBoard(
			$sessionId,
			function () use ( $personId, $sessionId, $requestKey ): void {
				$this->registration->registerByStaff( get_current_user_id(), $personId, $sessionId, $requestKey, $this->sanitizeBool( 'teacher_view' ) );
			}
		);
	}

	/** Удаление отменённой записи ученика без попыток: ответ — обновлённая доска. */
	public function ajaxDeleteExamRegistration(): void {
		$this->authorize( Nonce::ExamManage, Capability::ManageExams );

		$sessionId      = $this->requireInt( 'session_id' );
		$registrationId = $this->requireInt( 'registration_id' );

		$this->runOnBoard( $sessionId, fn () => $this->conduct->deleteCancelledRegistration( get_current_user_id(), $registrationId, $this->sanitizeBool( 'teacher_view' ) ) );
	}

	/** Допуск гостя на площадке: ответ — обновлённая доска. */
	public function ajaxAdmitExamGuest(): void {
		$this->authorize( Nonce::ExamManage, Capability::ManageExamGuests );

		$participationId = $this->requireInt( 'participation_id' );
		$sessionId       = $this->requireInt( 'session_id' );
		$admitted        = $this->sanitizeBool( 'admitted' );

		$this->runOnBoard( $sessionId, fn () => $this->conduct->admit( get_current_user_id(), $participationId, $admitted, $this->sanitizeBool( 'teacher_view' ) ) );
	}

	/** «Оповещение отправлено» (ручная отметка сотрудника в списке гостей): снятие снимает и подтверждение. */
	public function ajaxNotifyExamGuest(): void {
		$this->authorize( Nonce::ExamManage, Capability::ManageExamGuests );

		$participationId = $this->requireInt( 'participation_id' );
		$notified        = $this->sanitizeBool( 'notified' );

		$this->run( function () use ( $participationId, $notified ): array {
			$this->conduct->notifyGuest( get_current_user_id(), $participationId, $notified, $this->sanitizeBool( 'teacher_view' ) );

			return array( 'notified' => $notified );
		} );
	}

	/** «Запись подтверждена» (ручная отметка сотрудника у гостя): ответ — обновлённая доска. */
	public function ajaxConfirmExamGuest(): void {
		$this->authorize( Nonce::ExamManage, Capability::ManageExamGuests );

		$participationId = $this->requireInt( 'participation_id' );
		$sessionId       = $this->requireInt( 'session_id' );
		$confirmed       = $this->sanitizeBool( 'confirmed' );

		$this->runOnBoard( $sessionId, fn () => $this->conduct->confirmGuest( get_current_user_id(), $participationId, $confirmed, $this->sanitizeBool( 'teacher_view' ) ) );
	}

	/** «Выдать ссылку на вход»: адрес с ключом отдаётся один раз. */
	public function ajaxIssueExamEntryLink(): void {
		$this->authorize( Nonce::ExamManage, Capability::ManageExamGuests );

		$participationId = $this->requireInt( 'participation_id' );

		$this->run( fn (): array => array( 'url' => $this->conduct->issueEntryLink( get_current_user_id(), $participationId, $this->sanitizeBool( 'teacher_view' ) ) ) );
	}

	/**
	 * Удаление данных гостя по его запросу: обе проверки прав (раздел и персональные данные), причина обязательна. Ответ — обновлённая доска.
	 */
	public function ajaxAnonymizeExamGuest(): void {
		$this->authorizeAll( Nonce::ExamManage, array( Capability::ManageExamGuests, Capability::ManageLmsPlatform ) );
		if ( $this->rejectTeacherView() ) {
			return;
		}

		$participantId = $this->requireInt( 'participant_id' );
		$sessionId     = $this->requireInt( 'session_id' );
		$reason        = $this->sanitizeText( 'reason' );

		$this->runOnBoard( $sessionId, fn () => $this->retention->anonymizeByStaff( get_current_user_id(), $participantId, $reason ) );
	}

	/**
	 * Полное удаление тестовой заявки гостя: те же обе проверки прав, что и у обезличивания. Ответ — обновлённая доска.
	 */
	public function ajaxDeleteExamGuest(): void {
		$this->authorizeAll( Nonce::ExamManage, array( Capability::ManageExamGuests, Capability::ManageLmsPlatform ) );
		if ( $this->rejectTeacherView() ) {
			return;
		}

		$participantId = $this->requireInt( 'participant_id' );
		$sessionId     = $this->requireInt( 'session_id' );

		$this->runOnBoard( $sessionId, fn () => $this->guestDeletion->deleteByStaff( get_current_user_id(), $participantId ) );
	}

	/** «Ссылка передана»: ручная отметка (копирование её не ставит); `passed = 0` снимает её. Ответ — обновлённая доска. */
	public function ajaxMarkExamLinkPassed(): void {
		$this->authorize( Nonce::ExamManage, Capability::ManageExamGuests );

		$participationId = $this->requireInt( 'participation_id' );
		$sessionId       = $this->requireInt( 'session_id' );
		$purpose         = \Inc\Enums\Exam\ExamTokenPurpose::tryFrom( $this->sanitizeKey( 'purpose' ) );
		if ( null === $purpose ) {
			$this->error( 'Эту ссылку отметить нельзя.' );
			return;
		}

		$passed = ! $this->hasParam( 'passed' ) || $this->sanitizeBool( 'passed' );

		$this->runOnBoard( $sessionId, fn () => $this->conduct->markLinkPassed( get_current_user_id(), $participationId, $purpose, $passed, $this->sanitizeBool( 'teacher_view' ) ) );
	}

	/** «Скопировать ссылку результата»: выдаёт новый ключ (прежний перестаёт работать). Право — `ShareExamResults`. */
	public function ajaxIssueExamResultLink(): void {
		$this->authorize( Nonce::ExamManage, Capability::ShareExamResults );

		$participationId = $this->requireInt( 'participation_id' );

		$this->run( fn (): array => array( 'url' => $this->conduct->issueResultLink( get_current_user_id(), $participationId, $this->sanitizeBool( 'teacher_view' ) ) ) );
	}

	/** «Отозвать ссылку результата»: ответ — обновлённая доска. */
	public function ajaxRevokeExamResultLink(): void {
		$this->authorize( Nonce::ExamManage, Capability::ShareExamResults );

		$participationId = $this->requireInt( 'participation_id' );
		$sessionId       = $this->requireInt( 'session_id' );

		$this->runOnBoard( $sessionId, fn () => $this->conduct->revokeResultLink( get_current_user_id(), $participationId, $this->sanitizeBool( 'teacher_view' ) ) );
	}

	/** «Скопировать ссылку на оплату»: перевыпуск ключа, прежняя ссылка перестаёт работать. */
	public function ajaxIssueExamGuestPayLink(): void {
		$this->authorize( Nonce::ExamManage, Capability::ManageExamGuests );

		$applicationId = $this->requireInt( 'application_id' );

		$this->run( fn (): array => $this->onSite->reissuePayLink( get_current_user_id(), $applicationId, $this->sanitizeBool( 'teacher_view' ) ) );
	}

	/** «Принять без оплаты» (подарочное посещение): бронь становится записью; причина обязательна, ответ — обновлённая доска. */
	public function ajaxAcceptExamHoldWithoutPayment(): void {
		$this->authorize( Nonce::ExamManage, Capability::ManageExamGuests );

		$sessionId     = $this->requireInt( 'session_id' );
		$applicationId = $this->requireInt( 'application_id' );
		$reason        = $this->sanitizeMultilineText( 'reason' );

		$this->runOnBoard( $sessionId, fn () => $this->onSite->acceptWithoutPayment( get_current_user_id(), $applicationId, $reason, $sessionId, $this->sanitizeBool( 'teacher_view' ) ) );
	}

	/**
	 * Выполняет действие и отвечает обновлённой доской сеанса.
	 *
	 * @param callable():void $action
	 */
	private function runOnBoard( int $sessionId, callable $action ): void {
		$this->run(
			function () use ( $sessionId, $action ): array {
				$this->board->assertSessionAccess( get_current_user_id(), $sessionId, $this->sanitizeBool( 'teacher_view' ) );
				$action();

				return array( 'board' => $this->boardOf( $sessionId ) );
			}
		);
	}

	/** Действия администратора не выполняются из зоны преподавателя. */
	private function rejectTeacherView(): bool {
		if ( ! $this->sanitizeBool( 'teacher_view' ) ) {
			return false;
		}
		$this->fail( ErrorCode::ExamAccess, 'Действие доступно в зоне администратора.' );
		return true;
	}

	/** Доска сеанса; с флагом `all` — строки всех сеансов проведения (режим «Все сеансы»), действия при этом те же. */
	private function boardOf( int $sessionId ): array {
		return $this->board->sessionBoard( get_current_user_id(), $sessionId, $this->sanitizeBool( 'all' ), $this->sanitizeBool( 'teacher_view' ) );
	}

	/**
	 * Успех — данными, отказ сервиса с кодом — `fail()`, ошибка проверки ввода — `error()`.
	 *
	 * @param callable():array<string, mixed> $action
	 */
	private function run( callable $action ): void {
		try {
			$this->success( $action() );
		} catch ( CodedException $e ) {
			$this->fail( $e->errorCode, $e->getMessage() );
		} catch ( \InvalidArgumentException $e ) {
			$this->error( $e->getMessage() );
		}
	}
}
