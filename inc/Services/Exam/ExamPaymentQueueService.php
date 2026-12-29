<?php
/**
 * Очередь «Оплачено, требуется помощь» (этап 8.8.3): оплаченные гостевые заявки, которым не хватило места, и уже урегулированные.
 *
 * @package FS_LMS
 */

declare( strict_types=1 );

namespace Inc\Services\Exam;

use Inc\Managers\Person\UserManager;

use Inc\DTO\Exam\ExamGuestApplicationDTO;
use Inc\DTO\Exam\ExamManualResolutionDTO;
use Inc\Enums\Exam\ExamSessionStatus;
use Inc\Enums\Exam\GuestApplicationState;
use Inc\Repositories\WPDBRepositories\ExamEventRepository;
use Inc\Repositories\WPDBRepositories\ExamGuestApplicationRepository;
use Inc\Repositories\WPDBRepositories\ExamManualResolutionRepository;
use Inc\Repositories\WPDBRepositories\ExamParticipantRepository;
use Inc\Repositories\WPDBRepositories\ExamPaymentLinkRepository;
use Inc\Repositories\WPDBRepositories\ExamSessionRepository;
use Inc\Repositories\WPDBRepositories\RoomRepository;

/**
 * Очередь «Оплачено, требуется помощь» (этап 8.8.3): оплаченные гостевые заявки, которым не хватило места, и уже урегулированные.
 *
 * Только чтение. Видимость — по проведению ({@see ExamAccessGuard::canResolvePayments()}): офис и администратор видят всё,
 * преподаватель — свои проведения. В строке — гость, проведение, сеанс заявки, заказ и сумма, причина, время последней сверки,
 * ответственный за проведение и сеансы того же проведения со свободным местом для переноса. Контактов гостя здесь нет.
 */
class ExamPaymentQueueService {

	public const TAB_NEEDS_HELP = 'needs_help';
	public const TAB_RESOLVED   = 'resolved';
	public const TAB_WITHOUT_PAYMENT = 'without_payment';

	/** Получает оплаченные конфликты и ручные решения для очереди в области доступа сотрудника. */
	public function __construct(
		private readonly ExamGuestApplicationRepository $applications,
		private readonly ExamManualResolutionRepository $resolutions,
		private readonly ExamPaymentLinkRepository $links,
		private readonly ExamEventRepository $events,
		private readonly ExamSessionRepository $sessions,
		private readonly ExamParticipantRepository $participants,
		private readonly GuestParticipantMaterializer $guestData,
		private readonly ExamAccessGuard $guard,
		private readonly ExamTime $time,
		private readonly UserManager $users,
		private readonly RoomRepository $rooms,
	) {}

	/**
	 * Готовит очередь проблемных платежей либо историю решений в области доступа сотрудника.
	 *
	 * @return array{items: list<array<string, mixed>>}
	 */
	public function list( int $actorUserId, string $tab, int $applicationId = 0 ): array {
		return array(
			'items' => self::TAB_NEEDS_HELP === $tab ? $this->needsHelp( $actorUserId ) : $this->resolved( $actorUserId, self::TAB_WITHOUT_PAYMENT === $tab, $applicationId ),
		);
	}

	/**
	 * Выбирает доступные сотруднику оплаченные заявки, требующие решения.
	 *
	 * @return list<array<string, mixed>>
	 */
	private function needsHelp( int $actorUserId ): array {
		$items = array();
		$roomNames = null;
		foreach ( $this->applications->listByState( GuestApplicationState::PaidNeedsResolution->value ) as $application ) {
			$event = $this->events->find( $application->eventId );
			if ( null === $event || ! $this->guard->canResolvePayments( $actorUserId, $event ) ) {
				continue;
			}

			$roomNames ??= array_column( $this->rooms->findAll(), 'name', 'id' );
			$items[] = $this->base( $application, $event->title, $event->ownerUserId ) + array(
				'reason'  => $this->reasonFor( $application ),
				'targets' => $this->targets( $application, $roomNames ),
			);
		}

		return $items;
	}

	/**
	 * Готовит историю ручных решений по доступным сотруднику заявкам.
	 *
	 * @return list<array<string, mixed>>
	 */
	private function resolved( int $actorUserId, bool $withoutPayment, int $applicationId ): array {
		$items = array();
		$resolutions = $applicationId > 0 ? $this->resolutions->findByApplication( $applicationId ) : ( $withoutPayment ? $this->resolutions->listRecentForApplications( 100, \Inc\Enums\Exam\ManualResolutionKind::AcceptedManually ) : $this->resolutions->listRecentForApplications() );
		foreach ( $resolutions as $resolution ) {
			if ( $withoutPayment && \Inc\Enums\Exam\ManualResolutionKind::AcceptedManually->value !== $resolution->kind ) {
				continue;
			}
			$application = null !== $resolution->applicationId ? $this->applications->find( $resolution->applicationId ) : null;
			$event       = null !== $application ? $this->events->find( $application->eventId ) : null;
			if ( null === $application || null === $event || ! $this->guard->canResolvePayments( $actorUserId, $event ) ) {
				continue;
			}

			$items[] = $this->base( $application, $event->title, $event->ownerUserId ) + $this->resolutionView( $resolution );
		}

		return $items;
	}

	/**
	 * Готовит общие сведения о заявке, платеже и сеансе для строки очереди.
	 *
	 * @return array<string, mixed>
	 */
	private function base( ExamGuestApplicationDTO $application, string $eventTitle, int $ownerId ): array {
		$link    = $this->links->findByApplication( $application->id )[0] ?? null;
		$session = $this->sessions->find( $application->sessionId );
		$ownerId = $session?->responsibleUserId ?? $ownerId;
		$owner   = $ownerId > 0 ? $this->users->find( $ownerId ) : null;

		return array(
			'application_id'   => $application->id,
			'guest'            => $this->guestName( $application ),
			'event_title'      => $eventTitle,
			'session'          => null !== $session ? $this->sessionLabel( $session->scheduledAt ) : '',
			'order_id'         => $link?->wcOrderId,
			'amount'           => $link?->amount,
			'payment_state'    => $link?->paymentState,
			'currency'         => $link?->currency,
			'last_reconciled'  => null !== $link?->lastReconciledAt ? $this->time->toLocal( $link->lastReconciledAt ) : null,
			'responsible_name' => $owner ? (string) $owner->display_name : '',
		);
	}

	/** Причина считается по текущему состоянию сеанса: отдельно её никто не хранит, а картина меняется (место могло освободиться). */
	private function reasonFor( ExamGuestApplicationDTO $application ): string {
		$session = $this->sessions->find( $application->sessionId );
		if ( null === $session || ExamSessionStatus::Cancelled->value === $session->status ) {
			return 'Сеанс отменён.';
		}
		if ( $session->scheduledAt <= $this->time->nowUtc() ) {
			return 'Сеанс уже начался.';
		}
		if ( $session->occupiedCount >= $session->capacity ) {
			return 'В сеансе не осталось мест.';
		}

		return 'Не удалось подтвердить запись: проверьте, нет ли у гостя другой записи.';
	}

	/**
	 * Сеансы того же проведения, куда можно перенести: открыты, не закончились, есть свободное место; свой сеанс заявки не предлагается.
	 *
	 * @param array<int, string> $roomNames Названия кабинетов, прочитанные пакетно.
	 * @return list<array{id: int, label: string, free: int}>
	 */
	private function targets( ExamGuestApplicationDTO $application, array $roomNames ): array {
		$now     = $this->time->nowUtc();
		$targets = array();
		foreach ( $this->sessions->findByEvent( $application->eventId ) as $session ) {
			$free = $session->capacity - $session->occupiedCount;
			if ( $session->id === $application->sessionId || ExamSessionStatus::Open->value !== $session->status || $session->plannedEndAt <= $now || $free <= 0 ) {
				continue;
			}
			$targets[] = array(
				'id'    => $session->id,
				'label' => ExamSessionLabel::fromLocal( $this->time->toLocal( $session->scheduledAt ), $roomNames[ $session->roomId ] ?? '' ),
				'free'  => $free,
			);
		}

		return $targets;
	}

	/**
	 * Готовит сведения об авторе ручного решения и новом сеансе.
	 *
	 * @return array<string, mixed>
	 */
	private function resolutionView( ExamManualResolutionDTO $resolution ): array {
		$actor = $this->users->find( $resolution->actorUserId );
		$new   = null !== $resolution->newSessionId ? $this->sessions->find( $resolution->newSessionId ) : null;

		return array(
			'kind'        => $resolution->kind,
			'kind_label'  => \Inc\Enums\Exam\ManualResolutionKind::tryFrom( $resolution->kind )?->label() ?? $resolution->kind,
			'reason'      => $resolution->reason,
			'resolved_by' => $actor ? (string) $actor->display_name : '',
			'resolved_at' => $this->time->toLocal( $resolution->createdAt ),
			'refund'      => $resolution->amount,
			'new_session' => null !== $new ? $this->sessionLabel( $new->scheduledAt ) : null,
		);
	}

	/**
	 * Восстанавливает имя из участника или черновика заявки для очереди сотрудника.
	 */
	private function guestName( ExamGuestApplicationDTO $application ): string {
		$participant = null !== $application->participantId ? $this->participants->find( $application->participantId ) : null;
		$name        = null !== $participant ? $this->guestData->displayName( $participant ) : null;

		return $name ?? ( '' !== $this->guestData->draftName( $application ) ? $this->guestData->draftName( $application ) : 'Гость' );
	}

	/**
	 * Собирает подпись назначенного сеанса в местном времени сайта.
	 */
	private function sessionLabel( string $scheduledAtUtc ): string {
		$local = $this->time->toLocal( $scheduledAtUtc );

		return substr( $local, 8, 2 ) . '.' . substr( $local, 5, 2 ) . '.' . substr( $local, 0, 4 ) . ' ' . substr( $local, 11, 5 );
	}
}
