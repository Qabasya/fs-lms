<?php

declare( strict_types=1 );

namespace Inc\Repositories\WPDBRepositories;

use Inc\Enums\Course\AttemptSource;
use Inc\Enums\Settings\TableName;
use RuntimeException;

class TransferProgressRepository {

	private readonly \wpdb $db;

	public function __construct( ?\wpdb $wpdb = null ) {
		$this->db = $wpdb ?? $GLOBALS['wpdb'];
	}

	/** Includes older submissions, checks without a submission and work attempts. */
	public function workLessons( int $person, int $group ): array {
		$result = array();
		foreach ( array( TableName::Submissions, TableName::WorkTaskChecks, TableName::TaskAttempts ) as $table ) {
			$isAttempt = TableName::TaskAttempts === $table;
			$rows = $this->db->get_results( $this->db->prepare(
				'SELECT DISTINCT f.group_lesson_id, f.%i AS ref FROM %i f JOIN %i l ON l.id = f.group_lesson_id
				 WHERE f.student_person_id = %d AND l.group_id = %d ORDER BY f.group_lesson_id',
				$isAttempt ? 'step_key' : 'work_id', $table->prefixed(), TableName::GroupLessons->prefixed(), $person, $group
			) );
			if ( ! is_array( $rows ) || '' !== $this->db->last_error ) {
				throw new RuntimeException( 'Не удалось прочитать результаты работ.' );
			}
			foreach ( $rows as $row ) {
				$id = $isAttempt ? AttemptSource::workIdFromStepKey( $row->ref ) : (int) $row->ref;
				if ( $id > 0 ) {
					$result[ $id ][ (int) $row->group_lesson_id ] = true;
				}
			}
		}
		return $result;
	}

	public function moveWork( int $person, int $work, int $from, int $to ): void {
		foreach ( array( TableName::Submissions, TableName::WorkTaskChecks, TableName::TaskAttempts ) as $table ) {
			$where = array( 'student_person_id' => $person, 'group_lesson_id' => $from );
			if ( TableName::TaskAttempts === $table ) {
				$where['step_key'] = AttemptSource::workStepKey( $work );
			} else {
				$where['work_id'] = $work;
			}
			if ( false === $this->db->update( $table->prefixed(), array( 'group_lesson_id' => $to ), $where ) ) {
				throw new RuntimeException( 'Не удалось перенести ответы ученика.' );
			}
		}
	}

	/** Standalone exam registrations belong to their event and follow the participant. */
	public function moveAssessment( int $person, int $assessment, int $fromGroup, int $toGroup, int $lesson ): void {
		$changed = $this->db->query( $this->db->prepare(
			'UPDATE %i a LEFT JOIN %i l ON l.id = a.group_lesson_id
			 SET a.group_id = %d, a.group_lesson_id = %d
			 WHERE a.student_person_id = %d AND a.assessment_id = %d
			 AND (l.group_id = %d OR (a.group_lesson_id IS NULL AND a.group_id = %d))
			 AND a.exam_participation_id IS NULL AND a.exam_registration_id IS NULL',
			TableName::AssessmentAttempts->prefixed(), TableName::GroupLessons->prefixed(),
			$toGroup, $lesson, $person, $assessment, $fromGroup, $fromGroup
		) );
		if ( false === $changed ) {
			throw new RuntimeException( 'Не удалось перенести попытки экзамена.' );
		}
	}
}
