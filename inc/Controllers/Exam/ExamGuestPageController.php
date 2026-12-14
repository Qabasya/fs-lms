<?php
/**
 * Публичные страницы гостя: запись по ссылке школы (этап 11a), вход и результат (этап 11b).
 *
 * @package FS_LMS
 */

declare( strict_types=1 );

namespace Inc\Controllers\Exam;

use Inc\Contracts\ServiceInterface;
use Inc\Core\BaseController;
use Inc\Enums\Wp\PageRoutes;
use Inc\Managers\Wp\PostManager;
use Inc\Services\Exam\GuestPageResponder;
use Inc\Services\Exam\GuestPageAccessService;
use Inc\Services\Exam\GuestSessionService;
use Inc\Services\Exam\GuestSignupViewService;
use Inc\Services\Exam\GuestEntryViewService;
use Inc\Services\Exam\GuestResultViewService;
use Inc\Services\Exam\GuestResultSidebarService;
use Inc\Services\Exam\ExamReportViewService;
use Inc\Services\Exam\ExamReportCsvExport;
use Inc\DTO\Exam\ExamReportDTO;
use Inc\Shared\Traits\Sanitizer;
use Inc\Shared\Traits\RequestContextProvider;
use Inc\Shared\Traits\TemplateRenderer;

/**
 * Публичные страницы гостя: запись по ссылке школы (этап 11a), вход и результат (этап 11b).
 *
 * Адаптирует HTTP и шорткоды: решения доступа — в GuestPageAccessService, исполнение — в GuestPageResponder.
 * Страницы не индексируются (штатная robots meta, исключение из карты сайта и из поиска) и не кешируются.
 */
class ExamGuestPageController extends BaseController implements ServiceInterface {

	use Sanitizer;
	use RequestContextProvider;
	use TemplateRenderer;

	/** Разделяет решение допуска, данные шорткода и исполнение HTTP-ответа через зависимости контейнера. */
	public function __construct(
		private readonly GuestPageAccessService $access,
		private readonly GuestSessionService $sessions,
		private readonly GuestSignupViewService $signup,
		private readonly GuestEntryViewService $entry,
		private readonly GuestResultViewService $result,
		private readonly GuestResultSidebarService $sidebar,
		private readonly ExamReportViewService $reportView,
		private readonly ExamReportCsvExport $csv,
		private readonly GuestPageResponder $responder,
		private readonly PostManager $posts,
		private readonly ?\Inc\Services\Exam\ExamScanService $scans = null,
		private readonly ?\Inc\Services\Exam\ExamScanResponder $scanResponder = null,
	) {
		parent::__construct();
	}

	/**
	 * Регистрирует четыре шорткода и общие ограничения публичных гостевых маршрутов.
	 */
	public function register(): void {
		add_shortcode( PageRoutes::ExamSignup->guestExamShortCode()->value, array( $this, 'renderSignupPage' ) );
		add_action( 'template_redirect', array( $this, 'handleSignupPage' ), 5 );
		add_shortcode( PageRoutes::ExamEntry->guestExamShortCode()->value, array( $this, 'renderEntryPage' ) );
		add_action( 'template_redirect', array( $this, 'handleEntryPage' ), 5 );
		add_shortcode( PageRoutes::ExamResult->guestExamShortCode()->value, array( $this, 'renderResultPage' ) );
		add_action( 'template_redirect', array( $this, 'handleResultPage' ), 5 );
		add_shortcode( PageRoutes::ExamReport->guestExamShortCode()->value, array( $this, 'renderReportPage' ) );
		add_action( 'template_redirect', array( $this, 'handleReportPage' ), 5 );
		add_filter( 'the_title', array( $this, 'filterResultTitle' ) );
		add_filter( 'wp_robots', array( $this, 'filterRobots' ) );
		add_filter( 'get_canonical_url', array( $this, 'filterCanonicalUrl' ) );
		add_filter( 'wp_sitemaps_posts_query_args', array( $this, 'excludeFromSitemap' ), 10, 2 );
		add_action( 'pre_get_posts', array( $this, 'excludeFromSearch' ) );
	}

	/** Страница формы: заголовки, затем исход (отрисовать / редирект без ключа / пояснение). */
	public function handleSignupPage(): void {
		if ( ! PageRoutes::ExamSignup->isCurrent() ) {
			return;
		}

		$this->responder->sendHeaders();
		$this->responder->apply(
			$this->access->invitationPage(
				strtolower( trim( $this->sanitizeGetText( 'k' ) ) ),
				strtolower( trim( $this->sanitizeGetText( 'pay' ) ) ),
				strtolower( $this->sanitizeCookieText( GuestSessionService::COOKIE_INVITATION ) ),
				$this->requestContext()->ip,
				(int) $this->sanitizeGetText( 'grade' ),
			)
		);
	}

	/** Страница входа: заголовки, затем исход (отрисовать / редирект без ключа / пояснение). */
	public function handleEntryPage(): void {
		if ( ! PageRoutes::ExamEntry->isCurrent() ) {
			return;
		}

		$this->responder->sendHeaders();
		$this->responder->apply( $this->access->entryPage( strtolower( trim( $this->sanitizeGetText( 'k' ) ) ), $this->requestContext()->ip ) );
	}

	/** Страница результата: заголовки, затем исход. */
	public function handleResultPage(): void {
		if ( ! PageRoutes::ExamResult->isCurrent() ) {
			return;
		}

		$this->responder->sendHeaders();
		$handled = $this->responder->apply( $this->access->resultPage( strtolower( trim( $this->sanitizeGetText( 'k' ) ) ), $this->requestContext()->ip ) );
		if ( ! $handled && $this->hasParam( 'scan', 'GET' ) ) {
			$id = $this->sessions->viewableParticipationId();
			$file = null !== $id ? $this->scans->forGuest( $id, $this->sanitizeGetKey( 'scan' ) ) : null;
			$this->scanResponder->send( $file, 1 === $this->sanitizeGetInt( 'download' ) );
		}
	}

	/** Страница школьного отчёта: заголовки, затем исход. */
	public function handleReportPage(): void {
		if ( ! PageRoutes::ExamReport->isCurrent() ) {
			return;
		}

		$this->responder->sendHeaders();
		$handled = $this->responder->apply( $this->access->reportPage( strtolower( trim( $this->sanitizeGetText( 'k' ) ) ), $this->requestContext()->ip ) );
		if ( $handled ) {
			return; // Редирект/сообщение responder уже завершил выполнение скрипта.
		}

		if ( $this->hasParam( 'scan', 'GET' ) ) {
			$report = $this->access->currentReport();
			$file = null !== $report ? $this->scans->forReport( $report, $this->sanitizeGetInt( 'row' ), $this->sanitizeGetKey( 'scan' ) ) : null;
			$this->scanResponder->send( $file, 1 === $this->sanitizeGetInt( 'download' ) );
		}

		// Допуск есть: с флагом csv отдаём выгрузку тем же сеансом, без флага — страницу рисует шорткод.
		if ( $this->hasParam( 'csv', 'GET' ) ) {
			$report = $this->access->currentReport();
			if ( null !== $report ) {
				$this->downloadReportCsv( $report );
			}
		}
	}

	/** Отдаёт CSV школьного отчёта и завершает запрос. */
	private function downloadReportCsv( ExamReportDTO $report ): void {
		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="exam-report-' . $report->id . '.csv"' );

		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- сервис собирает CSV из экранированных полей.
		echo $this->csv->build( $this->reportView->matrix( $report ) );
		exit;
	}

	/** Шорткод формы записи. */
	public function renderSignupPage(): string {
		$grade  = (int) $this->sanitizeGetText( 'grade' );
		$source = $grade > 0 ? null : $this->access->currentSource( strtolower( $this->sanitizeCookieText( GuestSessionService::COOKIE_INVITATION ) ) );
		if ( null === $source ) {
			// Нет приглашения: страница открытой записи с выбором класса (неудачный выбор класса — с пояснением).
			ob_start();
			$this->render( 'frontend/exam-signup-public', $this->signup->publicChooser( $grade > 0 ) );

			return (string) ob_get_clean();
		}

		ob_start();
		$this->render( 'frontend/exam-signup', array_merge( $this->signup->build( $source ), array( 'form_url' => PageRoutes::ExamSignup->url() ) ) );

		return (string) ob_get_clean();
	}

	/** Шорткод входа на экзамен. */
	public function renderEntryPage(): string {
		$ctx  = $this->sessions->current();
		$data = null !== $ctx ? $this->entry->build( $ctx ) : null;
		if ( null === $data ) {
			return '';
		}

		ob_start();
		$this->render( 'frontend/exam-entry', $data );

		return (string) ob_get_clean();
	}

	/** Шорткод результата. */
	public function renderResultPage(): string {
		$participationId = $this->sessions->viewableParticipationId();
		$data            = null !== $participationId ? $this->result->build( $participationId ) : null;
		if ( null === $data || true !== $data['revealed'] ) {
			return '';
		}

		if ( ! empty( $data['scan']['id'] ) ) {
			$url = add_query_arg( array( 'scan' => $data['scan']['id'] ), PageRoutes::ExamResult->url() );
			$data['scan']['open_url'] = $url;
			$data['scan']['download_url'] = add_query_arg( array( 'download' => '1' ), $url );
		}
		$data['can_end_session'] = true;
		$data['sidebar']         = $this->sidebar->build( (string) ( $data['subject_key'] ?? '' ), (array) ( $data['units'] ?? array() ), $participationId );
		$data['crumbs']          = array(
			array(
				'label' => __( 'Главная', 'fs-lms' ),
				'url'   => home_url( '/' ),
			),
			array(
				// ФИО гостя — в заголовке страницы (`filterResultTitle()`), крошка без него.
				'label'   => __( 'Результат экзамена', 'fs-lms' ),
				'current' => true,
			),
		);

		ob_start();
		$this->render( 'frontend/exam-result', $data );

		return (string) ob_get_clean();
	}

	/**
	 * Заголовок страницы результата с ФИО гостя: «Результат экзамена: Иванов Пётр». Только заголовок записи в основном
	 * цикле страницы и только при гостевой сессии просмотра: вкладка браузера (`<title>`), меню и чужие страницы без ФИО.
	 */
	public function filterResultTitle( string $title ): string {
		if ( ! PageRoutes::ExamResult->isCurrent() || ! in_the_loop() || ! is_main_query() ) {
			return $title;
		}

		$participationId = $this->sessions->viewableParticipationId();
		$name            = null !== $participationId ? $this->result->guestName( $participationId ) : '';

		return '' !== $name ? $title . ': ' . $name : $title;
	}

	/** Шорткод школьного отчёта. */
	public function renderReportPage(): string {
		$report = $this->access->currentReport();
		if ( null === $report ) {
			return '';
		}

		$row              = $this->hasParam( 'row', 'GET' ) ? $this->sanitizeGetInt( 'row' ) : 0;
		$data             = $this->reportView->build( $report, $row > 0 ? $row : null );
		if ( ! empty( $data['review']['scan']['id'] ) ) {
			$url = add_query_arg( array( 'row' => $row, 'scan' => $data['review']['scan']['id'] ), PageRoutes::ExamReport->url() );
			$data['review']['scan']['open_url'] = $url;
			$data['review']['scan']['download_url'] = add_query_arg( array( 'download' => '1' ), $url );
		}
		$data['table']    = $this->reportView->matrix( $report );
		$data['crumbs']   = array(
			array(
				'label' => __( 'Главная', 'fs-lms' ),
				'url'   => home_url( '/' ),
			),
			array(
				'label'   => __( 'Отчёт по экзамену', 'fs-lms' ),
				'current' => true,
			),
		);
		$data['page_url'] = PageRoutes::ExamReport->url();

		ob_start();
		$this->render( 'frontend/exam-report', $data );

		return (string) ob_get_clean();
	}

	/**
	 * Штатная robots meta дополняет HTTP-заголовок гостевой страницы.
	 *
	 * @param array<string, bool|string> $robots Директивы WordPress и других фильтров.
	 * @return array<string, bool|string>
	 */
	public function filterRobots( array $robots ): array {
		if ( $this->isGuestPage() ) {
			unset( $robots['index'], $robots['follow'] );
			$robots['noindex']  = true;
			$robots['nofollow'] = true;
		}

		return $robots;
	}

	/**
	 * Защищённые служебные страницы не публикуют canonical.
	 *
	 * @param string|false $url Ссылка, подготовленная WordPress.
	 * @return string|false
	 */
	public function filterCanonicalUrl( string|false $url ): string|false {
		return $this->isGuestPage() ? false : $url;
	}

	/**
	 * Гостевые страницы не попадают в карту сайта.
	 *
	 * @param array<string, mixed> $args
	 *
	 * @return array<string, mixed>
	 */
	public function excludeFromSitemap( array $args, string $postType ): array {
		if ( 'page' === $postType ) {
			$args['post__not_in'] = array_merge( (array) ( $args['post__not_in'] ?? array() ), $this->guestPageIds() );
		}

		return $args;
	}

	/** Гостевые страницы не находятся поиском по сайту. */
	public function excludeFromSearch( \WP_Query $query ): void {
		if ( $query->is_main_query() && $query->is_search() && ! is_admin() ) {
			$query->set( 'post__not_in', array_merge( (array) $query->get( 'post__not_in' ), $this->guestPageIds() ) );
		}
	}

	/**
	 * Распознаёт защищённый маршрут по единому списку PageRoutes.
	 */
	private function isGuestPage(): bool {
		foreach ( PageRoutes::guestExamPages() as $route ) {
			if ( $route->isCurrent() ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Находит существующие страницы центрального списка гостевых маршрутов.
	 *
	 * @return list<int>
	 */
	private function guestPageIds(): array {
		$ids = array();
		foreach ( PageRoutes::guestExamPages() as $route ) {
			$page = $this->posts->findByPath( $route->value );
			if ( $page instanceof \WP_Post ) {
				$ids[] = $page->ID;
			}
		}

		return $ids;
	}
}
