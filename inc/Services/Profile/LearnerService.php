<?php

declare( strict_types=1 );

namespace Inc\Services\Profile;

use Inc\DTO\Profile\LearnerDashboardDTO;
use Inc\Services\Exam\ExamFormatRegistry;
use Inc\Services\Profile\Learner\ExamCountdownSection;
use Inc\Services\Profile\Learner\LearnerContextBuilder;
use Inc\Services\Profile\Learner\LearnerCoursesSection;
use Inc\Services\Profile\Learner\LearnerHighlightsSection;
use Inc\Services\Profile\Learner\LearnerPerformanceSection;
use Inc\Services\Profile\Learner\LearnerScheduleSection;
use Inc\Services\Profile\Learner\LearnerRankingSection;
use Inc\Services\Exam\LearnerExamsService;

/**
 * Read-модель профиля учащегося (Эпик 7). Собирает по одному `student_person_id`
 * (ученик — свой, родитель — ребёнка): группы, расписание/дедлайны, дневник
 * (сырые баллы, D4) и посещаемость (бинарно + %). Только чтение.
 *
 * После распила Т14.3 — тонкий фасад над четырьмя секциями
 * (Services/Profile/Learner/): контекст, расписание, успеваемость, курсы.
 * Внешний контракт (`build()` → LearnerDashboardDTO) не менялся.
 *
 * @package Inc\Services\Profile
 */
class LearnerService {

	public function __construct(
		private readonly LearnerContextBuilder $contextBuilder,
		private readonly LearnerScheduleSection $schedule,
		private readonly LearnerPerformanceSection $performance,
		private readonly LearnerCoursesSection $coursesSection,
		private readonly LearnerExamsService $examsService,
		private readonly ExamCountdownSection $examCountdown,
		private readonly LearnerHighlightsSection $highlights,
		private readonly LearnerRankingSection $ranking,
		private readonly ExamFormatRegistry $examFormats = new ExamFormatRegistry(),
	) {}

	/**
	 * Собирает кабинет ученика: группы, расписание, дедлайны, оценки, посещаемость.
	 *
	 * Контекст (группы + занятия + сырые строки программы) читается один раз и
	 * переиспользуется всеми секциями — см. {@see \Inc\DTO\Profile\LearnerContextDTO}.
	 *
	 * @param int $personId Физлицо ученика
	 */
	public function build( int $personId, bool $canStartCourses = false ): LearnerDashboardDTO {
		$ctx = $this->contextBuilder->build( $personId );

		// №2 (D17.2): открытые группы существуют только как курсы в «Мои курсы» —
		// как ГРУППЫ в блоке приветствия/статистике ученика их не показываем
		// (видны лишь в админке). Полный список групп нужен курсам и оценкам.
		$visibleGroups = array_values(
			array_filter(
				$ctx->groups,
				static fn( $g ) => empty( $g['is_shared'] ) && empty( $g['self_paced_course_id'] ) && 'open' !== ( $g['access_mode'] ?? 'scheduled' )
			)
		);

		$mainGroups = array_filter( $ctx->groups, static fn( $g ) => empty( $g['is_shared'] ) && empty( $g['self_paced_course_id'] ) );
		$submissionFacts = $this->schedule->submissionFacts( $ctx, $personId );
		$grades = $this->performance->grades( $ctx, $personId, $submissionFacts );

		// События экзаменов сливаются с занятиями и сортируются по дате и времени до обрезки до 6.
		$upcomingEvents = array_merge( $this->schedule->upcoming( $ctx ), $this->examsService->upcomingEvents( $personId ) );
		usort(
			$upcomingEvents,
			static fn ( array $a, array $b ): int => strcmp( ( $a['date'] ?? '' ) . ' ' . ( $a['start'] ?? '' ), ( $b['date'] ?? '' ) . ' ' . ( $b['start'] ?? '' ) )
		);

		$upcoming = array_slice( $upcomingEvents, 0, 6 );
		$lessons = array_values( array_filter( $ctx->allLessons, static fn( array $lesson ): bool => empty( $ctx->groups[ $lesson['group_id'] ?? 0 ]['self_paced_course_id'] ) ) );
		$scheduleItems = array_merge(
			array_filter( $lessons, static fn( array $lesson ): bool => ! empty( $lesson['scheduled_at'] ) ),
			array_filter( $upcoming, static fn( array $event ): bool => 'exam' === ( $event['kind'] ?? '' ) )
		);
		$today = substr( $ctx->now, 0, 10 );
		$todayCount = count( array_filter( $scheduleItems, static fn( array $item ): bool => ( $item['date'] ?? '' ) === $today ) );

		$deadlines  = $this->schedule->deadlines( $ctx, $personId, $submissionFacts );
		$workOverview = $this->schedule->workOverview( $ctx, $personId, max( 4, 3 + $todayCount ), $submissionFacts );
		$attendance = $this->performance->attendance( $ctx, $personId, $grades );

		return new LearnerDashboardDTO(
			examLock:   $this->coursesSection->examLock( $personId ),
			groups:     $visibleGroups,
			courses:    $this->coursesSection->buildCourses( $ctx->groups, $ctx->rawRows, $ctx->lessonMap, $ctx->roomNames, $personId, $canStartCourses ),
			upcoming:   $upcoming,
			deadlines:  array_slice( $deadlines, 0, 6 ),
			recent:     array_slice( $this->performance->recentGrades( $grades ), 0, 5 ),
			lessons:    $lessons,
			grades:     $grades,
			attendance: $attendance,
			examCountdown: $this->examCountdown->forGroups( $mainGroups, $ctx->now ),
			highlights: $this->highlightsFor( $personId, $attendance, $deadlines ),
			rankings: $this->ranking->forGroups( $personId, $mainGroups, $ctx->now ),
			toFix: $this->highlights->toFix( $deadlines ),
			homeSubjects: $this->homeSubjects( $mainGroups ),
			homework: $workOverview['homework'],
			works: $workOverview['works'],
		);
	}

	/**
	 * Предметы всех групп, включая открытые, без повторов.
	 *
	 * @return list<array{key: string, name: string, exam: bool}>
	 */
	private function homeSubjects( array $groups ): array {
		$subjects = array();
		foreach ( $groups as $group ) {
			$key = (string) ( $group['subject_key'] ?? '' );
			if ( '' !== $key && ! isset( $subjects[ $key ] ) ) {
				$subjects[ $key ] = array(
					'key'  => $key,
					'name' => (string) ( $group['subject'] ?? $key ),
					'exam' => $this->examFormats->supportsSubject( $key ),
				);
			}
		}
		return array_values( $subjects );
	}

	/**
	 * Дополнительные плитки главной — пилот: только смотрящему из списка тестовых логинов, у остальных `null`.
	 *
	 * @param array{rows: array} $attendance Посещаемость
	 * @param array<int, array>  $deadlines  Дедлайны целиком (до обрезки)
	 *
	 * @return array{streak: int, to_fix: int, last_result: array{value: string, note: string}|null}|null
	 */
	private function highlightsFor( int $personId, array $attendance, array $deadlines ): ?array {
		$viewer = get_userdata( get_current_user_id() );
		if ( ! $this->highlights->enabledFor( $viewer ? (string) $viewer->user_login : '' ) ) {
			return null;
		}

		$lastExam = $this->examsService->latestApprovedResultCard( $personId );
		return array(
			'streak'      => $this->highlights->streak( $attendance['rows'] ),
			'to_fix'      => $this->highlights->toFix( $deadlines ),
			'last_result' => $this->highlights->lastResult( null === $lastExam ? array() : array( $lastExam ) ),
		);
	}
}
