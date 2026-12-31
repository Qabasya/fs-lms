<?php

declare( strict_types=1 );

namespace Inc\Services\Enrollment;

use Inc\Repositories\WPDBRepositories\StudentProgressLock;
use Inc\Contracts\ClockInterface;
use Inc\DTO\Enrollment\StudentRecordInputDTO;
use Inc\Enums\Course\LessonStatus;
use Inc\Enums\Course\LessonVisibility;
use Inc\Enums\Enrollment\EnrollmentStatus;
use Inc\Managers\Course\LessonManager;
use Inc\Repositories\WPDBRepositories\GroupLessonRepository;
use Inc\Repositories\WPDBRepositories\GroupsRepository;
use Inc\Repositories\WPDBRepositories\StudentRecordRepository;
use Inc\Repositories\WPDBRepositories\TransferProgressRepository;
use Inc\Services\Course\EffectiveWorksResolver;
use Inc\Services\Course\LessonVisibilityService;
use Inc\Shared\Traits\TransactionRunner;
use Inc\Enums\Log\AuditAction;
use Inc\Enums\Log\AuditTargetType;
use Inc\Services\Log\EnrollmentAuditLogWriter;
use DomainException;
use RuntimeException;

class StudentTransferService {
	use TransactionRunner;

	public function __construct(
		private readonly StudentRecordRepository $records,
		private readonly GroupsRepository $groups,
		private readonly GroupLessonRepository $program,
		private readonly LessonManager $lessons,
		private readonly EffectiveWorksResolver $works,
		private readonly LessonVisibilityService $visibility,
		private readonly TransferProgressRepository $progress,
		private readonly ClockInterface $clock,
		private readonly EnrollmentAuditLogWriter $audit,
		private readonly StudentProgressLock $studentLock = new StudentProgressLock(),
	) {}

	public function transfer( int $person, int $recordId, int $destinationId, int $actor ): int {
		return $this->studentLock->run( $person, fn(): int =>
			$this->transferLocked( $person, $recordId, $destinationId, $actor )
		);
	}

	private function transferLocked( int $person, int $recordId, int $destinationId, int $actor ): int {
		return $this->inTransaction( function () use ( $person, $recordId, $destinationId, $actor ): int {
			$this->groups->lockForUpdate( $destinationId );
			$record = $this->records->findForUpdate( $recordId );
			if ( ! $record || $record->studentPersonId !== $person || ! $record->isActive() || $record->isTrial ) {
				throw new DomainException( 'Выберите действующее зачисление ученика.' );
			}
			$source = $this->groups->findById( $record->groupId );
			$destination = $this->groups->findById( $destinationId );
			foreach ( array( $source, $destination ) as $group ) {
				if ( ! $group || $group->deleted_at || $group->self_paced_course_id ) {
					throw new DomainException( 'Для перевода нужны две действующие учебные группы.' );
				}
			}
			if ( empty( $source->is_shared ) !== empty( $destination->is_shared ) ) {
				throw new DomainException( 'Перевод между основным обучением и общим курсом недоступен. Добавьте ученика в общий курс отдельно.' );
			}
			if ( $record->groupId === $destinationId || $source->subject_key !== $destination->subject_key ) {
				throw new DomainException( 'Выберите другую группу по этому предмету.' );
			}
			if ( $this->records->existsActive( $person, $destinationId ) ) {
				throw new DomainException( 'Ученик уже зачислен в выбранную группу.' );
			}
			$now = $this->clock->now( 'mysql', true );
			$newId = $this->records->create( new StudentRecordInputDTO(
				studentPersonId: $person, parentPersonId: $record->parentPersonId, groupId: $destinationId,
				status: EnrollmentStatus::Active->value, enrolledAt: $now, createdAt: $now, updatedAt: $now,
				snapshotLastName: $record->snapshotLastName, snapshotFirstName: $record->snapshotFirstName,
				snapshotMiddleName: $record->snapshotMiddleName, snapshotSchool: $record->snapshotSchool,
				snapshotGrade: $record->snapshotGrade, contractNo: $record->contractNo, contractDate: $record->contractDate,
				orderNo: $record->orderNo, orderDate: $record->orderDate, enrolledByUserId: $actor,
			) );
			if ( ! $newId || ! $this->records->update( $recordId, array(
				'status' => EnrollmentStatus::Transferred->value, 'expelled_at' => $now,
				'expelled_by_user_id' => $actor, 'expel_reason' => 'Перевод в группу ' . $destination->name,
			) ) ) {
				throw new RuntimeException( 'Не удалось сохранить перевод.' );
			}
			$this->moveProgress( $person, $record->groupId, $destinationId );
			$this->audit->record( AuditAction::StudentTransferred, AuditTargetType::StudentRecord, $person, array(
				'student_record_id' => $newId, 'group_id' => $destinationId,
				'previous_record_id' => $recordId, 'previous_group_id' => $record->groupId,
			) );
			return $newId;
		} );
	}

	private function moveProgress( int $person, int $from, int $to ): void {
		$workLessons = array();
		$assessments = array();
		foreach ( $this->program->listByGroup( $to, true ) as $row ) {
			if ( ( $row->kind->isIndividual() && $row->studentPersonId !== $person )
				|| LessonStatus::fromValueOrDefault( $row->status )->freesSlot() ) {
				continue;
			}
			// Prefer the first available occurrence; future-only assignments unlock as usual.
			$priority = array( LessonVisibility::Hidden->value === $this->visibility->effectiveVisibility( $row ),
				$row->openedAt ?? $row->scheduledAt ?? '', $row->position, $row->id );
			foreach ( $this->works->ids( $row ) as $id ) {
				$key = $row->progressId();
				$workLessons[ $id ][ $key ] = min( $priority, $workLessons[ $id ][ $key ] ?? $priority );
			}
			$lesson = $row->lessonId ? $this->lessons->get( $row->lessonId ) : null;
			foreach ( $lesson?->assessmentIds() ?? array() as $id ) {
				$assessments[ $id ][ $row->id ] = $priority;
			}
		}
		$occupied = $this->progress->workLessons( $person, $to );
		foreach ( $this->progress->workLessons( $person, $from ) as $work => $sources ) {
			if ( empty( $workLessons[ $work ] ) ) {
				continue;
			}
			$targets = array_diff_key( $workLessons[ $work ], $occupied[ $work ] ?? array() );
			asort( $targets );
			if ( count( $targets ) < count( $sources ) ) {
				throw new DomainException( "Для работы №{$work} недостаточно отдельных занятий для сохранения независимых сдач. Перевод отменён." );
			}
			$ids = array_keys( $targets );
			foreach ( array_keys( $sources ) as $index => $source ) {
				$this->progress->moveWork( $person, $work, $source, $ids[ $index ] );
			}
		}
		foreach ( $assessments as $id => $targets ) {
			asort( $targets );
			$this->progress->moveAssessment( $person, $id, $from, $to, array_key_first( $targets ) );
		}
	}
}
