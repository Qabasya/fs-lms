<?php
/**
 * AJAX очереди «Оплачено, требуется помощь» (этап 8.8.3).
 *
 * @package FS_LMS
 */

declare( strict_types=1 );

namespace Inc\Callbacks\Exam;

use Inc\Core\BaseController;
use Inc\Enums\Access\Capability;
use Inc\Enums\Exam\ManualResolutionKind;
use Inc\Enums\Wp\Nonce;
use Inc\Services\Exam\ExamPaymentQueueService;
use Inc\Services\Exam\GuestApplicationService;
use Inc\Shared\CodedException;
use Inc\Shared\Traits\Authorizer;
use Inc\Shared\Traits\Sanitizer;

/**
 * AJAX очереди «Оплачено, требуется помощь» (этап 8.8.3).
 *
 * Достаточно любого из прав `ResolveExamPayments` (офис, администратор) или `ManageExams` (преподаватель); **область** (какое проведение) решает сервис.
 * Офис видит только эту очередь и не получает прав создавать или публиковать проведения: экшены управления проведением требуют `ManageExams`.
 * Nonce — `ExamManage` общего блока кабинета экзаменов.
 */
class ExamPaymentQueueCallbacks extends BaseController {

	use Authorizer;
	use Sanitizer;

	private const KINDS = array(
		ManualResolutionKind::Transferred,
		ManualResolutionKind::RefundedOutside,
		ManualResolutionKind::Other,
	);

	/** Получает очередь и ручное урегулирование заявок как отдельные ответственности. */
	public function __construct(
		private readonly ExamPaymentQueueService $queue,
		private readonly GuestApplicationService $applications,
	) {
		parent::__construct();
	}

	/** Возвращает очередь заявок, требующих сверки или ручного решения. */
	public function ajaxGetExamPaymentQueue(): void {
		$this->authorizeAny( Nonce::ExamManage, array( Capability::ResolveExamPayments, Capability::ManageExams ) );

		$tab = $this->sanitizeKey( 'tab' );

		$tab = in_array( $tab, array( ExamPaymentQueueService::TAB_RESOLVED, ExamPaymentQueueService::TAB_WITHOUT_PAYMENT ), true ) ? $tab : ExamPaymentQueueService::TAB_NEEDS_HELP;
		$applicationId = $this->sanitizeInt( 'application_id' );
		$this->success( $applicationId > 0 ? $this->queue->list( get_current_user_id(), $tab, $applicationId ) : $this->queue->list( get_current_user_id(), $tab ) );
	}

	/** Передаёт выбранное ручное решение сервису и возвращает обновлённую очередь. */
	public function ajaxResolveExamPayment(): void {
		$this->authorizeAny( Nonce::ExamManage, array( Capability::ResolveExamPayments, Capability::ManageExams ) );

		$applicationId = $this->requireInt( 'application_id' );
		$kind          = ManualResolutionKind::tryFrom( $this->sanitizeKey( 'kind' ) );
		$sessionId     = $this->sanitizeInt( 'session_id' );
		$reason        = $this->sanitizeMultilineText( 'reason' );
		$amount        = $this->sanitizeText( 'amount' );

		if ( null === $kind || ! in_array( $kind, self::KINDS, true ) ) {
			$this->error( 'Выберите, как урегулировать заявку.' );
			return;
		}

		try {
			$this->applications->resolve( get_current_user_id(), $applicationId, $kind, $sessionId > 0 ? $sessionId : null, $reason, '' !== $amount ? $amount : null );
			$this->success( $this->queue->list( get_current_user_id(), ExamPaymentQueueService::TAB_NEEDS_HELP ) );
		} catch ( CodedException $e ) {
			$this->fail( $e->errorCode, $e->getMessage() );
		}
	}
}
