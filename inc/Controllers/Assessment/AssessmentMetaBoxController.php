<?php

declare( strict_types=1 );

namespace Inc\Controllers\Assessment;

use Inc\Contracts\ServiceInterface;
use Inc\Core\BaseController;
use Inc\Enums\Assessment\AssessmentKind;
use Inc\Enums\Wp\Nonce;
use Inc\Enums\Wp\PostMetaName;
use Inc\Managers\Assessment\AssessmentManager;
use Inc\Managers\Wp\MetaBoxManager;
use Inc\Managers\Wp\PostManager;
use Inc\MetaBoxes\Templates\AssessmentTemplate;
use Inc\Registrars\MetaBoxRegistrar;
use Inc\Repositories\OptionsRepositories\SubjectRepository;
use Inc\Services\Assessment\AssessmentKindGuard;
use Inc\Services\Assessment\AssessmentSlugService;
use Inc\Services\Exam\ExamFormatRegistry;
use Inc\Services\Exam\HybridExamVariant;
use Inc\Services\Subject\PostTypeResolver;
use Inc\Services\Task\TaskBundleService;
use Inc\Services\Task\TaskPublishGuard;
use Inc\Shared\Traits\Authorizer;
use Inc\Shared\Traits\Sanitizer;
use Inc\Shared\Traits\TemplateRenderer;
use Inc\Shared\Traits\TidiesCoreMetaBoxes;

/**
 * Class AssessmentMetaBoxController
 *
 * Регистрирует, рендерит и сохраняет метабокс контрольной для всех CPT {key}_assessments.
 *
 * @package Inc\Controllers
 */
class AssessmentMetaBoxController extends BaseController implements ServiceInterface {

	use TemplateRenderer;

	use Authorizer, Sanitizer, TidiesCoreMetaBoxes;

	/**
	 * WP filter: доменная ошибка публикации от модулей (`?string` — текст ошибки,
	 * `null` — всё в порядке). Ядро о модулях не знает: публичные экзамены, например,
	 * требуют год. Аргументы: `$error`, `int $postId`, `array $postedMeta`.
	 */
	public const PUBLISH_ERROR_FILTER = 'fs_lms_assessment_publish_error';

	/** Префикс транзиента предупреждения «вид «экзамен» недоступен» (по пользователю, как у ошибок публикации). */
	private const KIND_BLOCKED_PREFIX = 'fs_lms_assessment_kind_blocked_';

	/**
	 * Поля метабокса «Настройки контрольной» — видим только для `AssessmentKind::Control`
	 * (`! kind->isStation()`), см. .docs/Tasks.md «тип экзамена — отдельный метабокс».
	 */
	private const SETTINGS_FIELD_IDS = array( 'time_limit_minutes', 'max_attempts', 'pass_score', 'intro_html' );

	public function __construct(
		private readonly SubjectRepository    $subjects,
		private readonly MetaBoxRegistrar     $registrar,
		private readonly MetaBoxManager       $metaBoxManager,
		private readonly AssessmentTemplate   $template,
		private readonly PostManager          $postManager,
		private readonly AssessmentManager    $assessmentManager,
		private readonly TaskPublishGuard     $guard,
		private readonly TaskBundleService    $bundles,
		private readonly AssessmentSlugService $slugs,
		private readonly ExamFormatRegistry   $formats,
		private readonly AssessmentKindGuard  $kindGuard,
		private readonly ?HybridExamVariant $hybridExam = null,
	) {
		parent::__construct();
	}

	public function register(): void {
		add_action( 'add_meta_boxes', array( $this, 'handleAddMetaBoxes' ) );
		add_action( 'add_meta_boxes', array( $this, 'handleTidyMetaBoxes' ), 20 );
		add_action( 'save_post', array( $this, 'handleAssessmentSave' ) );
		// Адрес экзамена — его ID, а не название (кириллица в ссылке): ID известен только после вставки.
		add_action( 'wp_after_insert_post', array( $this, 'handleAssessmentSlug' ), 10, 2 );
		// Проверяем название и состав гибридного экзамена до публикации (draft + notice).
		add_filter( 'wp_insert_post_data', array( $this, 'validateAssessmentTitle' ), 10, 2 );
		add_action( 'admin_notices', array( $this, 'showPublishError' ) );
	}

	/**
	 * Проверяет готовность работы к публикации (`wp_insert_post_data`).
	 *
	 * @param array<string, mixed> $data
	 * @param array<string, mixed> $postarr
	 *
	 * @return array<string, mixed>
	 */
	public function validateAssessmentTitle( array $data, array $postarr ): array {
		if ( ! PostTypeResolver::isAssessmentPostType( $data['post_type'] ?? '' ) ) {
			return $data;
		}

		$postId = (int) ( $postarr['ID'] ?? 0 );

		return $this->guard->enforce(
			$data,
			'fs_lms_assessment_publish_error_',
			'Укажите название контрольной.',
			fn(): ?string => $this->resolvePublishError( $postId )
		);
	}

	/** Проверка состава гибридного экзамена и ошибок от модулей с учётом присланной формы. */
	private function resolvePublishError( int $postId ): ?string {
		if ( $postId <= 0 ) {
			return null;
		}

		$posted = $this->unslashArray( PostMetaName::Meta->value );
		$assessment = $this->assessmentManager->get( $postId );
		if ( null !== $assessment ) {
			$kind = $assessment->kind;
			// wp_insert_post_data срабатывает раньше save_post: учитываем
			// выбранный в форме тип, используя тот же гейт, что при сохранении.
			if ( isset( $posted['kind'] ) && is_string( $posted['kind'] ) ) {
				$requested = AssessmentKind::fromValueOrDefault( sanitize_key( $posted['kind'] ) );
				$allowed = array_column( $this->formats->optionsForSubject( $assessment->subjectKey, $kind ), 'value' );
				if ( $requested !== $kind && in_array( $requested->value, $allowed, true ) ) {
					$kind = $this->kindGuard->allowedKind( $postId, $requested );
				}
			}
			if ( $kind->isHybridExam() ) {
				if ( null === $this->hybridExam ) {
					return 'Проверка состава экзамена недоступна.';
				}
				try {
					$this->hybridExam->tasks( $assessment, false, $kind );
				} catch ( \InvalidArgumentException $error ) {
					return $error->getMessage();
				}
			}
		}

		$error = apply_filters( self::PUBLISH_ERROR_FILTER, null, $postId, $posted );

		return is_string( $error ) && '' !== $error ? $error : null;
	}

	/** Выводит отложенную ошибку публикации контрольной на экране редактирования. */
	public function showPublishError(): void {
		$screen = get_current_screen();
		if ( ! $screen || ! PostTypeResolver::isAssessmentPostType( $screen->post_type ) ) {
			return;
		}
		$this->guard->renderDeferredError( 'fs_lms_assessment_publish_error_', __( 'Невозможно опубликовать экзамен или контрольную', 'fs-lms' ) );
		$this->guard->renderDeferredWarning( self::KIND_BLOCKED_PREFIX, __( 'Вид работы не изменён', 'fs-lms' ) );
	}


	public function handleAddMetaBoxes(): void {
		$all_subjects = $this->subjects->readAll();
		if ( empty( $all_subjects ) ) {
			return;
		}

		$assessment_post_types = array_map(
			static fn( $subject ) => PostTypeResolver::assessments( $subject->key ),
			$all_subjects
		);

		// Порядок регистрации = порядок на экране (все 'high', WP сохраняет очередь
		// внутри одного приоритета): тип экзамена — первым, от него зависит второй
		// (settings — только Control; для станций ЕГЭ/ОГЭ эти поля приходят из
		// StationExamConfig, см. handleAssessmentSave()).
		$this->registrar->add(
			'fs_lms_assessment_kind',
			'Тип экзамена',
			array( $this, 'renderKindContent' ),
			$assessment_post_types
		)->register();

		$this->registrar->add(
			'fs_lms_assessment_settings',
			'Настройки контрольной',
			array( $this, 'renderSettingsContent' ),
			$assessment_post_types
		)->register();

		$this->registrar->add(
			'fs_lms_assessment_station',
			'Экраны и доступ',
			array( $this, 'renderStationContent' ),
			$assessment_post_types
		)->register();

		$this->registrar->add(
			'fs_lms_assessment_builder',
			'Конструктор контрольной',
			array( $this, 'renderBuilderContent' ),
			$assessment_post_types
		)->register();
	}

	/** Слаг экзамена = ID ({@see AssessmentSlugService}); срабатывает после сохранения поста и его меты. */
	public function handleAssessmentSlug( int $postId, \WP_Post $post ): void {
		$this->slugs->ensure( $post );
	}

	public function handleTidyMetaBoxes(): void {
		$screen = get_current_screen();
		if ( $screen && PostTypeResolver::isAssessmentPostType( $screen->post_type ) ) {
			$this->tidyCoreMetaBoxes( $screen->post_type );
		}
	}

	/**
	 * «Тип экзамена» — только поле `kind`, единственный держатель nonce'а формы
	 * (остальные два метабокса ниже его не дублируют — один nonce на форму).
	 */
	public function renderKindContent( \WP_Post $post ): void {
		wp_nonce_field( Nonce::SaveMeta->value, 'fs_lms_meta_nonce' );
		$values = $this->postManager->taskMeta( $post->ID );
		$subject = PostTypeResolver::subjectFromAssessmentPostType( $post->post_type );
		$current = AssessmentKind::fromValueOrDefault( (string) ( $values['kind'] ?? '' ) );
		$values['kind'] = array( 'value' => $current->value, 'options' => $this->formats->optionsForSubject( $subject, $current ) );
		$this->render( 'admin/metaboxes/fields-subset', array(
			'wrapper_class' => 'fs-lms-assessment-kind',
			'post'          => $post,
			'template'      => $this->template,
			'values'        => $values,
			'field_ids'     => array( 'kind' ),
		) );
	}

	/**
	 * «Настройки контрольной» — весь контейнер видим только для `AssessmentKind::Control`
	 * (JS: `assessment-builder.js::toggleKindFields()`); для станций (ЕГЭ/ОГЭ) эти четыре
	 * поля всё равно не редактируются — приходят из `StationExamConfig`.
	 */
	public function renderSettingsContent( \WP_Post $post ): void {
		$this->render( 'admin/metaboxes/fields-subset', array(
			'wrapper_class' => 'fs-lms-assessment-settings',
			'post'          => $post,
			'template'      => $this->template,
			'values'        => $this->postManager->taskMeta( $post->ID ),
			'field_ids'     => self::SETTINGS_FIELD_IDS,
		) );
	}

	/**
	 * «Экраны и доступ» — только для станции ЕГЭ (JS: `assessment-builder.js::toggleKindFields()`
	 * скрывает весь бокс для остальных видов). Состав — флажок ядра плюс поля модулей
	 * ({@see AssessmentTemplate::FIELDS_FILTER}).
	 */
	public function renderStationContent( \WP_Post $post ): void {
		$this->render( 'admin/metaboxes/fields-subset', array(
			'wrapper_class' => 'fs-lms-assessment-station',
			'post'          => $post,
			'template'      => $this->template,
			'values'        => $this->postManager->taskMeta( $post->ID ),
			'field_ids'     => $this->template->stationFieldIds(),
		) );
	}

	public function renderBuilderContent( \WP_Post $post ): void {
		// Тот же гейт, что открывает станцию вхолостую по прямой ссылке
		// (AssessmentAccessPolicy::canPreview()) — прямой путь из конструктора,
		// без необходимости знать пермалинк контрольной или её текущий статус.
		printf(
			'<p class="fs-lms-assessment-preview"><a class="button" href="%s" target="_blank" rel="noopener">Предпросмотр ↗</a></p>',
			esc_url( (string) get_preview_post_link( $post ) )
		);

		$subject     = PostTypeResolver::subjectFromAssessmentPostType( $post->post_type );
		$assessment  = $this->assessmentManager->get( $post->ID );
		$task_ids    = null !== $assessment ? $assessment->taskIds : array();
		$task_points = null !== $assessment ? $assessment->taskPoints : array();

		// Число позиций — из реестра форматов модуля EgeComputer (авторитетный источник).
		// Фолбэк на термы — только если формат не задан (модуль выключен).
		// Для каждого kind: если формат найден — его unitCount, иначе прежнее поведение.
		$ege_slots_by_kind = array();
		$maxima_by_kind = array();
		foreach ( $this->formats->optionsForSubject( $subject, $assessment?->kind ) as $option ) {
			$kind = AssessmentKind::from( $option['value'] );
			if ( $kind->isHybridExam() ) {
				try {
					$maxima_by_kind[ $kind->value ] = $this->formats->hybridStructure( $kind, $subject )['maxima'];
					$ege_slots_by_kind[ $kind->value ] = count( $maxima_by_kind[ $kind->value ] );
				} catch ( \InvalidArgumentException ) {
					// Historical work with a retired configuration remains visible.
				}
				continue;
			}
			if ( ! $kind->isStation() ) {
				continue;
			}
			$unitCount = $this->formats->unitCount( $kind );
			if ( $unitCount > 0 ) {
				$ege_slots_by_kind[ $kind->value ] = $unitCount;
			} else {
				// Фолбэк: модуль отключен или формат не зарегистрирован.
				if ( AssessmentKind::EgeComputer === $kind ) {
					$ege_slots_by_kind[ $kind->value ] = (int) wp_count_terms( array(
						'taxonomy'   => $subject . '_task_number',
						'hide_empty' => false,
					) );
				} elseif ( AssessmentKind::OgeComputer === $kind ) {
					$ege_slots_by_kind[ $kind->value ] = 16;
				}
			}
		}


		// Раскладка по позициям: сохранённая; иначе (экзамен сохранён до её появления)
		// задания встают на позицию своего номера, а связка 19-21 разворачивается в три слота.
		$slot_total = null !== $assessment ? (int) ( $ege_slots_by_kind[ $assessment->kind->value ] ?? 0 ) : 0;
		$layout     = $this->assessmentManager->slotLayout( $post->ID );
		if ( array() === $layout ) {
			$layout = $slot_total > 0
				? $this->layoutByPosition( $task_ids, $assessment->taskNumbers, $subject, $slot_total )
				: $task_ids;
		}

		$steps = array();
		foreach ( $layout as $i => $id ) {
			$id      = (int) $id;
			$steps[] = array(
				'key'     => 'slot_' . $i,
				'type'    => 'task',
				'payload' => array( 'ref' => $id > 0 ? $id : 0 ),
				'_title'  => $id > 0 ? get_the_title( $id ) : '',
			);
		}
		$json        = wp_json_encode( $steps, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT );
		$points_json = wp_json_encode( $task_points, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT );

		$ege_slots_json = wp_json_encode( $ege_slots_by_kind );

		$ege_kinds_json = wp_json_encode( AssessmentKind::weightedScoreValues() );

		$this->render( 'admin/metaboxes/builder-shell', array(
			'root_class' => 'fs-lms-assessment-builder',
			'data'       => array(
				'assessment-id'         => $post->ID,
				'subject'               => $subject,
				'ege-slots'             => $ege_slots_json ?: '{}',
				'ege-kinds'             => $ege_kinds_json ?: '[]',
				'hybrid-maxima'         => wp_json_encode( $maxima_by_kind ) ?: '{}',
				'task-points'           => $points_json ?: '{}',
			),
			'json'       => (string) $json,
		) );
	}

	/**
	 * Раскладка заданий по позициям экзамена (слот i = номер i+1) для экзамена, у которого
	 * сохранённой раскладки ещё нет. Задание встаёт на позицию своего номера (терм
	 * `{subject}_task_number` либо ручной номер банковского задания); связка 19-21
	 * (parent) заменяется тремя детьми на их номерах — раньше в слоте оставался parent,
	 * и №20/№21 не появлялись. Не нашедшее места — в первый свободный слот.
	 *
	 * @param int[]                $taskIds     Плотный список заданий экзамена
	 * @param array<int, string>   $taskNumbers Снапшот номеров банковских заданий (task_id => номер)
	 * @param string               $subject     Ключ предмета
	 * @param int                  $total       Число позиций экзамена
	 *
	 * @return int[] Раскладка длиной не меньше $total; 0 — пустая позиция
	 */
	private function layoutByPosition( array $taskIds, array $taskNumbers, string $subject, int $total ): array {
		// Связки → дети с их номерами (позиции 19/20/21).
		$entries = array();
		foreach ( $taskIds as $id ) {
			$id       = (int) $id;
			$children = $this->bundles->childrenSummary( $id );
			if ( array() === $children ) {
				$entries[] = array( 'id' => $id, 'number' => $this->positionOf( $id, $taskNumbers, $subject ) );
				continue;
			}
			foreach ( $children as $child ) {
				$entries[] = array( 'id' => (int) $child['id'], 'number' => (int) $child['number'] );
			}
		}

		$layout   = array_fill( 0, $total, 0 );
		$leftover = array();
		foreach ( $entries as $entry ) {
			$index = $entry['number'] - 1;
			if ( $index >= 0 && $index < $total && 0 === $layout[ $index ] ) {
				$layout[ $index ] = $entry['id'];
			} else {
				$leftover[] = $entry['id'];
			}
		}

		foreach ( $leftover as $id ) {
			$free = array_search( 0, $layout, true );
			if ( false === $free ) {
				$layout[] = $id;
			} else {
				$layout[ $free ] = $id;
			}
		}

		return $layout;
	}

	/** Номер позиции задания: терм таксономии номеров, иначе ручной номер банковского; 0 — неизвестен. */
	private function positionOf( int $taskId, array $taskNumbers, string $subject ): int {
		$terms = wp_get_post_terms( $taskId, $subject . '_task_number', array( 'fields' => 'names' ) );
		if ( ! is_wp_error( $terms ) && ! empty( $terms ) ) {
			return (int) $terms[0];
		}

		return (int) ( $taskNumbers[ $taskId ] ?? 0 );
	}

	public function handleAssessmentSave( int $post_id ): void {
		if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) {
			return;
		}

		$post = get_post( $post_id );
		if ( ! $post || ! PostTypeResolver::isAssessmentPostType( $post->post_type ) ) {
			return;
		}

		if ( ! $this->authorizePostSave( Nonce::SaveMeta, $post_id ) ) {
			return;
		}

		$data = $this->unslashArray( PostMetaName::Meta->value );

		// Станции (ЕГЭ/ОГЭ) имитируют реальный экзамен — время, лимит попыток и
		// вступительный текст больше не редактируются автором конкретной работы,
		// приходят из module-level StationExamConfig (см.
		// AssessmentManager::STATION_SETTINGS_FILTER, .docs/Tasks.md §3.2). Даже если
		// что-то из этого пришло в $_POST — не сохраняем.
		$kind           = sanitize_key( $data['kind'] ?? '' );
		$requestedKind  = AssessmentKind::fromValueOrDefault( $kind );
		$current = $this->assessmentManager->get( $post_id )?->kind ?? AssessmentKind::Control;
		$subject = PostTypeResolver::subjectFromAssessmentPostType( $post->post_type );
		$allowed = array_column( $this->formats->optionsForSubject( $subject, $current ), 'value' );
		$assessmentKind = in_array( $requestedKind->value, $allowed, true )
			? $this->kindGuard->allowedKind( $post_id, $requestedKind ) : $current;
		if ( $assessmentKind !== $requestedKind ) {
			// Работа уже стоит в уроке контрольной — станцией (вне курса) ей не стать; прежний вид остаётся.
			$kind         = $assessmentKind->value;
			$data['kind'] = $kind;
			$this->guard->warn( self::KIND_BLOCKED_PREFIX, AssessmentKindGuard::BLOCKED_MESSAGE );
		}
		if ( $assessmentKind->isExam() ) {
			foreach ( [ 'time_limit_minutes', 'max_attempts', 'pass_score', 'intro_html' ] as $stationField ) {
				unset( $data[ $stationField ] );
			}
		}

		// score_map (перевод первичного балла во вторичный, SecondaryScoreService) —
		// для станций (ЕГЭ/ОГЭ) шкала берётся из module-level StationExamConfig
		// (KegeScaleConfig/OgeScaleConfig) и безусловно переопределяет значение из
		// меты при каждом чтении (EgeComputerModule::applyStationSettings()); у
		// Control поле не читается вовсе. Значит мета-версия мертва в обоих
		// случаях — никогда не сохраняем её, даже если пришла в $_POST.
		unset( $data['score_map'] );

		$this->metaBoxManager->saveFieldsMerge(
			$post_id,
			PostMetaName::Meta->value,
			$data,
			$this->template->get_fields()
		);

		// Плоский ключ для фильтрации в list table.
		if ( '' !== $kind ) {
			$this->postManager->updateMeta( $post_id, PostMetaName::AssessmentKind->value, $kind );
		}
	}
}
