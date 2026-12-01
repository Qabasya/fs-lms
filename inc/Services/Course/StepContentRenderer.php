<?php

declare( strict_types=1 );

namespace Inc\Services\Course;

use Inc\Shared\SafeHtml;
use Inc\DTO\Course\StepDTO;
use Inc\DTO\Course\WorkDTO;
use Inc\Enums\Subject\TaskTemplate;
use Inc\Enums\Wp\PostMetaName;
use Inc\Managers\Assessment\AssessmentManager;
use Inc\Managers\Wp\MediaManager;
use Inc\Managers\Wp\PostManager;
use Inc\Services\Task\DragFillParser;
use Inc\Services\Task\FillTextParser;
use Inc\Services\Task\TaskCheckerRegistry;
use Inc\Services\Task\TaskMetaService;
use Inc\Services\Template\TemplateResolver;

/**
 * Class StepContentRenderer
 *
 * Чистые (без ученика/группы/прогресса) помощники рендера контента шага —
 * общие для реального плеера (`LessonPlayerService`) и preview-плеера курса
 * (`CoursePreviewService`, Фаза 5). Вынесены из `LessonPlayerService`, где были
 * `private` и не переиспользовались вне гейтед-контекста ученика.
 *
 * @package Inc\Services\Course
 */
class StepContentRenderer {

	public function __construct(
		private readonly PostManager         $posts,
		private readonly TemplateResolver    $templateResolver,
		private readonly TaskCheckerRegistry $checkerRegistry,
		private readonly AssessmentManager   $assessments,
		private readonly TaskMetaService     $taskMeta,
		private readonly MediaManager        $media,
	) {}

	/** Заголовок шага: инлайн — из payload/типа, ссылочный — из связанной сущности. */
	public function resolveTitle( StepDTO $step ): string {
		$title = (string) ( $step->payload['title'] ?? '' );
		if ( '' !== $title ) {
			return $title;
		}

		$refId = (int) ( $step->payload['ref'] ?? $step->payload['article_id'] ?? 0 );
		if ( $refId > 0 ) {
			$post = $this->posts->get( $refId );
			if ( $post instanceof \WP_Post && '' !== $post->post_title ) {
				return $post->post_title;
			}
		}

		return $step->type->label();
	}

	/**
	 * Данные контрольной-шага (T14.14): мета для карточки (название, лимит,
	 * попытки) + ссылка на страницу прохождения (attempt-флоу, отдельный UI).
	 *
	 * @return array<string, mixed>
	 */
	public function renderAssessmentData( StepDTO $step ): array {
		$assessmentId = (int) ( $step->payload['ref'] ?? 0 );
		$empty        = array( 'ref' => $assessmentId, 'url' => '' );

		if ( ! $assessmentId ) {
			return $empty;
		}

		$assessment = $this->assessments->get( $assessmentId );
		if ( null === $assessment || 'publish' !== $assessment->status ) {
			return $empty;
		}

		return array(
			'ref'            => $assessmentId,
			'title'          => $assessment->title,
			'url'            => (string) get_permalink( $assessmentId ),
			'time_limit_min' => $assessment->timeLimit,
			'max_attempts'   => $assessment->attemptsAllowed,
			'task_count'     => count( $assessment->taskIds ),
		);
	}

	/**
	 * Единая точка "пост задачи → шаблон → авточек → условие/виджет", общая для
	 * task-шагов (`LessonPlayerService::renderTaskData`/`CoursePreviewService`) и
	 * задач внутри work-шага (`renderWorkData`). `null`, если пост задачи не найден.
	 *
	 * @return array{task_id:int, title:string, template:string, auto_grade:bool, condition_html:string|array<string,string>, widget_data:array<string,mixed>, files:array<int,array{name:string,url:string}>, check_enabled:bool, meta:array<string,mixed>}|null
	 */
	public function taskBundle( int $taskId, bool $shuffle = false, bool $collapseCommon = false ): ?array {
		$post = $this->posts->get( $taskId );
		if ( ! $post ) {
			return null;
		}

		$template  = $this->templateResolver->resolveEnum( $post );
		$autoGrade = $this->checkerRegistry->has( $template );
		$metaRaw   = $this->posts->getMeta( $taskId, PostMetaName::Meta->value );
		$meta      = is_array( $metaRaw ) ? $metaRaw : array();

		return array(
			'task_id'        => $taskId,
			'title'          => $post->post_title,
			'template'       => $template->value,
			'auto_grade'     => $autoGrade,
			'condition_html' => $this->buildConditionHtml( $meta, $template, $collapseCommon ),
			// Ручные задания виджета не получают (ответ — файлы на отдельном флоу),
			// кроме «Задания Робо»: его ответ — код, вводится прямо в карточке работы.
			// Сортировка перемешивается всегда (как в StepSettingsDTO::withTypeDefaults): задачи
			// работы приходят сюда с shuffle=false, и без форсирования элементы стояли бы в верном порядке.
			'widget_data'    => $autoGrade || $template->isCodeOnlyAnswer()
				? $this->buildWidgetData( $meta, $template, $shuffle || TaskTemplate::Ordering === $template )
				: array(),
			'files'          => $this->buildFiles( $meta ),
			// Кнопка «Проверить ответ» в работе: только текстовые автозадания.
			'check_enabled'  => $autoGrade && $template->allowsInlineCheck(),
			'meta'           => $meta,
		);
	}

	/**
	 * Задачи работы для инлайн-показа в плеере: ручные шаблоны сдаются свободным текстом
	 * (проверит преподаватель). `meta` оставлена — по ней вызывающий строит эталон и убирает её.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function workTaskBundles( WorkDTO $work ): array {
		$bundles = array();
		foreach ( $work->itemIds as $taskId ) {
			$bundle = $this->taskBundle( (int) $taskId, false, true );
			if ( null === $bundle ) {
				continue;
			}
			if ( ! $bundle['auto_grade'] ) {
				$bundle['widget_data'] = $this->manualWorkWidget( $bundle['template'] );
			}
			$bundle['max_score'] = (int) $work->pointsForTask( (int) $taskId );
			$bundles[] = $bundle;
		}

		return $bundles;
	}

	/**
	 * Задачи контрольной для инлайн-показа в плеере (предпросмотр курса — прорешать,
	 * teacher-режим — прочитать с эталоном): те же `taskBundle()`, что у задач работы.
	 * `meta` оставлена в бандлах — по ней вызывающий строит эталон и сам её убирает.
	 *
	 * @return array<int, array<string, mixed>> Пусто — контрольной нет или она не опубликована.
	 */
	public function assessmentTaskBundles( int $assessmentId ): array {
		$assessment = $assessmentId ? $this->assessments->get( $assessmentId ) : null;
		if ( null === $assessment || 'publish' !== $assessment->status ) {
			return array();
		}

		$bundles = array();
		foreach ( $assessment->taskIds as $taskId ) {
			$bundle = $this->taskBundle( (int) $taskId );
			if ( null === $bundle ) {
				continue;
			}
			if ( ! $bundle['auto_grade'] ) {
				$bundle['widget_data'] = $this->manualWorkWidget( $bundle['template'] );
			}
			$bundles[] = $bundle;
		}

		return $bundles;
	}

	/** @return array{type:string} */
	private function manualWorkWidget( string $template ): array {
		return array( 'type' => TaskTemplate::from( $template )->isFileOnlyAnswer() ? 'file_only' : 'text_answer' );
	}

	/**
	 * Задание проверяется автоматически (у шаблона есть чекер): только у такого
	 * задания в плеере есть кнопка «Ответить», и только оно держит гейт следующих
	 * шагов (Tasks.md З4). Ручное задание сдавать нечем — оно необязательное.
	 */
	public function isAutoGradedTask( int $taskId ): bool {
		$post = $taskId > 0 ? $this->posts->get( $taskId ) : null;

		return null !== $post && $this->checkerRegistry->has( $this->templateResolver->resolveEnum( $post ) );
	}

	/**
	 * Файлы-материалы задания — имя + ссылка на скачивание, выводятся в плеере
	 * сразу после условия: ссылки File/FileCode и вложения поля «Материалы задания»
	 * (`task_materials` — «Развёрнутый ответ», «Задание Робо»).
	 *
	 * `download` — скачивается ли файл по клику (свой origin); чужой открывается во вкладке.
	 *
	 * @return array<int, array{name:string, url:string, download:bool}>
	 */
	public function buildFiles( array $meta ): array {
		$files = array();

		foreach ( array( 'file', 'file_primary', 'file_secondary' ) as $key ) {
			$url = (string) ( $meta[ $key ] ?? '' );
			if ( '' === $url ) {
				continue;
			}

			$link    = $this->taskMeta->fileLink( esc_url_raw( $url ) );
			$files[] = array(
				'name'     => $this->fileNameFromUrl( $url ),
				'url'      => $link['url'],
				'download' => $link['download'],
			);
		}

		foreach ( (array) ( $meta['task_materials']['attachment_ids'] ?? array() ) as $attachmentId ) {
			$attachmentId = (int) $attachmentId;
			$url          = $attachmentId ? $this->media->url( $attachmentId ) : '';
			if ( '' === $url ) {
				continue;
			}

			$link    = $this->taskMeta->fileLink( esc_url_raw( $url ) );
			$files[] = array(
				'name'     => $this->posts->get( $attachmentId )?->post_title ?: $this->fileNameFromUrl( $url ),
				'url'      => $link['url'],
				'download' => $link['download'],
			);
		}

		return $files;
	}

	private function fileNameFromUrl( string $url ): string {
		$path = (string) wp_parse_url( $url, PHP_URL_PATH );
		$name = rawurldecode( basename( $path ) );

		return '' !== $name ? $name : $url;
	}

	/**
	 * Безопасный HTML условия задания (без правильных ответов).
	 * Для Fill — пустая строка (условие встроено в сегменты виджета).
	 * Для Triple — ассоциативный массив [num => html].
	 *
	 * @return string|array<string, string>
	 */
	public function buildConditionHtml( array $meta, TaskTemplate $template, bool $collapseCommon = false ): string|array {
		if ( TaskTemplate::Triple === $template ) {
			return array(
				'19' => $this->conditionHtml( $meta['task_19_condition'] ?? '' ),
				'20' => $this->conditionHtml( $meta['task_20_condition'] ?? '' ),
				'21' => $this->conditionHtml( $meta['task_21_condition'] ?? '' ),
			);
		}

		// «Два условия на выбор» (ОГЭ №13, AlternativeConditionsTemplate) — оба
		// условия показываются сразу (ученик сам решает, какое из двух решать),
		// тем же паттерном, что Triple: массив → AttemptTaskViewBuilder оборачивает
		// каждую часть в .fs-attempt-subcondition и конкатенирует.
		if ( TaskTemplate::AlternativeConditions === $template ) {
			return array(
				'1' => $this->conditionHtml( $meta['task_condition_1'] ?? '' ),
				'2' => $this->conditionHtml( $meta['task_condition_2'] ?? '' ),
			);
		}

		if ( TaskTemplate::Fill === $template ) {
			return '';
		}

		// Общее условие — необязательное поле любого одиночного шаблона: сверху,
		// свёрнутым в тренажёре/курсе и целиком в контрольных ($collapseCommon = false).
		$common = $this->conditionHtml( $meta[ TaskMetaService::COMMON_KEY ] ?? '' );

		return $this->taskMeta->wrapCommon( $common, $collapseCommon )
			. $this->conditionHtml( $meta['task_condition'] ?? '' );
	}

	/**
	 * Санитайзинг + абзацы условия — единая точка для всех потребителей
	 * (плеер урока, preview-плеер, страница прохождения контрольной).
	 *
	 * Метабокс хранит условие так, как его отдал редактор: обычно это текст с
	 * переводами строк без единого тега, и в браузере он слипается в сплошное
	 * полотно. `wpautop()` даёт ту же разбивку, что `the_content` у легаси-условий
	 * из `post_content`, и не трогает уже размеченный HTML — блочные теги он
	 * оборачивать не станет. Порядок важен: сначала `wp_kses_post()`, потом
	 * разбивка, иначе kses пришлось бы прогонять по сгенерированной разметке.
	 *
	 * @param mixed $raw Сырое значение поля условия
	 */
	private function conditionHtml( mixed $raw ): string {
		$html = $this->cleanHtml( (string) $raw );

		// Второй проход — по разметке после wpautop: строки из одних &nbsp;
		// становятся пустыми абзацами только после разбивки.
		return '' === $html ? '' : $this->taskMeta->cleanCondition( wpautop( $html ) );
	}

	/** Безопасный HTML поля задания (условие, подсказка) без пустых строк по краям. */
	public function cleanHtml( string $raw ): string {
		return $this->taskMeta->cleanCondition( SafeHtml::post( $raw ) );
	}

	/**
	 * Данные для JS-виджета: только отображаемая структура, без правильных ответов.
	 *
	 * @return array<string, mixed>
	 */
	public function buildWidgetData( array $meta, TaskTemplate $template, bool $shuffle ): array {
		return match ( $template ) {
			TaskTemplate::Standard =>
				array( 'type' => 'text_answer' ),

			TaskTemplate::Audio =>
				array(
					'type'      => 'audio',
					'audio_url' => $this->resolveAudioUrl( (int) ( $meta['task_audio']['attachment_id'] ?? 0 ) ),
				),

			TaskTemplate::Triple =>
				array( 'type' => 'triple' ),

			TaskTemplate::Choice =>
				$this->buildChoiceData( $meta, $shuffle ),

			TaskTemplate::Matching =>
				$this->buildMatchingData( $meta, $shuffle ),

			TaskTemplate::Ordering =>
				$this->buildOrderingData( $meta, $shuffle ),

			TaskTemplate::Fill =>
				$this->buildFillData( $meta ),

			TaskTemplate::DragFill =>
				$this->buildDragFillData( $meta ),

			// Задания с кодом (Code/FileCode) авто-проверяются как обычный
			// текстовый ответ (TextCheckerAnswer сверяет только task_answer), но
			// рядом с ним ученику доступно необязательное поле «Код» — чисто
			// информационное для учителя, в проверку не участвует.
			TaskTemplate::Code, TaskTemplate::FileCode =>
				array( 'type' => 'text_answer', 'with_code' => true ),

			// «Задание Робо»: поля ответа нет — только код для преподавателя.
			TaskTemplate::Robo =>
				array( 'type' => 'code_answer' ),

			// Эпик 13 (D16): FileAnswer здесь намеренно НЕ обрабатывается — шаговые
			// задания урока (task_attempts) требуют авто-проверки (SubmitTaskAnswerCallbacks
			// жёстко отклоняет шаблоны без чекера в TaskCheckerRegistry) и не имеют
			// поверхности ручной проверки для учителя. FileAnswer живёт только в
			// экзаменах/контрольных (AssessmentPageController, T13.5).
			default => array( 'type' => 'text_answer' ),
		};
	}

	private function buildChoiceData( array $meta, bool $shuffle ): array {
		$opts     = is_array( $meta['task_options'] ?? null ) ? $meta['task_options'] : array();
		$multiple = (bool) ( $opts['multiple'] ?? false );
		$options  = array_values( array_map(
			static fn( $o ) => array( 'id' => (string) ( $o['id'] ?? '' ), 'text' => (string) ( $o['text'] ?? '' ) ),
			is_array( $opts['options'] ?? null ) ? $opts['options'] : array()
		) );
		if ( $shuffle ) {
			shuffle( $options );
		}
		return array( 'type' => 'choice', 'multiple' => $multiple, 'options' => $options );
	}

	private function buildMatchingData( array $meta, bool $shuffle ): array {
		$rawPairs = is_array( $meta['task_pairs']['pairs'] ?? null ) ? $meta['task_pairs']['pairs'] : array();
		$lefts    = array_values( array_map(
			static fn( $p, $i ) => array( 'id' => $i, 'text' => (string) ( $p['left'] ?? '' ) ),
			$rawPairs,
			array_keys( $rawPairs )
		) );
		$rights   = array_values( array_map( static fn( $p ) => (string) ( $p['right'] ?? '' ), $rawPairs ) );
		if ( $shuffle ) {
			shuffle( $rights );
		}
		return array( 'type' => 'matching', 'lefts' => $lefts, 'rights' => $rights );
	}

	private function buildOrderingData( array $meta, bool $shuffle ): array {
		$items = is_array( $meta['task_order_items']['items'] ?? null ) ? $meta['task_order_items']['items'] : array();
		$data  = array_values( array_map(
			static fn( $text, $i ) => array( 'id' => $i, 'text' => (string) $text ),
			$items,
			array_keys( $items )
		) );
		if ( $shuffle && count( $data ) > 1 ) {
			shuffle( $data );
			// Случайная перестановка могла совпасть с верным порядком — тогда задание
			// выглядит уже решённым. Сдвигаем на один: порядок гарантированно иной.
			if ( array_column( $data, 'id' ) === array_keys( $data ) ) {
				$data[] = array_shift( $data );
			}
		}
		return array( 'type' => 'ordering', 'items' => $data );
	}

	/** Формула и перемешанный банк; верные плитки и группы слотов на клиент не уходят — их знает чекер. */
	private function buildDragFillData( array $meta ): array {
		$data  = is_array( $meta['task_drag_fill'] ?? null ) ? $meta['task_drag_fill'] : array();
		$tiles = array_map( 'strval', is_array( $data['tiles'] ?? null ) ? $data['tiles'] : array() );
		shuffle( $tiles );

		return array(
			'type'     => 'drag_fill',
			'segments' => DragFillParser::segments( (string) ( $data['formula'] ?? '' ) ),
			'tiles'    => $tiles,
		);
	}

	private function buildFillData( array $meta ): array {
		$text   = (string) ( $meta['task_gap_text']['text'] ?? '' );
		$parsed = FillTextParser::parse( $text );
		$data   = array( 'type' => 'fill', 'segments' => $parsed->segments );

		// Режим плиток: на клиент уходит только перемешанный банк — какая плитка к какому пропуску, знает чекер.
		if ( FillTextParser::MODE_TILES === ( $meta['task_gap_text']['answer_mode'] ?? '' ) ) {
			$extra = is_array( $meta['task_gap_text']['extra_tiles'] ?? null ) ? $meta['task_gap_text']['extra_tiles'] : array();
			$tiles = FillTextParser::tilesFor( $parsed, array_map( 'strval', $extra ) );
			shuffle( $tiles );
			$data['answer_mode'] = FillTextParser::MODE_TILES;
			$data['tiles']       = $tiles;
		}

		return $data;
	}

	private function resolveAudioUrl( int $attachmentId ): string {
		if ( ! $attachmentId ) {
			return '';
		}
		$url = wp_get_attachment_url( $attachmentId );
		return $url ?: '';
	}

	/**
	 * Данные инлайн-шага (text/video) — единая точка для плеера
	 * ({@see \Inc\Services\Course\LessonPlayerService}) и предпросмотра
	 * ({@see \Inc\Services\Course\CoursePreviewService}), Р2.3. Новый инлайн-тип
	 * добавляется правкой только этого метода. Для не-инлайн типов — пустой массив.
	 *
	 * Текст лекции проходит штатный конвейер `the_content`
	 * ({@see PostManager::renderContent()}) — так же, как условие задания
	 * ({@see \Inc\Services\Task\TaskMetaService}) и текст статьи. Без него не
	 * отрабатывают ни `wpautop`, ни шорткоды, ни oEmbed, ни сторонние плагины
	 * контента (QuickLaTeX и подобные): формулы на шаге «Лекция» оставались
	 * набором долларов, хотя в статье и задании работали.
	 *
	 * Описание видео-шага через конвейер НЕ идёт: это plain-text поле
	 * (`sanitizeStep()` чистит его `sanitize_text_field`, шаблон печатает
	 * `esc_html` внутри `<p>`) — `wpautop` вложил бы абзац в абзац, а теги
	 * вышли бы наружу текстом.
	 *
	 * Трансляция/запись занятия здесь не рендерится: её шаг виртуальный, плеер с
	 * занятием зовёт {@see self::renderBroadcastData()} сам.
	 *
	 * @param StepDTO $step Шаг урока
	 *
	 * @return array<string, mixed>
	 */
	public function renderInlineData( StepDTO $step ): array {
		return match ( $step->type->value ) {
			'text'      => array( 'content' => $this->posts->renderContent( (string) ( $step->payload['content'] ?? '' ) ) ),
			'video'     => $this->renderVideoData( $step ),
			default     => array(),
		};
	}

	/**
	 * Данные видео-шага (D21, T14.12): режим по источнику (прямой файл → нативный
	 * плеер с кастомным хромом, иначе oembed-карточка), главы и вложения-конспекты.
	 * С Этапа 1 видео больше не подменяется записью занятия — для этого есть
	 * отдельный тип шага `broadcast` (см. {@see self::renderBroadcastData()}).
	 *
	 * @return array<string, mixed>
	 */
	public function renderVideoData( StepDTO $step ): array {
		$url = $this->resolveVideoUrl( $step );

		return array(
			'url'         => $url,
			'description' => (string) ( $step->payload['description'] ?? '' ),
			'provider'    => (string) ( $step->payload['provider'] ?? '' ),
			'mode'        => $this->resolveVideoMode( $url ),
			'chapters'    => $this->videoChapters( $step ),
			'attachments' => $this->videoAttachments( $step ),
		);
	}

	/**
	 * Данные виртуального шага «Трансляция» / «Запись занятия» (`broadcast`). У шага два состояния:
	 *
	 * - `live` — до и во время занятия: кнопка «Подключиться к трансляции» (ссылка группы);
	 * - `after` — занятие прошло: плеер записи из хранилища (`video_url`, указатель
	 *   `s3://…` через фильтр `fs_lms_recording_url`) и/или кнопка «Открыть запись
	 *   трансляции» на внешнюю ссылку (`record_link`). Внешнюю запись не встраиваем;
	 *   при записи в хранилище ссылка — запасной вариант, если видео не загрузится.
	 *
	 * @param string      $streamUrl     Ссылка на трансляцию группы (`groups.broadcast_url`); пусто — нет.
	 * @param string|null $recordingUrl  Запись в хранилище после фильтра; `null` без записи.
	 * @param string|null $recordingLink Внешняя ссылка на запись (`GroupLessonDTO::recordingLink`).
	 * @param bool        $isOver        Занятие закончилось ({@see IncDTOCourseGroupLessonDTO::isOver()}).
	 *
	 * @return array{phase: string, stream_url: string, video_url: string, record_link: string}
	 */
	public function renderBroadcastData( string $streamUrl, ?string $recordingUrl, ?string $recordingLink = null, bool $isOver = false ): array {
		// Graceful absence (V4): при выключенном модуле VideoLibrary указатель
		// `s3://{bucket}/{key}` никто не превратил в presigned-ссылку — не рендерим.
		$url  = ( null !== $recordingUrl && str_starts_with( $recordingUrl, 'http' ) ) ? $recordingUrl : '';
		$link = (string) $recordingLink;

		// Прямой файл — в плеер; прочая http-ссылка в поле хранилища — как внешняя.
		if ( '' !== $url && 'native' !== $this->resolveVideoMode( $url ) ) {
			$link = '' !== $link ? $link : $url;
			$url  = '';
		}

		return array(
			'phase'       => $isOver ? 'after' : 'live',
			'stream_url'  => $streamUrl,
			'video_url'   => $url,
			'record_link' => $link,
		);
	}

	/**
	 * Режим плеера по источнику (D21): прямой файл (S3: mp4/hls и т.п.) — нативный
	 * `<video>`; всё остальное (VK/Rutube/YouTube) — oembed-карточка.
	 */
	private function resolveVideoMode( string $url ): string {
		if ( '' === $url ) {
			return 'none';
		}

		$path = (string) wp_parse_url( $url, PHP_URL_PATH );
		$ext  = strtolower( pathinfo( $path, PATHINFO_EXTENSION ) );

		return in_array( $ext, array( 'mp4', 'webm', 'ogv', 'mov', 'm4v', 'm3u8' ), true ) ? 'native' : 'embed';
	}

	/**
	 * @return array<int, array{t:int, title:string}>
	 */
	private function videoChapters( StepDTO $step ): array {
		$raw = is_array( $step->payload['chapters'] ?? null ) ? $step->payload['chapters'] : array();

		$chapters = array();
		foreach ( $raw as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$chapters[] = array(
				't'     => max( 0, (int) ( $row['t'] ?? 0 ) ),
				'title' => (string) ( $row['title'] ?? '' ),
			);
		}

		return $chapters;
	}

	/**
	 * Вложения-конспекты видео-шага: карточки для скачивания.
	 *
	 * @return array<int, array{id:int, title:string, url:string, ext:string, size:string}>
	 */
	private function videoAttachments( StepDTO $step ): array {
		$ids = is_array( $step->payload['attachments'] ?? null ) ? $step->payload['attachments'] : array();

		$attachments = array();
		foreach ( $ids as $id ) {
			$id  = (int) $id;
			$url = $id > 0 ? (string) wp_get_attachment_url( $id ) : '';
			if ( '' === $url ) {
				continue;
			}

			$path  = (string) wp_parse_url( $url, PHP_URL_PATH );
			$title = get_the_title( $id );
			$file  = get_attached_file( $id );
			$size  = ( $file && file_exists( $file ) ) ? size_format( (int) filesize( $file ) ) : '';

			$attachments[] = array(
				'id'    => $id,
				'title' => '' !== $title ? $title : basename( $path ),
				'url'   => $url,
				'ext'   => strtoupper( pathinfo( $path, PATHINFO_EXTENSION ) ),
				'size'  => (string) $size,
			);
		}

		return $attachments;
	}

	/** URL видео-шага. */
	private function resolveVideoUrl( StepDTO $step ): string {
		return (string) ( $step->payload['url'] ?? '' );
	}
}
