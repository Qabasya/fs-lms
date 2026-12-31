<?php

declare( strict_types=1 );

namespace Inc\Services\Exam;

use Inc\DTO\Exam\ExamParticipationDTO;
use Inc\DTO\Assessment\AttemptDTO;
use Inc\DTO\Exam\ExamReportDTO;
use Inc\DTO\Exam\ExamScanDTO;
use Inc\Enums\Assessment\AttemptStatus;
use Inc\Enums\Exam\ExamLogAction;
use Inc\Enums\Exam\ExamAudience;
use Inc\Enums\Log\ErrorCode;
use Inc\Repositories\WPDBRepositories\AssessmentAttemptRepository;
use Inc\Repositories\WPDBRepositories\ExamEventRepository;
use Inc\Repositories\WPDBRepositories\ExamParticipantRepository;
use Inc\Repositories\WPDBRepositories\ExamParticipationRepository;
use Inc\Repositories\WPDBRepositories\ExamReportMemberRepository;
use Inc\Repositories\WPDBRepositories\ExamScanRepository;
use Inc\Shared\CodedException;
use Inc\Shared\Traits\TransactionRunner;

/** Один защищённый скан. Все выдачи привязаны к актуальной попытке и области доступа. */
class ExamScanService {
	use TransactionRunner;

	public const MAX_BYTES = 8 * 1024 * 1024;

	public function __construct(
		private readonly ExamScanRepository $scans,
		private readonly AssessmentAttemptRepository $attempts,
		private readonly ExamParticipationRepository $participations,
		private readonly ExamParticipantRepository $participants,
		private readonly ExamEventRepository $events,
		private readonly ExamAccessGuard $guard,
		private readonly HybridExamReviewService $hybrid,
		private readonly ExamResultStatusService $states,
		private readonly ExamReportService $reports,
		private readonly ExamReportMemberRepository $members,
	) {}

	/** HTTP-описатель нельзя подменить локальным путём из POST. */
	public function upload( int $actor, int $attemptId, int $version, ?array $file, string $reason, bool $teacherView = false ): array {
		$path = $file['tmp_name'] ?? null;
		if ( UPLOAD_ERR_OK !== ( $file['error'] ?? null ) || ! is_string( $path ) || ! is_uploaded_file( $path ) ) {
			throw new CodedException( ErrorCode::ExamInput, 'Не удалось загрузить PDF. Проверьте размер файла и повторите попытку.' );
		}
		// Ограничиваем чтение даже при неверном size в дескрипторе.
		$content = file_get_contents( $path, false, null, 0, self::MAX_BYTES + 1 );
		if ( false === $content ) {
			throw new CodedException( ErrorCode::ExamInput, 'Не удалось прочитать загруженный файл.' );
		}
		return $this->save( $actor, $attemptId, $version, (string) ( $file['name'] ?? '' ), $content, $reason, $teacherView );
	}

	/** Проверка формата по содержимому и структуре, без преобразования оригинала. */
	public function validate( string $name, string $content ): void {
		if ( '' === $content || strlen( $content ) > self::MAX_BYTES ) {
			throw new CodedException( ErrorCode::ExamInput, 'Допустим один PDF-файл размером до 8 МБ.' );
		}
		if ( 'pdf' !== strtolower( pathinfo( $name, PATHINFO_EXTENSION ) )
			|| 'application/pdf' !== ( new \finfo( FILEINFO_MIME_TYPE ) )->buffer( $content )
			|| ! preg_match( '/^%PDF-[12]\.\d(?:\r|\n)/', $content )
			|| ! preg_match( '/startxref\s+(\d+)\s+%%EOF\s*$/D', substr( $content, -4096 ), $matches ) ) {
			throw new CodedException( ErrorCode::ExamInput, 'Выберите корректный PDF-документ.' );
		}
		$offset = (int) $matches[1];
		if ( $offset <= 0 || $offset >= strlen( $content ) || ! preg_match( '/^(?:xref\b|\d+\s+\d+\s+obj\b)/', substr( $content, $offset, 128 ) ) ) {
			throw new CodedException( ErrorCode::ExamInput, 'PDF повреждён: таблица ссылок отсутствует.' );
		}
	}

	/** Сохраняет файл и версию результата в одной транзакции. Используется HTTP-загрузкой и тестами. */
	public function save( int $actor, int $attemptId, int $version, string $name, string $content, string $reason, bool $teacherView = false ): array {
		$this->validate( $name, $content );
		$reason = trim( $reason );
		if ( mb_strlen( $reason ) > 500 ) {
			throw new CodedException( ErrorCode::ExamInput, 'Причина должна содержать не более 500 символов.' );
		}
		$name = basename( str_replace( '\\', '/', $name ) );
		$name = trim( (string) preg_replace( '/[\x00-\x1F\x7F]/u', '', $name ) );
		if ( '' === $name || strlen( $name ) > 240 ) {
			throw new CodedException( ErrorCode::ExamInput, 'Недопустимое имя PDF-файла.' );
		}
		$attempt = $this->attempts->find( $attemptId );
		$participation = null !== $attempt?->examParticipationId ? $this->participations->find( $attempt->examParticipationId ) : null;
		if ( null === $participation || ! $this->staffAllowed( $actor, $participation, $attempt, false, $teacherView ) ) {
			throw new CodedException( ErrorCode::ExamAccess, 'Работа недоступна.' );
		}

		$result = $this->inTransactionWithRetry( function () use ( $actor, $participation, $attemptId, $version, $name, $content, $reason, $teacherView ): array {
			// Совпадает с порядком блокировок обезличивания: участник, затем участие.
			$person = $this->participants->findForUpdate( $participation->participantId );
			$locked = $this->participations->findForUpdate( $participation->id );
			$current = $this->attempts->find( $attemptId );
			if ( null === $person || null !== $person->anonymizedAt || null === $locked || $locked->currentAttemptId !== $attemptId
				|| null === $current || $current->examParticipationId !== $locked->id || ! $this->staffAllowed( $actor, $locked, $current, true, $teacherView )
				|| ! in_array( $current->status, array( AttemptStatus::Submitted, AttemptStatus::Graded ), true )
				|| empty( $this->hybrid->snapshot( $current )['requires_pdf'] ) ) {
				throw new CodedException( ErrorCode::ExamState, 'Скан доступен только для сданной гибридной работы.' );
			}
			if ( $current->isApproved() && ( $teacherView || ! $this->guard->isExamAdministrator( $actor ) ) ) {
				throw new CodedException( ErrorCode::ExamAccess, 'Утверждённая работа доступна только для чтения.' );
			}
			if ( $current->isApproved() && '' === trim( $reason ) ) {
				throw new CodedException( ErrorCode::ExamInput, 'Укажите причину замены скана утверждённой работы.' );
			}
			if ( ! $this->attempts->bumpResultVersion( $attemptId, $version ) ) {
				throw new CodedException( ErrorCode::ExamStale, 'Работу уже изменил другой проверяющий. Обновите страницу.' );
			}
			$old = $this->scans->metadata( $attemptId );
			$scan = new ExamScanDTO( $attemptId, bin2hex( random_bytes( 16 ) ), $name, strlen( $content ) );
			if ( ! $this->scans->replace( $scan, $content ) ) {
				throw new CodedException( ErrorCode::ExamState, 'Не удалось сохранить PDF. Прежний файл и оценки сохранены.' );
			}
			return array( 'scan' => $scan, 'old_id' => $old?->id );
		} );

		ExamLogAction::AttemptScanUploaded->record( array(
			'event_id' => $participation->eventId, 'participation_id' => $participation->id, 'attempt_id' => $attemptId,
			'actor' => $actor, 'context' => array( 'old_file_id' => $result['old_id'], 'new_file_id' => $result['scan']->id, 'reason' => trim( $reason ) ),
		) );
		return array( 'scan' => $result['scan']->view(), 'result_version' => $version + 1 );
	}

	private function staffAllowed( int $actor, ExamParticipationDTO $participation, AttemptDTO $attempt, bool $lock = false, bool $teacherView = false ): bool {
		$event = $this->events->find( $participation->eventId );
		return null !== $event && $this->guard->canConductAttempt( $actor, $attempt, $participation, $event, $lock, $teacherView );
	}

	public function forStaff( int $actor, int $attemptId, string $fileId, bool $teacherView = false ): ?array {
		$attempt = $this->attempts->find( $attemptId );
		$participation = null !== $attempt?->examParticipationId ? $this->participations->find( $attempt->examParticipationId ) : null;
		return null !== $participation && $this->staffAllowed( $actor, $participation, $attempt, false, $teacherView ) && $participation->currentAttemptId === $attemptId
			&& $this->availableParticipant( $participation ) ? $this->scans->read( $attemptId, $fileId ) : null;
	}

	/** Person ID должен быть разрешён ProfileContext вызывающего коллбека. */
	public function forLearner( int $personId, int $eventId, string $fileId ): ?array {
		$participation = $this->participations->findByEventAndPerson( $eventId, $personId );
		return null !== $participation && ExamAudience::Student->value === $participation->audience ? $this->published( $participation, $fileId ) : null;
	}

	/** ID участия получен из действующей гостевой сессии, после проверки раскрытия. */
	public function forGuest( int $participationId, string $fileId ): ?array {
		$participation = $this->participations->find( $participationId );
		return null !== $participation && ExamAudience::Guest->value === $participation->audience ? $this->published( $participation, $fileId ) : null;
	}

	/** Номер строки разрешается заново внутри открытого отчёта. Старый ID файла не выдаёт новую работу. */
	public function forReport( ExamReportDTO $report, int $row, string $fileId ): ?array {
		if ( $row < 1 || ! $this->reports->isOpen( $report ) ) {
			return null;
		}
		$id = $this->members->listParticipationIds( $report->id )[ $row - 1 ] ?? null;
		$participation = null !== $id ? $this->participations->find( $id ) : null;
		if ( null === $participation || null !== $this->reports->canInclude( $participation, $report->eventId ) ) {
			return null;
		}
		return $this->published( $participation, $fileId );
	}

	private function published( ExamParticipationDTO $participation, string $fileId ): ?array {
		$attempt = null !== $participation->currentAttemptId ? $this->attempts->find( $participation->currentAttemptId ) : null;
		if ( null === $attempt || $attempt->examParticipationId !== $participation->id || ! $attempt->isApproved()
			|| empty( $this->hybrid->snapshot( $attempt )['requires_pdf'] )
			|| ! $this->availableParticipant( $participation ) || null !== $this->states->readinessReason( $attempt ) ) {
			return null;
		}
		return $this->scans->read( $attempt->id, $fileId );
	}

	private function availableParticipant( ExamParticipationDTO $participation ): bool {
		$participant = $this->participants->find( $participation->participantId );
		return null !== $participant && null === $participant->anonymizedAt;
	}
}
