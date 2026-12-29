<?php
/**
 * AJAX планирования экзаменов сотрудником (этап 4): план предмета, проведения, сеансы, публикация, отмена.
 *
 * @package FS_LMS
 */

declare( strict_types=1 );

namespace Inc\Callbacks\Exam;

use Inc\Core\BaseController;
use Inc\DTO\Exam\ExamEventDTO;
use Inc\Enums\Access\Capability;
use Inc\Enums\Wp\Nonce;
use Inc\Repositories\WPDBRepositories\ExamEventRepository;
use Inc\Services\Exam\ExamEventService;
use Inc\Services\Exam\ExamLaunchChecklist;
use Inc\Services\Exam\ExamPlanService;
use Inc\Shared\CodedException;
use Inc\Shared\Traits\Authorizer;
use Inc\Shared\Traits\Sanitizer;

/**
 * AJAX планирования экзаменов сотрудником (этап 4): план предмета, проведения, сеансы, публикация, отмена.
 *
 * Все действия — под `Capability::ManageExams` и nonce `ExamManage`; доступ к предмету и конкретному проведению проверяет сервис
 * (`ExamAccessGuard`): право открывает раздел, guard — своё проведение. Отказ сервиса с кодом уходит клиенту через `fail()` вместе
 * с кодом и номером инцидента; ошибка проверки формы — тем же путём. Времена в ответах — местные.
 */
class ExamEventCallbacks extends BaseController {

	use Authorizer;
	use Sanitizer;

	/** Получает команды проведения и отдельные представления плана для AJAX-ответов. */
	public function __construct(
		private readonly ExamPlanService $plans,
		private readonly ExamEventService $events,
		private readonly ExamLaunchChecklist $checklist,
		private readonly ExamEventRepository $eventRepo,
	) {
		parent::__construct();
	}

	/** Возвращает план проведения вместе с готовностью гостевой записи. */
	public function ajaxGetExamPlan(): void {
		$this->authorize( Nonce::ExamManage, Capability::ManageExams );

		$subjectKey = $this->requireKey( 'subject_key' );
		$eventId    = $this->sanitizeInt( 'event_id' );

		$this->run(
			function () use ( $subjectKey, $eventId ): array {
				$plan = $this->plans->build( get_current_user_id(), $subjectKey, $eventId > 0 ? $eventId : null );

				// Готовность гостевой записи (11a.6.7): для выбранного проведения и для формы «Новое проведение» (без проведения).
				$selected           = null !== $plan['event'] ? $this->eventRepo->find( (int) $plan['event']['id'] ) : null;
				$plan['launch']     = $this->launch( $selected );
				$plan['launch_new'] = $this->launch( null );

				return $plan;
			}
		);
	}

	/**
	 * Чек-лист запуска для формы проведения: пункты с подсказками и общий признак готовности.
	 *
	 * @return array{items: list<array{key: string, label: string, ok: bool, hint: string}>, ready: bool}
	 */
	private function launch( ?\Inc\DTO\Exam\ExamEventDTO $event ): array {
		$items = $this->checklist->check( $event );

		return array(
			'items' => $items,
			'ready' => array() === array_filter( $items, static fn ( array $i ): bool => ! $i['ok'] ),
		);
	}

	/** Сохраняет сеанс и возвращает его представление для формы расписания. */
	public function ajaxSaveExamSession(): void {
		$this->authorize( Nonce::ExamManage, Capability::ManageExams );

		$eventId   = $this->requireInt( 'event_id' );
		$sessionId = $this->sanitizeInt( 'session_id' );
		$version   = $this->hasParam( 'version' ) ? $this->sanitizeInt( 'version' ) : null;
		if ( $this->sanitizeBool( 'responsible_only' ) ) {
			$responsible = $this->requireInt( 'responsible_user_id' );
			$this->run( fn (): array => array( 'session' => $this->plans->sessionPayload(
				$this->events->reassignResponsible( get_current_user_id(), $eventId, $sessionId, $responsible, (int) $version )
			) ) );
			return;
		}
		$input     = array(
			'date'          => $this->sanitizeText( 'date' ),
			'time'          => $this->sanitizeText( 'time' ),
			'assessment_id' => $this->sanitizeInt( 'assessment_id' ),
			'room_id'       => $this->sanitizeInt( 'room_id' ),
		);
		if ( $sessionId <= 0 ) {
			$input['responsible_user_id'] = $this->requireInt( 'responsible_user_id' );
		} elseif ( $this->hasParam( 'responsible_user_id' ) ) {
			$input['responsible_user_id'] = $this->sanitizeInt( 'responsible_user_id' );
		}
		if ( $this->hasParam( 'additional_assessment_ids' ) ) {
			$input['additional_assessment_ids'] = $this->sanitizeIntList( 'additional_assessment_ids' );
		}
		// Показ ученикам: не прислан — не меняется (новый сеанс — виден).
		if ( $this->hasParam( 'visible_to_students' ) ) {
			$input['visible_to_students'] = $this->sanitizeBool( 'visible_to_students' );
		}

		$this->run(
			fn (): array => array(
				'session' => $this->plans->sessionPayload(
					$this->events->saveSession( get_current_user_id(), $eventId, $input, $sessionId > 0 ? $sessionId : null, $sessionId > 0 ? $version : null )
				),
			)
		);
	}

	/** Удаляет сеанс через доменный сервис и подтверждает его ID. */
	public function ajaxDeleteExamSession(): void {
		$this->authorize( Nonce::ExamManage, Capability::ManageExams );

		$sessionId = $this->requireInt( 'session_id' );

		$this->run(
			function () use ( $sessionId ): array {
				$this->events->deleteSession( get_current_user_id(), $sessionId );

				return array( 'session_id' => $sessionId );
			}
		);
	}

	/** Создаёт черновик или обновляет существующее проведение и возвращает его представление. */
	public function ajaxSaveExamEvent(): void {
		$this->authorize( Nonce::ExamManage, Capability::ManageExams );

		$eventId = $this->sanitizeInt( 'event_id' );
		$version = $this->hasParam( 'version' ) ? $this->sanitizeInt( 'version' ) : 0;
		$input   = array(
			'subject_key'                => $this->sanitizeKey( 'subject_key' ),
			'title'                      => $this->sanitizeText( 'title' ),
			'description'                => $this->sanitizeMultilineText( 'description' ),
			'period_from'                => $this->sanitizeText( 'period_from' ),
			'period_to'                  => $this->sanitizeText( 'period_to' ),
			'registration_opens_at'      => $this->sanitizeText( 'registration_opens_at' ),
			'registration_closes_at'     => $this->sanitizeText( 'registration_closes_at' ),
			'default_assessment_id'      => $this->sanitizeInt( 'default_assessment_id' ),
			'guest_registration_enabled' => $this->sanitizeBool( 'guest_registration_enabled' ),
		);

		$this->run(
			function () use ( $eventId, $version, $input ): array {
				$event = $eventId > 0
				? $this->events->updateEvent( get_current_user_id(), $eventId, $input, $version )
				: $this->events->createDraft( get_current_user_id(), $input );

				return array( 'event' => $this->plans->eventPayload( $event ) );
			}
		);
	}

	/** Публикует проведение с проверкой версии и возвращает его представление. */
	public function ajaxPublishExamEvent(): void {
		$this->authorize( Nonce::ExamManage, Capability::ManageExams );

		$eventId = $this->requireInt( 'event_id' );
		$version = $this->sanitizeInt( 'version' );

		$this->run( fn (): array => array( 'event' => $this->plans->eventPayload( $this->events->publish( get_current_user_id(), $eventId, $version ) ) ) );
	}

	/** Передаёт новое расписание, причину и версию сервису переноса сеанса. */
	public function ajaxMoveExamSession(): void {
		$this->authorize( Nonce::ExamManage, Capability::ManageExams );

		$sessionId = $this->requireInt( 'session_id' );
		$reason    = $this->sanitizeMultilineText( 'reason' );
		$version   = $this->sanitizeInt( 'version' );
		$input     = array(
			'date'    => $this->sanitizeText( 'date' ),
			'time'    => $this->sanitizeText( 'time' ),
			'room_id' => $this->sanitizeInt( 'room_id' ),
		);

		$this->run(
			fn (): array => array(
				'session' => $this->plans->sessionPayload( $this->events->moveSession( get_current_user_id(), $sessionId, $input, $reason, $version ) ),
			)
		);
	}

	/** Отменяет сеанс с причиной и проверкой версии, подтверждает его ID. */
	public function ajaxCancelExamSession(): void {
		$this->authorize( Nonce::ExamManage, Capability::ManageExams );

		$sessionId = $this->requireInt( 'session_id' );
		$reason    = $this->sanitizeMultilineText( 'reason' );
		$version   = $this->sanitizeInt( 'version' );

		$this->run(
			function () use ( $sessionId, $reason, $version ): array {
				$this->events->cancelSession( get_current_user_id(), $sessionId, $reason, $version );

				return array( 'session_id' => $sessionId );
			}
		);
	}

	/** Отменяет проведение с причиной и проверкой версии, подтверждает его ID. */
	public function ajaxCancelExamEvent(): void {
		$this->authorize( Nonce::ExamManage, Capability::ManageExams );

		$eventId = $this->requireInt( 'event_id' );
		$reason  = $this->sanitizeMultilineText( 'reason' );
		$version = $this->sanitizeInt( 'version' );

		$this->run(
			function () use ( $eventId, $reason, $version ): array {
				$this->events->cancelEvent( get_current_user_id(), $eventId, $reason, $version );

				return array( 'event_id' => $eventId );
			}
		);
	}

	/** Удаляет проведение без записей участников (проверка версии на сервисе). */
	public function ajaxDeleteExamEvent(): void {
		$this->authorize( Nonce::ExamManage, Capability::ManageExams );

		$eventId = $this->requireInt( 'event_id' );
		$version = $this->sanitizeInt( 'version' );

		$this->run(
			function () use ( $eventId, $version ): array {
				$this->events->deleteEvent( get_current_user_id(), $eventId, $version );

				return array( 'event_id' => $eventId );
			}
		);
	}

	/**
	 * Выполняет действие и отвечает: успех — данными, отказ сервиса с кодом — `fail()`, прочая ошибка проверки — `error()`.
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
