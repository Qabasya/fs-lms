<?php

declare( strict_types=1 );

namespace Inc\Services\Profile\Learner;

use Inc\DTO\Course\GroupLessonDTO;
use Inc\Enums\Course\AccessMode;
use Inc\Enums\Course\LessonKind;
use Inc\Managers\Assessment\AssessmentManager;
use Inc\Managers\Course\CourseManager;
use Inc\Managers\Course\LessonManager;
use Inc\Services\Assessment\ExamLockService;
use Inc\Services\Course\LessonProgressService;

/**
 * Class LearnerCoursesSection
 *
 * Занятия ученика по датам, открытые курсы и блокировка на время экзамена.
 *
 * Выделена из LearnerService (Т14.3).
 *
 * @package Inc\Services\Profile\Learner
 */
class LearnerCoursesSection {

	public function __construct(
		private readonly CourseManager         $courses,
		private readonly LessonManager         $lessons,
		private readonly LessonProgressService $progress,
		private readonly ExamLockService       $examLock,
		private readonly LearnerContextBuilder $contextBuilder,
		private readonly AssessmentManager     $assessments,
		private readonly SelfPacedCourseCatalog $catalog,
		private readonly \Inc\Services\Enrollment\SelfPacedAccessPolicy $selfPacedAccess,
	) {}

	/**
	 * Активная контрольная блокирует ВЕСЬ контент (ExamLockService).
	 *
	 * Отдаём явно, чтобы кабинет писал «Недоступно, пока идёт контрольная» + ссылку
	 * на неё, а не вводящее в заблуждение «курс стартует / откроется по дате».
	 *
	 * @param int $personId Физлицо ученика
	 *
	 * Для официальной попытки экзамена ссылка ведёт на станцию по записи (`?exam_reg=`) — по пути курса она открылась бы 404.
	 *
	 * @return array{title: string, url: string, is_exam: bool}|null
	 */
	public function examLock( int $personId ): ?array {
		$lockAttempt = $this->examLock->getActiveLockingAttempt( $personId );

		if ( null === $lockAttempt ) {
			return null;
		}

		return array(
			'title'   => get_the_title( $lockAttempt->assessmentId ) ?: 'Экзамен',
			'url'     => null !== $lockAttempt->examRegistrationId
				? $this->assessments->examStationUrl( $lockAttempt->assessmentId, $lockAttempt->examRegistrationId )
				: (string) get_permalink( $lockAttempt->assessmentId ),
			'is_exam' => $lockAttempt->isExam(),
		);
	}

	/**
	 * У групп по расписанию список строится по встречам, у открытых курсов — по модулям.
	 *
	 * @param array<int, array<string,mixed>> $groups
	 * @param array<int, GroupLessonDTO>      $rawRows   glid → строка
	 * @param array<int, array<string,mixed>> $lessonMap glid → item занятия
	 * @param array<int, string>              $roomNames id → имя кабинета
	 * @return array<int, array<string, mixed>>
	 */
	public function buildCourses( array $groups, array $rawRows, array $lessonMap, array $roomNames, int $personId, bool $canStart = false ): array {
		$scheduled = array();
		$byLesson  = array();
		$dated     = array();
		foreach ( $rawRows as $glid => $row ) {
			$group = $groups[ $row->groupId ] ?? null;
			if ( null === $group ) {
				continue;
			}
			if ( ! $this->isOpenCourse( $group ) ) {
				$item = $lessonMap[ $glid ] ?? null;
				if ( $row->lessonId && $row->isScheduledFor( $personId ) && ! empty( $item['accessible'] ) && ! empty( $item['player_url'] ) ) {
					$scheduled[ $row->groupId ][] = $item;
				}
				continue;
			}

			// В открытом курсе урок из пула не должен затереть уже выданный.
			if ( $row->kind->isIndividual() || null === $row->lessonId || 0 === (int) $row->lessonId ) {
				continue;
			}
			$isDated = null !== $row->scheduledAt;
			if ( ! $isDated && ! empty( $dated[ $row->groupId ][ (int) $row->lessonId ] ) ) {
				continue;
			}
			$dated[ $row->groupId ][ (int) $row->lessonId ]    = $isDated;
			$byLesson[ $row->groupId ][ (int) $row->lessonId ] = $lessonMap[ $glid ] ?? null;
		}

		$result = array();
		foreach ( $groups as $gid => $g ) {
			if ( ! $this->isOpenCourse( $g ) ) {
				$items = $scheduled[ $gid ] ?? array();
				usort( $items, static fn( array $a, array $b ): int =>
					( ! empty( $b['live'] ) <=> ! empty( $a['live'] ) ) ?: strcmp( $b['scheduled_at'], $a['scheduled_at'] )
				);
				$result[] = array(
					'id'          => $gid,
					'key'         => 'group:' . $gid,
					'group_id'    => $gid,
					'course_id'   => (int) $g['course_id'],
					'enrolled'    => true,
					'scheduled'   => true,
					'code'        => $g['name'],
					'title'       => $g['course_title'] ?? $this->contextBuilder->courseTitleForGroup( $g ),
					'subject'     => $g['subject'],
					'subject_key' => $g['subject_key'],
					'avatar'      => $this->courses->avatarUrl( (int) $g['course_id'] ),
					'lessons'     => array_map( static fn( array $item ): array => array(
						'title'      => $item['topic'] ?: 'Занятие',
						'date'       => $item['date'],
						'start'      => $item['start'] ?? '',
						'live'       => ! empty( $item['live'] ),
						'status'     => $item['status'],
						'player_url' => $item['player_url'],
					), $items ),
				);
				continue;
			}
			$course   = $g['course_id'] > 0 ? $this->courses->get( $g['course_id'] ) : null;
			$roomName = $g['room_id'] > 0 ? ( $roomNames[ $g['room_id'] ] ?? '' ) : '';
			$teacher  = $g['teacher_id'] > 0 ? ( get_userdata( $g['teacher_id'] )->display_name ?? '' ) : '';
			$map      = $byLesson[ $gid ] ?? array();

			$modules = array();
			$num     = 0;
			if ( null !== $course && ! empty( $course->modules ) ) {
				foreach ( $course->modules as $mi => $module ) {
					$modLessons = array();
					foreach ( $module->lessonIds as $lessonId ) {
						++$num;
						$modLessons[] = $this->courseLessonItem( $num, (int) $lessonId, $map[ (int) $lessonId ] ?? null, $roomName, (int) $mi );
					}
					$modules[] = array( 'name' => $module->title, 'lessons' => $modLessons );
				}
			}

			// Плоский список (курс без модулей): фактически запланированные занятия ученика.
			$flatLessons = array();
			if ( empty( $modules ) ) {
				$rows = array_values( array_filter(
					$lessonMap,
					static fn( $it ) => $it['group_id'] === $gid && LessonKind::Individual->value !== $it['kind']
				) );
				usort( $rows, static fn( $a, $b ) => strcmp( (string) $a['scheduled_at'], (string) $b['scheduled_at'] ) );
				foreach ( $rows as $i => $it ) {
					$flatLessons[] = array(
						'num'        => $i + 1,
						'title'      => '' !== (string) $it['topic'] ? $it['topic'] : 'Занятие ' . ( $i + 1 ),
						'date'       => $it['date'],
						'room'       => '' !== (string) $it['room'] ? $it['room'] : $roomName,
						'status'     => '' !== (string) $it['status'] ? $it['status'] : 'locked',
						'player_url' => $it['player_url'],
						'mod'        => null,
					);
				}
			}

			$all    = ! empty( $modules ) ? array_merge( ...array_column( $modules, 'lessons' ) ) : $flatLessons;
			$total  = count( $all );
			$passed = count( array_filter( $all, static fn( $l ) => 'done' === $l['status'] ) );

			$next  = null;
			$start = '';
			foreach ( $all as $l ) {
				if ( null === $next && 'available' === $l['status'] && '' !== (string) $l['player_url'] ) {
					$next = $l;
				}
				if ( '' !== (string) $l['date'] && ( '' === $start || $l['date'] < $start ) ) {
					$start = $l['date'];
				}
			}

			$result[] = array(
				'id'           => $gid,
				'key' => 'group:' . $gid,
				'group_id' => $gid,
				'course_id' => (int) $g['course_id'],
				'enrolled' => true,
				'can_start' => false,
				'access_paused' => false,
				'description' => $course && 'publish' === $course->status ? $this->catalog->description( $course ) : '',
				'code'         => $g['name'],
				'open'         => 'open' === ( $g['access_mode'] ?? 'scheduled' ), // Эпик 15: бейдж «свободное прохождение»
				'title'        => $this->contextBuilder->courseTitleForGroup( $g ),
				'subject'      => $g['subject'],
				'subject_key'  => $g['subject_key'], // ключ настроенного цвета предмета
				'avatar'       => $this->courses->avatarUrl( (int) ( $g['course_id'] ?? 0 ) ), // аватар курса группы
				'teacher'      => $teacher,
				'room'         => $roomName,
				'start'        => $start,
				'modules'      => ! empty( $modules ) ? $modules : null,
				'lessons'      => ! empty( $modules ) ? null : $flatLessons,
				'passed'       => $passed,
				'total'        => $total,
				'not_started'  => $total > 0 && 0 === $passed && null === $next,
				'continue_url' => $next['player_url'] ?? '',
				'continue_num' => $next['num'] ?? 0,
			);
		}

		// №1 (D17.1): recency-сортировка — курс с недавно открытым уроком первым
		// (MAX(lesson_progress.updated_at) по группе). Курсы без активности идут
		// после, сохраняя порядок зачисления (usort стабилен в PHP 8+). Пустой
		// timestamp сортируется ниже любого реального времени.
		$activity = $this->progress->latestActivityByStudent( $personId );
		usort( $result, static function ( array $a, array $b ) use ( $activity ): int {
			$ta = $activity[ (int) $a['id'] ] ?? '';
			$tb = $activity[ (int) $b['id'] ] ?? '';
			return strcmp( $tb, $ta );
		} );

		foreach ( $result as &$card ) {
			if ( ! empty( $groups[ $card['group_id'] ]['self_paced_course_id'] )
				&& ! $this->selfPacedAccess->canAccessGroup( $card['group_id'], $personId ) ) {
				$card['access_paused'] = true;
				$card['continue_url'] = '';
				$card['continue_num'] = 0;
				$card['not_started'] = false;
				foreach ( $card['modules'] ?? array() as $index => $module ) {
					foreach ( $module['lessons'] as $li => $lesson ) {
						$card['modules'][ $index ]['lessons'][ $li ]['player_url'] = '';
						$card['modules'][ $index ]['lessons'][ $li ]['status'] = 'locked';
					}
				}
				foreach ( $card['lessons'] ?? array() as $index => $lesson ) {
					$card['lessons'][ $index ]['player_url'] = '';
					$card['lessons'][ $index ]['status'] = 'locked';
				}
			}
		}
		unset( $card );
		return array_merge( $result, $this->catalog->offers( $personId, $groups, $canStart && null === $this->examLock( $personId ) ) );
	}

	/** @param array<string,mixed> $group */
	private function isOpenCourse( array $group ): bool {
		return AccessMode::Open->value === ( $group['access_mode'] ?? '' ) || ! empty( $group['self_paced_course_id'] );
	}

	/**
	 * Один урок курса для экрана «Мои уроки»: из запланированного занятия ученика,
	 * либо (если ещё не запланирован) закрытый по названию банк-урока.
	 *
	 * @param array<string,mixed>|null $item
	 * @return array<string, mixed>
	 */
	private function courseLessonItem( int $num, int $lessonId, ?array $item, string $roomName, int $modIdx ): array {
		if ( null !== $item ) {
			return array(
				'num'        => $num,
				'title'      => '' !== (string) $item['topic'] ? $item['topic'] : ( $this->lessons->get( $lessonId )?->topic ?? 'Урок ' . $num ),
				'date'       => $item['date'],
				'room'       => '' !== (string) $item['room'] ? $item['room'] : $roomName,
				'status'     => '' !== (string) $item['status'] ? $item['status'] : 'locked',
				'player_url' => $item['player_url'],
				'mod'        => $modIdx,
			);
		}

		return array(
			'num'        => $num,
			'title'      => $this->lessons->get( $lessonId )?->topic ?? 'Урок ' . $num,
			'date'       => '',
			'room'       => $roomName,
			'status'     => 'locked',
			'player_url' => '',
			'mod'        => $modIdx,
		);
	}
}
