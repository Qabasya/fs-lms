<?php

declare( strict_types=1 );

namespace Inc\Controllers\Course;

use Inc\Contracts\ServiceInterface;
use Inc\Core\BaseController;
use Inc\Enums\Wp\PageRoutes;
use Inc\Repositories\WPDBRepositories\GroupLessonRepository;
use Inc\Repositories\WPDBRepositories\GroupsRepository;
use Inc\Repositories\WPDBRepositories\PersonRepository;
use Inc\Services\Course\GroupAccessGuard;
use Inc\Services\Course\LessonPlayerService;
use Inc\Services\Course\PlayerModeSwitchService;
use Inc\Services\Log\StudentActivityLogger;
use Inc\Services\Shared\ThemeCompatService;
use Inc\Shared\Traits\Sanitizer;

/**
 * Class LessonPlayerController
 *
 * Пошаговый плеер урока (★, T1.5.12). Живёт на своём маршруте `/lesson/?gid=X&gl=Y`
 * (урок проходится в контексте программы группы). Без `gl` шаблон не подменяется:
 * страница остаётся обычной страницей WP.
 *
 * @package Inc\Controllers
 */
class LessonPlayerController extends BaseController implements ServiceInterface {

	use Sanitizer;

	public function __construct(
		private readonly PersonRepository      $persons,
		private readonly GroupAccessGuard      $guard,
		private readonly GroupLessonRepository $groupLessons,
		private readonly LessonPlayerService   $player,
		private readonly PlayerModeSwitchService $modeSwitch,
		private readonly StudentActivityLogger   $activity,
		private readonly GroupsRepository $groups,
		private readonly \Inc\Managers\Person\UserManager $users,
	) {
		parent::__construct();
	}

	public function register(): void {
		add_filter( 'template_include', array( $this, 'loadTemplate' ) );
	}

	public function loadTemplate( string $template ): string {
		// Обрабатываем только «проигрывание урока»: маршрут плеера + параметр gl.
		if ( ! PageRoutes::LessonPlayer->isCurrent() || ! $this->hasParam( 'gl', 'GET' ) ) {
			return $template;
		}

		// И сам урок, и переход на вход зависят от сессии текущего пользователя.
		nocache_headers();
		$userId = get_current_user_id();
		if ( ! $userId ) {
			// Глубокая ссылка на шаг могла прийти из соцсетей — после логина
			// возвращаем ученика ровно на этот урок/шаг.
			wp_redirect( wp_login_url( $this->currentDeepLink() ) );
			exit;
		}

		$row = $this->groupLessons->find( $this->sanitizeGetInt( 'gl' ) );
		if ( null === $row ) {
			return $this->notFound();
		}

		$person    = $this->persons->findByWpUserId( $userId );
		$isTeacher = false;
		$isParent  = false;

		// Роль управляющего приоритетнее членства: переход на урок откуда угодно
		// (уведомление, карточка расписания, дашборд) открывает его в режиме
		// преподавателя — в том числе тому, кто сам числится учеником этой группы
		// (методист/админ с тестовой записью), иначе он попадал в ученический вид.
		// Преподаватель группы — teacher-режим плеера (Этап 2, ★): без прогресса
		// ученика, все гейты открыты. Родитель ученика группы — видит страницу урока,
		// но контент закрыт оверлеем «только для ученика» (ссылки на уроки есть в его
		// кабинете, 404 там выглядел как поломка). Постороннему наличие урока не
		// раскрываем (404).
		if ( $this->guard->canManage( $row->groupId, $userId ) ) {
			$isTeacher = true;
		} elseif ( null !== $person && $this->guard->isMemberEver( $row->groupId, $person->id ) ) {
			// Ученик группы: плеер с его прогрессом ($personId ниже).
		} elseif ( null !== $person && $this->guard->isParentOf( $row->groupId, $person->id ) ) {
			// Родителю самостоятельного курса доступна только безопасная программа.
			$group = $this->groups->findById( $row->groupId );
			if ( (int) ( $group->self_paced_course_id ?? 0 ) > 0 ) {
				return $this->notFound();
			}
			$isParent = true;
		} else {
			return $this->notFound();
		}

		// Teacher-режим и родитель: personId=0 — нет ученика, прогресс не читается.
		// Родителю вид собирается как преподавателю (без гейтов), но шаги не выводятся:
		// шаблон в режиме блокировки их не рендерит. Вся сборка данных — в сервисе (Р2.7).
		$personId = ( $isTeacher || $isParent ) ? 0 : $person->id;

		// Открытие урока учеником и родителем — в ленту «Активность» преподавателя (преподаватель и предпросмотр не пишутся).
		if ( ! $isTeacher ) {
			$this->activity->lessonOpened( $userId, $row->groupId, $row->id );
		}

		$data     = $this->player->buildRouteView( $personId, $row, $isTeacher || $isParent );

		// Урок без контента (нет уроков-шагов) — прежний themed-фолбэк.
		if ( null === $data ) {
			ThemeCompatService::header();
			include $this->path( 'templates/frontend/lesson-player/locked.php' );
			ThemeCompatService::footer();
			exit;
		}

		// Локали для player.php (контракт шаблона неизменен). #3b: при блокировке по
		// времени/предусловию НЕ уводим на отдельную страницу — показываем плеер с
		// размытым контентом и оверлеем (+ таймер D-4); реальные шаги при $locked не
		// рендерятся (см. player.php) — контент не утекает раньше даты.
		$view             = $data['view'];
		$locked           = $data['locked'] || $isParent;
		if ( $personId > 0 && ! $locked && ! $row->kind->isIndividual() ) {
			$this->users->rememberOpenedLesson( $userId, $row->groupId, $row->id );
		}
		$locked_scheduled = $data['locked_scheduled'];
		$locked_seconds   = $isParent ? null : $data['locked_seconds'];
		$locked_soon      = ! $isParent && $data['locked_soon'];
		$locked_parent    = $isParent;
		$locked_stream_url = $isParent ? '' : $data['locked_stream_url'];
		$groupId          = $row->groupId;
		$live_stream_url  = $this->player->liveStreamUrl( $row, $view );
		$active_step      = $this->sanitizeGetKey( 'step' );
		$is_teacher       = $isTeacher;
		// Бейдж «Режим преподавателя» ведёт в предпросмотр того же урока (только автору курса).
		$mode_switch_url  = $isTeacher
			? $this->modeSwitch->previewUrl( $userId, (int) ( $view['shell']['course_id'] ?? 0 ), (int) ( $view['lesson_id'] ?? 0 ), $row->id )
			: '';

		// Плеер — полноэкранный app-shell со своим <html> (Эпик 14, D18):
		// без темы сайта; Enqueue по этому флагу грузит только бандл плеера.
		add_filter( 'fs_lms_is_player_route', '__return_true' );
		include $this->path( 'templates/frontend/lesson-player/player.php' );
		exit;
	}

	/** Текущая глубокая ссылка на урок/шаг (для возврата после логина). */
	private function currentDeepLink(): string {
		$args = array( 'gl' => $this->sanitizeGetInt( 'gl' ) );
		$step = $this->sanitizeGetKey( 'step' );
		if ( '' !== $step ) {
			$args['step'] = $step;
		}

		return add_query_arg( $args, PageRoutes::LessonPlayer->url() );
	}

	/** Отдаёт 404-шаблон (наличие урока постороннему не раскрываем). */
	private function notFound(): string {
		global $wp_query;
		$wp_query->set_404();
		status_header( 404 );
		nocache_headers();

		return get_404_template();
	}
}
