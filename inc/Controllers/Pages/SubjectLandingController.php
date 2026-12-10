<?php

declare( strict_types=1 );

namespace Inc\Controllers\Pages;

use Inc\Contracts\ServiceInterface;
use Inc\Controllers\Builders\AllTasksDataBuilder;
use Inc\Controllers\Builders\ArticlesDataBuilder;
use Inc\Core\BaseController;
use Inc\DTO\Subject\SubjectDTO;
use Inc\DTO\Task\AllTasksPageDTO;
use Inc\Enums\Wp\SubjectPageType;
use Inc\Repositories\OptionsRepositories\SubjectPagesRepository;
use Inc\Repositories\OptionsRepositories\SubjectRepository;
use Inc\Services\Course\PublicCourseService;
use Inc\Services\Subject\SubjectPagesService;
use Inc\Services\Task\TaskFilterParser;
use Inc\Shared\Traits\TemplateRenderer;

/**
 * Class SubjectLandingController
 *
 * Контроллер разделов публичного лендинга предмета: тренажёр, учебник, курсы.
 *
 * Регистрирует:
 *   - шорткоды разделов (SubjectPageType::shortcode) — их вставляет в страницы
 *     SubjectPagesService при создании предмета.
 *
 * @package Inc\Controllers\Pages
 */
class SubjectLandingController extends BaseController implements ServiceInterface {

	use TemplateRenderer;

	/** WP filter: группы экзаменов раздела «Экзамены» (`year => [ {title, url} ]`); отвечает модуль. */
	public const EXAMS_GROUPS_FILTER = 'fs_lms_subject_exams_groups';

	/** Сколько курсов показывает витрина курсов. */
	private const COURSES_LIMIT = 24;

	private ?AllTasksPageDTO $trainer_page = null;
	private bool $trainer_not_found = false;
	private array $seo_collection = array();

	public function __construct(
		private readonly SubjectRepository      $subjects,
		private readonly SubjectPagesRepository $pages,
		private readonly AllTasksDataBuilder    $tasks,
		private readonly TaskFilterParser       $taskFilters,
		private readonly ArticlesDataBuilder    $articles,
		private readonly PublicCourseService    $courses,
		private readonly SubjectPagesService     $subjectPages,
	) {
		parent::__construct();
	}

	public function register(): void {
		foreach ( SubjectPageType::cases() as $type ) {
			$shortcode = $type->shortcode();

			if ( null !== $shortcode ) {
				add_shortcode( $shortcode->value, array( $this, 'renderSection' ) );
			}
		}

		// Rank Math выбирает SEO-контекст и может кешировать canonical уже на wp.
		add_action( 'wp', array( $this, 'prepareTrainerPage' ), 1 );
		add_filter( 'redirect_canonical', array( $this, 'filterCanonicalRedirect' ) );
		add_filter( 'get_canonical_url', array( $this, 'filterCoreCanonical' ), 10, 2 );
		add_filter( 'rank_math/frontend/canonical', array( $this, 'filterTrainerCanonical' ) );
		add_filter( 'template_include', array( $this, 'loadSectionTemplate' ) );
		add_filter( 'fs_lms_seo_collection_items', array( $this, 'seoCollectionItems' ) );
	}

	/**
	 * Разбирает адрес тренажёра до выбора шаблона, чтобы WordPress отдал обычный 404.
	 * DTO сохраняется на один запрос и переиспользуется при выводе секции и canonical.
	 */
	public function prepareTrainerPage(): void {
		if ( ! is_page() ) {
			return;
		}

		$location = $this->pages->locate( (int) get_queried_object_id() );
		if ( SubjectPageType::Trainer !== ( $location['type'] ?? null ) ) {
			return;
		}

		$param = AllTasksDataBuilder::PAGE_PARAM;
		$raw   = $_GET[ $param ] ?? null; // phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput -- Ниже принимается только десятичный номер страницы.
		$page  = null === $raw ? 1 : $this->parseTrainerPage( $raw );

		if ( 1 === $page && null !== $raw && wp_safe_redirect( remove_query_arg( $param ), 301 ) ) {
			exit;
		}

		if ( null !== $page ) {
			$this->trainer_page = $this->tasks->getPageData( $location['key'], $this->taskFilters->fromRequest( 'GET' ), $page );
		}

		if ( null === $this->trainer_page ) {
			$this->trainer_not_found = true;
			global $wp_query;
			$wp_query->set_404();
			status_header( 404 );
			nocache_headers();
		}
	}

	private function parseTrainerPage( mixed $raw ): ?int {
		if ( ! is_string( $raw ) || ! preg_match( '/^[1-9][0-9]*$/D', $raw ) ) {
			return null;
		}

		$page = filter_var(
			$raw,
			FILTER_VALIDATE_INT,
			array( 'options' => array( 'max_range' => intdiv( PHP_INT_MAX, AllTasksDataBuilder::PER_PAGE ) ) )
		);

		return false === $page ? null : $page;
	}

	/** WordPress может попытаться угадать другой адрес для 404. */
	public function filterCanonicalRedirect( string|false $redirect ): string|false {
		return $this->trainer_not_found ? false : $redirect;
	}

	public function filterCoreCanonical( string $canonical, \WP_Post $post ): string {
		return $post->ID === (int) get_queried_object_id() ? $this->filterTrainerCanonical( $canonical ) : $canonical;
	}

	public function filterTrainerCanonical( string|false $canonical ): string|false {
		return ( $this->trainer_page->canonical ?? '' ) ?: $canonical;
	}

	/**
	 * Подключает полностраничный шаблон раздела.
	 *
	 * Витрине нужна вся полоса и никаких заголовков записи: блочная тема
	 * печатает `<h1>` страницы и сжимает контент в узкую колонку, из-за чего
	 * раздел выглядит обрезанным. Те же соображения, что и на архиве заданий.
	 *
	 * @param string $template Путь к текущему шаблону.
	 *
	 * @return string
	 */
	public function loadSectionTemplate( string $template ): string {
		if ( ! is_page() ) {
			return $template;
		}

		$location = $this->pages->locate( (int) get_queried_object_id() );
		$type     = $location['type'] ?? null;

		// Корневая страница предмета — обычная страница темы: её содержимое пишет редактор.
		if ( null === $type || null === $type->shortcode() ) {
			return $template;
		}

		// Модуль публичных экзаменов выключен — раздел «Экзамены» не отдаём.
		if ( SubjectPageType::Exams === $type && ! $this->subjectPages->examsEnabled() ) {
			return $template;
		}

		$subject = $this->subjects->getByKey( $location['key'] );

		if ( null === $subject ) {
			return $template;
		}

		$section_template = $this->path( 'templates/frontend/subject/page.php' );

		if ( ! file_exists( $section_template ) ) {
			return $template;
		}

		$data = $this->sectionData( $type, $subject );
		$this->prepareSeoCollection( $type, $data );
		set_query_var( 'fs_subject_section', $this->renderType( $type, $subject, $data ) );

		return $section_template;
	}

	/**
	 * Рендерит раздел лендинга: один обработчик на все шорткоды разделов —
	 * какой именно раздел, говорит тег.
	 *
	 * @param array<string, string>|string $atts    Атрибуты шорткода.
	 * @param string|null                  $content Содержимое (у разделов не используется).
	 * @param string                       $tag     Тег вызванного шорткода.
	 *
	 * @return string HTML раздела; '' — предмет или раздел не определён.
	 */
	public function renderSection( array|string $atts = array(), ?string $content = null, string $tag = '' ): string {
		$type    = SubjectPageType::fromShortcode( $tag );
		$subject = $this->resolveSubject( $atts );

		if ( SubjectPageType::Exams === $type && ! $this->subjectPages->examsEnabled() ) {
			return '';
		}

		return null === $type || null === $subject ? '' : $this->renderType( $type, $subject );
	}

	/**
	 * HTML одного раздела.
	 *
	 * @param SubjectPageType $type    Раздел лендинга.
	 * @param SubjectDTO      $subject Предмет.
	 *
	 * @return string
	 */
	private function renderType( SubjectPageType $type, SubjectDTO $subject, ?array $data = null ): string {
		ob_start();
		$this->render( "frontend/subject/{$type->value}", $data ?? $this->sectionData( $type, $subject ) );

		return (string) ob_get_clean();
	}

	/**
	 * Предмет раздела: из атрибута `subject`, а если его нет — по самой странице.
	 *
	 * @param array<string, string>|string $atts Атрибуты шорткода.
	 *
	 * @return SubjectDTO|null Null — предмета с таким ключом нет.
	 */
	private function resolveSubject( array|string $atts ): ?SubjectDTO {
		$parsed = shortcode_atts( array( 'subject' => '' ), (array) $atts );
		$key    = sanitize_key( $parsed['subject'] );

		// Шорткод вставлен вручную, без атрибута — предмет определяем по странице.
		if ( '' === $key ) {
			$key = $this->pages->locate( (int) get_the_ID() )['key'] ?? '';
		}

		return '' === $key ? null : $this->subjects->getByKey( $key );
	}

	/**
	 * Данные шаблона раздела.
	 *
	 * @param SubjectPageType $type    Раздел лендинга.
	 * @param SubjectDTO      $subject Предмет.
	 *
	 * @return array<string, mixed>
	 */
	public function seoCollectionItems( array $items ): array {
		return $this->seo_collection ?: $items;
	}

	/** Список совпадает с карточками, которые уже подготовлены для текущего HTML. */
	private function prepareSeoCollection( SubjectPageType $type, array $data ): void {
		$cards = array();
		$page = $data['page_data'] ?? null;
		if ( SubjectPageType::Trainer === $type && $page instanceof AllTasksPageDTO ) {
			$cards = $page->tasks;
			$this->seo_collection['canonical'] = $page->canonical;
		} elseif ( SubjectPageType::Articles === $type && $page instanceof \Inc\DTO\Article\ArticlesPageDTO ) {
			foreach ( $page->sections as $section ) {
				foreach ( $section->articles as $card ) {
					$cards[ $card->id ] = $card;
				}
			}
		} elseif ( SubjectPageType::Courses === $type ) {
			$cards = $data['courses'] ?? array();
		}
		$this->seo_collection['items'] = array_values( array_map(
			static fn( $card ): array => array( 'title' => $card->title, 'url' => $card->url ),
			$cards
		) );
	}

	private function sectionData( SubjectPageType $type, SubjectDTO $subject ): array {
		return match ( $type ) {
			SubjectPageType::Trainer  => array(
				'page_data' => $this->trainer_page?->subject_key === $subject->key
					? $this->trainer_page
					: $this->tasks->getPageData( $subject->key, $this->taskFilters->fromRequest( 'GET' ) ),
			),
			SubjectPageType::Articles => array(
				'page_data' => $this->articles->getPageData( $subject->key, $this->taskFilters->fromRequest( 'GET' ) ),
			),
			SubjectPageType::Courses  => array( 'courses' => $this->courses->getCourses( $subject->key, self::COURSES_LIMIT ) ),
			// Содержимое раздела «Экзамены» отдаёт модуль: год => карточки.
			SubjectPageType::Exams    => array( 'groups' => (array) apply_filters( self::EXAMS_GROUPS_FILTER, array(), $subject->key ) ),
			default                   => array(),
		};
	}
}