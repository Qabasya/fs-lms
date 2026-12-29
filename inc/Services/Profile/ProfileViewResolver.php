<?php

declare( strict_types=1 );

namespace Inc\Services\Profile;

use Inc\Contracts\ProfileViewInterface;
use Inc\DTO\Profile\ProfileContext;
use Inc\Enums\Access\UserRole;
use Inc\Enums\Wp\AjaxHook;
use Inc\Enums\Wp\Nonce;
use Inc\Enums\Wp\PageRoutes;
use Inc\Repositories\OptionsRepositories\SubjectRepository;
use Inc\Repositories\WPDBRepositories\GroupsRepository;
use Inc\Repositories\WPDBRepositories\PersonRepository;
use Inc\Repositories\WPDBRepositories\StudentRecordRepository;
use Inc\Services\Course\LiveLessonService;
use Inc\Services\Profile\Learner\LearnerRankingSection;
use Inc\Services\Shared\AvatarService;

/**
 * Class ProfileViewResolver
 *
 * Резолвер личного кабинета: по вошедшему пользователю строит {@see ProfileContext},
 * выбирает витрину ({@see ProfileViewInterface}) и собирает JS-конфиг `window.fsProfile`,
 * которым SPA рендерит сайдбар, экраны и режим доступа.
 *
 * Маппинг роль → витрина:
 *  - FSTeacher              → TeacherProfileView
 *  - FSStudent / FSParent   → LearnerProfileView
 *  - FSOffice / FSMethodist → TeacherProfileView (методисту — только КТП)
 *
 * @package Inc\Services\Profile
 */
class ProfileViewResolver {

	public function __construct(
		private readonly PersonRepository        $persons,
		private readonly StudentRecordRepository $records,
		private readonly GroupsRepository        $groups,
		// Витрины инжектятся конкретными типами намеренно: резолвер — точка
		// СБОРКИ, он обязан различать реализации, чтобы выбрать нужную по роли
		// (два аргумента одного интерфейса автовайринг не различил бы).
		// Контракт соблюдён на выходе: viewFor() возвращает ProfileViewInterface.
		private readonly TeacherProfileView      $teacherView,
		private readonly LearnerProfileView      $learnerView,
		private readonly SubjectRepository       $subjects,
		private readonly LiveLessonService       $live,
		private readonly AvatarService           $avatars,
		private readonly HomeLayoutService       $layouts,
		private readonly RankingAccessService    $rankingAccess,
		private readonly LearnerRankingSection   $rankingSection,
		private readonly ProfileNavigation       $navigation,
	) {}


	/**
	 * Собирает контекст кабинета для WP-пользователя.
	 */
	public function context( int $wpUserId ): ProfileContext {
		$user  = get_userdata( $wpUserId );
		$slugs = $user ? (array) $user->roles : array();
		// Дуал-роль сохраняет полноценную витрину; чистый методист получает только КТП.
		$role = UserRole::primaryViewRole( $slugs ) ?? UserRole::primaryForCabinet( $slugs );

		$person   = $this->persons->findByWpUserId( $wpUserId );
		$personId = $person?->id;

		$readOnly        = ( UserRole::FSParent === $role );
		$subjectPersonId = $personId;
		$children        = array();

		// Родитель: данные ребёнка + переключатель детей + только чтение.
		if ( UserRole::FSParent === $role && null !== $personId ) {
			foreach ( $this->records->findActiveByParent( $personId ) as $rec ) {
				$children[] = array(
					'personId' => $rec->studentPersonId,
					'name'     => trim( $rec->snapshotLastName . ' ' . $rec->snapshotFirstName ),
				);
			}
			$subjectPersonId = $children[0]['personId'] ?? null;
		}

		return new ProfileContext( $wpUserId, $personId, $role, $subjectPersonId, $readOnly, $children, $person );
	}

	/**
	 * Возвращает витрину для роли, либо null для ролей без фронт-кабинета.
	 */
	public function viewFor( UserRole $role ): ?ProfileViewInterface {
		// FSOffice использует ту же витрину с группами, но видит ВСЕ группы (см. jsConfig).
		if ( in_array( $role, array( UserRole::FSTeacher, UserRole::FSOffice, UserRole::FSMethodist ), true ) ) {
			return $this->teacherView;
		}
		if ( in_array( $role, array( UserRole::FSStudent, UserRole::FSParent ), true ) ) {
			return $this->learnerView;
		}
		return null;
	}

	public function canEnter( int $wpUserId ): bool {
		return $this->navigation->canManage( $wpUserId ) || null !== $this->viewFor( $this->context( $wpUserId )->role );
	}

	/**
	 * Собирает `window.fsProfile` для локализации в Enqueue.
	 *
	 * @return array<string, mixed>
	 */
	public function jsConfig( int $wpUserId ): array {
		$ctx = $this->context( $wpUserId );
		if ( ! in_array( $ctx->role, array( UserRole::FSOffice, UserRole::FSTeacher ), true ) && in_array( 'administrator', get_userdata( $wpUserId )->roles ?? array(), true ) ) {
			$ctx = new ProfileContext( $ctx->wpUserId, $ctx->personId, UserRole::FSOffice, $ctx->personId, false, array(), $ctx->person );
		}
		$config = $this->baseConfig( $wpUserId, $ctx );
		$config['profileUrl'] = PageRoutes::UserProfile->url();
		$config['zones'] = $this->navigation->zones( $wpUserId, $config['screens'], array_merge( $config['nav'], $config['examNav'] ?? array() ) );
		if ( isset( $config['zones']['learn'] ) && in_array( 'dashboard', $config['zones']['learn']['screens'], true ) ) {
			$config['zones']['learn']['teaching'] = $this->teacherView->teachingGroups( $ctx );
		}
		if ( isset( $config['zones']['methodist'] ) ) {
			$config['zones']['methodist'] += $this->teacherView->builderConfig( $ctx );
			$config['zones']['methodist']['planning'] = $this->teacherView->planningConfig( $ctx );
		}

		// Колокольчик уведомлений — общий для всех ролей кабинета (не только препода/ученика).
		$config['notifications'] = array(
			'nonce'   => Nonce::Notifications->create(),
			'actions' => array(
				'list'        => AjaxHook::GetNotifications->jsAction(),
				'count'       => AjaxHook::GetNotificationsCount->jsAction(),
				'markRead'    => AjaxHook::MarkNotificationRead->jsAction(),
				'markAllRead' => AjaxHook::MarkAllNotificationsRead->jsAction(),
			),
		);

		// Учащийся/родитель (Эпик 7): один endpoint профиля (read-only).
		if ( in_array( $ctx->role, array( UserRole::FSStudent, UserRole::FSParent ), true ) ) {
			$config['learner'] = array(
				'nonce'   => Nonce::LearnerProfile->create(),
				'actions' => array(
					'getProfile'     => AjaxHook::GetLearnerProfile->jsAction(),
					'startCourse' => AjaxHook::StartSelfPacedCourse->jsAction(),
					'saveHomeLayout' => AjaxHook::SaveHomeLayout->jsAction(),
				),
			);

			// Лента «Активность» преподавателя: открытие экранов кабинета.
			$config['learner']['activity'] = array(
				'nonce'   => Nonce::LearnerActivity->create(),
				'actions' => array( 'log' => AjaxHook::LogLearnerActivity->jsAction() ),
			);

			// Экзамены (Этап 5): действия регистрации только для ученика
			$config['exams'] = array(
				'nonce'   => Nonce::ExamLearner->create(),
				'actions' => array(
					'getExams'  => AjaxHook::GetLearnerExams->jsAction(),
					'getReview' => AjaxHook::GetExamReview->jsAction(),
				),
			);

			if ( UserRole::FSStudent === $ctx->role ) {
				$config['exams']['actions'] = array_merge(
					$config['exams']['actions'],
					array(
						'register' => AjaxHook::RegisterForExam->jsAction(),
						'change'   => AjaxHook::ChangeExamRegistration->jsAction(),
						'cancel'   => AjaxHook::CancelExamRegistration->jsAction(),
					)
				);

				// Экран «Рейтинг» (только ученику): направления — предметы его активных
				// групп, сервер повторно проверяет каждый запрос (RankingCallbacks).
				if ( null !== $ctx->personId ) {
					$config['ranking'] = array(
						'nonce'    => Nonce::LearnerProfile->create(),
						'actions'  => array( 'getRanking' => AjaxHook::GetSubjectRanking->jsAction() ),
						'subjects' => $this->rankingAccess->learnerSubjectsFor( $ctx->personId ),
						'periods'  => $this->rankingSection->periodsFor( (string) current_time( 'mysql' ) ),
					);
				}
			}
		}

		if ( UserRole::FSMethodist !== $ctx->role && null !== $this->viewFor( $ctx->role ) ) {
			$config['homeLayout'] = array(
				'nonce'   => Nonce::LearnerProfile->create(),
				'layout'  => $this->layouts->get( $wpUserId, $ctx->role, array_column( array_merge( $config['nav'] ?? array(), $config['examNav'] ?? array() ), 'key' ) ),
				'actions' => array( 'saveHomeLayout' => AjaxHook::SaveHomeLayout->jsAction() ),
			);
		}

		// Баннер «Занятие уже идёт» в шапке — только ученику: окна его занятий на ближайшие сутки.
		if ( UserRole::FSStudent === $ctx->role && null !== $ctx->personId ) {
			$config['live'] = $this->live->windowsForStudent( $ctx->personId );

			// Плашка «Временный доступ» в шапке: у ученика есть запись временного доступа (родитель ещё не заполнил анкету).
			$config['trial'] = array( 'active' => array() !== $this->records->findTrialByStudent( $ctx->personId ) );
		}

		return $config;
	}

	/**
	 * Общая часть конфига: роль, пользователь, витрина (nav/screens), URL-ы.
	 *
	 * @return array<string, mixed>
	 */
	private function baseConfig( int $wpUserId, ProfileContext $ctx ): array {
		$view  = $this->viewFor( $ctx->role );
		$built = $view ? $view->build( $ctx ) : array( 'nav' => array(), 'screens' => array() );
		$roles = get_userdata( $wpUserId )->roles ?? array();
		if ( UserRole::FSOffice !== $ctx->role && $this->navigation->canManage( $wpUserId ) && ( UserRole::FSTeacher === $ctx->role || in_array( 'administrator', $roles, true ) ) ) {
			$office = new ProfileContext( $ctx->wpUserId, $ctx->personId, UserRole::FSOffice, $ctx->subjectPersonId, $ctx->readOnly, $ctx->children, $ctx->person );
			$built = $this->teacherView->build( $office );
		}


		if ( UserRole::FSStudent === $ctx->role && ( null === $ctx->personId || array() === $this->rankingAccess->learnerSubjectsFor( $ctx->personId ) ) ) {
			$built['nav'] = array_values( array_filter( $built['nav'], static fn( array $item ): bool => 'student-ranking' !== $item['key'] ) );
			$built['screens'] = array_values( array_filter( $built['screens'], static fn( string $screen ): bool => 'student-ranking' !== $screen ) );
		}

		$user = get_userdata( $wpUserId );
		$name = $user ? ( $user->display_name ?: $user->user_login ) : '';

		// Витрина отдаёт не только nav/screens, но и блоки конфига своих экранов
		// (`groups`, `dashboard`, `journal`, …) — резолвер про их устройство не
		// знает и переносит как есть; выдёргивать два ключа нельзя, иначе экраны
		// остаются без nonce и адресов AJAX.
		return array_merge(
			$built,
			array(
				'role'            => $ctx->role->value,
				'readOnly'        => $ctx->readOnly,
				'user'            => array(
					'id'            => $wpUserId,
					'name'          => $name,
					'initials'      => $this->initials( $name ),
					// Приветствие главной: имя/отчество смотрящего и его день рождения (по времени сайта).
					'firstName'     => $ctx->person?->firstName ?? '',
					'middleName'    => $ctx->person?->middleName ?? '',
					'birthdayToday' => null !== $ctx->person && null !== $ctx->person->birthDate && '' !== $ctx->person->birthDate
						&& substr( $ctx->person->birthDate, 5 ) === substr( (string) current_time( 'Y-m-d' ), 5 ),
				),
				'subjectPersonId' => $ctx->subjectPersonId,
				// Аватары предметов и групп (Настройки → Аватары): {subject: {key: url}, group: {id: url}}.
				'avatars'         => $this->avatars->urlMap(),
				'subjectColors'   => array_filter( array_column( $this->subjects->readAll(), 'color', 'key' ) ),
				'children'        => $ctx->children,
				'nav'             => $built['nav'] ?? array(),
				'screens'         => $built['screens'] ?? array(),
				'ajax'            => array( 'url' => admin_url( 'admin-ajax.php' ) ),
				'homeUrl'         => home_url( '/' ),
				'logoutUrl'       => wp_logout_url( home_url( '/' ) ),
			)
		);
	}



	private function initials( string $name ): string {
		$parts = array_filter( explode( ' ', $name ) );
		$ini   = '';
		foreach ( $parts as $p ) {
			$ini .= mb_strtoupper( mb_substr( $p, 0, 1 ) );
		}
		return mb_substr( $ini, 0, 2 );
	}
}
