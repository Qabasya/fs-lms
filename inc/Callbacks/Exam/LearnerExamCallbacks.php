<?php
/**
 * AJAX экзаменов в кабинете ученика и родителя.
 *
 * @package FS_LMS
 */

declare( strict_types=1 );

namespace Inc\Callbacks\Exam;

use Inc\Core\BaseController;
use Inc\DTO\Exam\RegistrationResultDTO;
use Inc\Enums\Log\ErrorCode;
use Inc\Enums\Wp\Nonce;
use Inc\Services\Exam\ExamRegistrationService;
use Inc\Services\Exam\ExamReviewProjection;
use Inc\Services\Exam\LearnerExamsService;
use Inc\Services\Profile\ProfileViewResolver;
use Inc\Shared\CodedException;
use Inc\Shared\PluginLogger;
use Inc\Shared\Traits\Sanitizer;

/**
 * AJAX экзаменов в кабинете ученика и родителя.
 *
 * Без capability (у ученика и родителя нет LMS-прав): доступ — нонс + владелец данных.
 * Ученик видит и меняет только себя, родитель — только читает данные своих детей
 * (`ProfileContext::resolveSubjectPersonId()`); записаться, перенести или отменить может
 * только сам ученик.
 */
class LearnerExamCallbacks extends BaseController {

	use Sanitizer;

	/** Получает контекст ученика/родителя, операции записи и представление карточек. */
	public function __construct(
		private readonly ProfileViewResolver $resolver,
		private readonly LearnerExamsService $exams,
		private readonly ExamRegistrationService $registration,
		private readonly ExamReviewProjection $reviews,
		private readonly ?\Inc\Services\Exam\ExamScanService $scans = null,
		private readonly ?\Inc\Services\Exam\ExamScanResponder $scanResponder = null,
	) {
		parent::__construct();
	}

	/** Возвращает карточки для контекста ученика или родителя, разрешённого резолвером. */
	public function ajaxGetLearnerExams(): void {
		Nonce::ExamLearner->verify();

		if ( ! is_user_logged_in() ) {
			$this->error( 'Требуется вход в кабинет.' );
			return;
		}

		$ctx      = $this->resolver->context( get_current_user_id() );
		$personId = $ctx->resolveSubjectPersonId( $this->sanitizeInt( 'student_person_id' ) );
		if ( null === $personId ) {
			$this->error( 'Профиль учащегося не найден.' );
			return;
		}

		$this->success( $this->exams->build( $personId, $ctx->readOnly ) );
	}

	/** Записывает ученика на выбранный сеанс и возвращает обновлённые карточки с предупреждениями. */
	public function ajaxRegisterForExam(): void {
		$personId = $this->writablePersonId();
		if ( null === $personId ) {
			return;
		}

		$sessionId  = $this->sanitizeInt( 'session_id' );
		$requestKey = $this->sanitizeKey( 'request_key' );
		if ( 0 === $sessionId || '' === $requestKey ) {
			$this->error( 'Недостаточно данных для записи.' );
			return;
		}

		$this->run( $personId, fn () => $this->registration->register( $personId, $sessionId, $requestKey ) );
	}

	/** Переносит собственную запись; версия и ключ повторного запроса передаются сервису. */
	public function ajaxChangeExamRegistration(): void {
		$personId = $this->writablePersonId();
		if ( null === $personId ) {
			return;
		}

		$sessionId  = $this->sanitizeInt( 'session_id' );
		$requestKey = $this->sanitizeKey( 'request_key' );
		if ( 0 === $sessionId || '' === $requestKey ) {
			$this->error( 'Недостаточно данных для переноса.' );
			return;
		}

		$version = $this->sanitizeIntOrNull( 'version' );

		$this->run( $personId, fn () => $this->registration->change( $personId, $sessionId, $requestKey, $version ) );
	}

	/** Отменяет собственную запись и возвращает обновлённые карточки. */
	public function ajaxCancelExamRegistration(): void {
		$personId = $this->writablePersonId();
		if ( null === $personId ) {
			return;
		}

		$eventId    = $this->sanitizeInt( 'event_id' );
		$requestKey = $this->sanitizeKey( 'request_key' );
		if ( 0 === $eventId || '' === $requestKey ) {
			$this->error( 'Недостаточно данных для отмены.' );
			return;
		}

		$version = $this->sanitizeIntOrNull( 'version' );

		$this->run( $personId, fn () => $this->registration->cancelBySelf( $personId, $eventId, $requestKey, $version ) );
	}

	/**
	 * Разбор результата: ученик — своего, родитель — своего ребёнка. Попытка определяется участием
	 * этого человека в этом проведении; `attempt_id` из запроса не принимается вовсе.
	 */
	public function ajaxGetExamReview(): void {
		Nonce::ExamLearner->verify();

		if ( ! is_user_logged_in() ) {
			$this->error( 'Требуется вход в кабинет.' );
			return;
		}

		$ctx      = $this->resolver->context( get_current_user_id() );
		$personId = $ctx->resolveSubjectPersonId( $this->sanitizeInt( 'student_person_id' ) );
		$eventId  = $this->sanitizeInt( 'event_id' );

		$review = null !== $personId && 0 !== $eventId ? $this->reviews->forStudent( $personId, $eventId ) : null;
		if ( null === $review ) {
			// Чужое проведение и отсутствие участия отвечают одинаково и без подробностей.
			$this->fail( ErrorCode::ExamAccess, 'Результат недоступен.' );
			return;
		}

		if ( ! empty( $review['scan']['id'] ) ) {
			$url = add_query_arg( array(
				'action' => \Inc\Enums\Wp\AjaxHook::DownloadLearnerExamScan->jsAction(),
				'security' => Nonce::ExamLearner->create(), 'student_person_id' => $personId, 'event_id' => $eventId,
				'scan' => $review['scan']['id'],
			), admin_url( 'admin-ajax.php' ) );
			$review['scan']['open_url'] = $url;
			$review['scan']['download_url'] = add_query_arg( array( 'download' => '1' ), $url );
		}
		$this->success( $review );
	}

	public function ajaxDownloadLearnerExamScan(): void {
		Nonce::ExamLearner->verify();
		$person = is_user_logged_in() ? $this->resolver->context( get_current_user_id() )->resolveSubjectPersonId( $this->sanitizeGetInt( 'student_person_id' ) ) : null;
		$file = null !== $person ? $this->scans->forLearner( $person, $this->sanitizeGetInt( 'event_id' ), $this->sanitizeGetKey( 'scan' ) ) : null;
		$this->scanResponder->send( $file, 1 === $this->sanitizeGetInt( 'download' ) );
	}

	/**
	 * Person-id ученика для операций записи. Родитель и чужие роли отвечают отказом:
	 * записывается, переносит и отменяет только сам ученик.
	 */
	private function writablePersonId(): ?int {
		Nonce::ExamLearner->verify();

		if ( ! is_user_logged_in() ) {
			$this->error( 'Требуется вход в кабинет.' );
			return null;
		}

		$ctx = $this->resolver->context( get_current_user_id() );
		if ( $ctx->readOnly || null === $ctx->personId ) {
			$this->fail( ErrorCode::ExamAccess, 'Записываться и менять запись может только сам ученик.' );
			return null;
		}

		return $ctx->personId;
	}

	/**
	 * Выполняет операцию записи и отвечает обновлённым списком карточек; предупреждения операции
	 * (`lesson_overlap`: сеанс пришёлся на занятие) идут рядом с карточками, запись при этом создана.
	 * Отказ правила — код и текст сервиса; любой другой сбой — общий текст, подробности в журнал.
	 */
	private function run( int $personId, callable $operation ): void {
		try {
			$result = $operation();
		} catch ( CodedException $e ) {
			$this->fail( $e->errorCode, $e->getMessage() );
			return;
		} catch ( \Throwable $e ) {
			PluginLogger::exception( 'LearnerExamCallbacks', $e, array( 'person_id' => $personId ), true );
			$this->error( 'Не удалось выполнить действие. Попробуйте ещё раз.' );
			return;
		}

		$warnings = $result instanceof RegistrationResultDTO ? $result->warnings : array();

		$this->success( $this->exams->build( $personId, false ) + array( 'warnings' => $warnings ) );
	}
}
