<?php

declare( strict_types=1 );

namespace Inc\Core\Assets;

use Inc\Core\BaseController;
use Inc\Enums\Access\Capability;
use Inc\Enums\Wp\AjaxHook;
use Inc\Enums\Wp\Nonce;
use Inc\Services\Profile\ProfileViewResolver;

/**
 * Class BundleLoader
 *
 * Общие примитивы подключения ассетов + изолированные SPA-бандлы
 * (profile / player / assessment / kege): шрифт интерфейса, MathJax,
 * скелет style+script+localize.
 *
 * Выделен из Core\Enqueue (Т14.4). Правило «wp_localize_script — только в слое
 * Core/Assets» сохраняется: все вызовы живут здесь, в AdminAssets и FrontendAssets.
 *
 * @package Inc\Core\Assets
 */
class BundleLoader extends BaseController {

	public function __construct(
		private readonly ProfileViewResolver $profileResolver,
	) {
		parent::__construct();
	}

	/**
	 * Шрифты плагина — один файл на все бандлы: Ubuntu ($font-ui), JetBrains
	 * Mono ($font-mono), Roboto (станция КЕГЭ). См. src/scss/fonts/fonts.scss.
	 *
	 * 152-ФЗ (2026-09-29): отдаются с домена сайта, а не с Google Fonts — IP
	 * посетителя не уходит за границу. @font-face без обращения к семейству
	 * файлы не качает, поэтому Roboto на страницах без станции не грузится.
	 *
	 * @return void
	 */
	public function enqueueUiFont(): void {
		wp_enqueue_style(
			'fs-lms-fonts',
			$this->url( 'assets/css/fonts.min.css' ),
			array(),
			filemtime( $this->path( 'assets/css/fonts.min.css' ) )
		);
	}

	/**
	 * Единый скелет подключения изолированного бандла: style + script + localize.
	 * Дедуп почти одинаковых блоков (profile/player/assessment/kege) — Р2.6.
	 * Хендлы фиксированы паттерном `fs-lms-{$slug}-style` / `fs-lms-{$slug}-script`.
	 *
	 * @param string               $slug    базовое имя файлов и хендлов (profile/player/…)
	 * @param string               $varName имя window-переменной для wp_localize_script
	 * @param array<string, mixed> $data    данные локализации
	 * @param string[]             $deps    зависимости скрипта (напр. ['jquery'])
	 *
	 * @return void
	 */
	public function enqueueBundle( string $slug, string $varName, array $data, array $deps = array() ): void {
		// Изолированные SPA (кабинет, плеер, контрольная, станция) рендерятся на
		// bare-шелле без общего фронт-стека — шрифт интерфейса подключаем здесь.
		$this->enqueueUiFont();

		wp_enqueue_style(
			"fs-lms-{$slug}-style",
			$this->url( "assets/css/{$slug}.min.css" ),
			array(),
			filemtime( $this->path( "assets/css/{$slug}.min.css" ) )
		);

		wp_enqueue_script(
			"fs-lms-{$slug}-script",
			$this->url( "assets/js/{$slug}.min.js" ),
			$deps,
			filemtime( $this->path( "assets/js/{$slug}.min.js" ) ),
			true
		);

		wp_localize_script( "fs-lms-{$slug}-script", $varName, $data );
	}

	/**
	 * MathJax v3 (tex-chtml) + инлайн-конфиг делимитеров \(…\)/\[…\]. Общий для
	 * плеера, контрольной и станции КЕГЭ (Р2.6).
	 *
	 * @return void
	 */
	public function enqueueMathJax(): void {
		wp_enqueue_script(
			'fs-lms-mathjax',
			'https://cdn.jsdelivr.net/npm/mathjax@3/es5/tex-chtml.js',
			array(),
			null,
			true
		);
		wp_add_inline_script(
			'fs-lms-mathjax',
			'window.MathJax = { tex: { inlineMath: [["\\\\(", "\\\\)"]], displayMath: [["\\\\[", "\\\\]"]] } };',
			'before'
		);
	}

	/**
	 * Подключение изолированного бандла личного кабинета (/profile/).
	 *
	 * Грузит profile.min.css/js, MathJax и локализует window.fsProfile
	 * (роль → состав кабинета + режим доступа) через ProfileViewResolver.
	 *
	 * @return void
	 */
	public function enqueueProfile(): void {
		$config = $this->profileResolver->jsConfig( get_current_user_id() );
		if ( isset( $config['zones']['methodist'] ) || isset( $config['scheduleAuthor'] ) ) {
			$lectureStyle = add_query_arg( 'ver', (string) filemtime( $this->path( 'assets/css/lecture-content.min.css' ) ), $this->url( 'assets/css/lecture-content.min.css' ) );
			if ( isset( $config['zones']['methodist'] ) ) {
				$config['zones']['methodist']['lectureStyle'] = $lectureStyle;
			}
			if ( isset( $config['scheduleAuthor'] ) ) {
				$config['scheduleAuthor']['lectureStyle'] = $lectureStyle;
			}
			wp_enqueue_editor();
			if ( current_user_can( Capability::UploadFiles->value ) && ! did_action( 'wp_enqueue_media' ) ) {
				wp_enqueue_media();
			}
		}
		$this->enqueueBundle( 'profile', 'fsProfile', $config, ( isset( $config['zones']['manage']['groups'] ) || isset( $config['zones']['manage']['users'] ) ) ? array( 'jquery' ) : array() );
		$this->enqueueMathJax();
	}

	/**
	 * Подключение изолированного бандла плеера курса (Эпик 14, D18).
	 *
	 * Грузит только player.min.css/js + MathJax и локализует fs_lms_player_vars.
	 * Общий для двух маршрутов, оба взводят фильтр `fs_lms_is_player_route`
	 * перед рендером player.php: LessonPlayerController (маршрут плеера + ?gl=, ученик)
	 * и CoursePreviewController (/course-preview/?course=, Фаза 5 — предпросмотр
	 * для преподавателя/офиса/автора, без ученика и сохранения прогресса).
	 *
	 * @return void
	 */
	public function enqueuePlayer(): void {
		// Ссылку на запись занятия правит преподаватель прямо в шаге «Трансляция»
		// (Tasks.md З1): токен и экшен — только тем, у кого есть право на КТП.
		$canTeach = current_user_can( Capability::ManageLmsTeaching->value );

		$this->enqueueBundle(
			'player',
			'fs_lms_player_vars',
			array(
				'ajax_url' => admin_url( 'admin-ajax.php' ),
				'actions'  => array(
					'markStep'          => AjaxHook::MarkStepProgress->jsAction(),
					'submitBatchWork'   => AjaxHook::SubmitBatchWork->jsAction(),
					'preparePractice' => AjaxHook::PreparePractice->jsAction(),
					'submitPracticeTask' => AjaxHook::SubmitPracticeTask->jsAction(),
					'savePracticeCode' => AjaxHook::SavePracticeCode->jsAction(),
					'checkWorkTask'     => AjaxHook::CheckWorkTask->jsAction(),
					// #5: dry-run проверка в предпросмотре (гейт canPreviewMaterial в коллбеке).
					'previewCheckTask'       => AjaxHook::PreviewCheckTask->jsAction(),
					'previewCheckWork'       => AjaxHook::PreviewCheckWork->jsAction(),
					'previewCheckAssessment' => AjaxHook::PreviewCheckAssessment->jsAction(),
					// Журнал «Ошибки»: сбой, которого сервер не видел (ответ не JSON, нет сети).
					'reportClientError'      => AjaxHook::ReportClientError->jsAction(),
					'setRecording'           => $canTeach ? AjaxHook::SetRecordingUrl->jsAction() : '',
					// Открытие записи занятия учеником/родителем — в ленту «Активность» преподавателя.
					'logActivity'            => AjaxHook::LogLearnerActivity->jsAction(),
				),
				'nonces'   => array(
					'markStep'          => Nonce::MarkStepProgress->create(),
					'submitBatchWork'   => Nonce::SubmitBatchWork->create(),
					'previewSolve'      => Nonce::PreviewSolve->create(),
					'reportClientError' => Nonce::ReportClientError->create(),
					'setRecording'      => $canTeach ? Nonce::SaveSchedule->create() : '',
					'logActivity'       => Nonce::LearnerActivity->create(),
				),
			)
		);

		$this->enqueueMathJax();
	}

	/**
	 * Переменные попытки контрольной/экзамена — ЕДИНСТВЕННЫЙ провайдер
	 * (Т14.4: дедуп enqueue_assessment_assets ↔ assessmentVars из Enqueue).
	 * Используется и bare-шелл-бандлом (enqueueAssessment), и старым
	 * frontend-стеком модульных скинов (FrontendAssets).
	 *
	 * @return array<string, mixed>
	 */
	public function assessmentVars(): array {
		return array(
			'ajax_url' => admin_url( 'admin-ajax.php' ),
			'actions'  => array(
				'startAttempt'      => AjaxHook::StartAttempt->jsAction(),
				'saveAttemptAnswer' => AjaxHook::SaveAttemptAnswer->jsAction(),
				'submitAttempt'     => AjaxHook::SubmitAttempt->jsAction(),
				'getAttemptResult'  => AjaxHook::GetAttemptResult->jsAction(),
				// Эпик 13 (D16): двухшаговая загрузка файла ответа («Развёрнутый ответ»).
				'uploadAnswerFile'  => AjaxHook::UploadAnswerFile->jsAction(),
				// T-preview-4: результат предпросмотра générique-контрольной (без попытки в БД).
				'previewResult'     => AjaxHook::PreviewAttemptResult->jsAction(),
			),
			'nonces'   => array(
				'startAttempt'     => Nonce::StartAttempt->create(),
				'submitAttempt'    => Nonce::SubmitAttempt->create(),
				'uploadAnswerFile' => Nonce::UploadAnswerFile->create(),
			),
		);
	}

	/**
	 * Подключение изолированного бандла страницы контрольной/экзамена (Эпик 15,
	 * T15.1/T15.2) — bare-шелл на токенах плеера, без темы сайта. Взводится
	 * только для дефолтного рендерера `AssessmentPageController` (см. ROUTE_FILTER);
	 * модульные скины (EgeComputer и т.п.) остаются на старом frontend-стеке —
	 * см. FrontendAssets::localizations().
	 *
	 * @return void
	 */
	public function enqueueAssessment(): void {
		$this->enqueueBundle( 'assessment', 'fs_lms_assessment_vars', $this->assessmentVars() );

		$this->enqueueMathJax();
	}

	/**
	 * WP filter: имя AJAX-экшена листа ответов предпросмотра КЕГЭ. Модульный
	 * `PreviewResultCallbacks::ACTION` живёт вне core `AjaxHook` (изоляция модуля —
	 * см. CLAUDE.md), поэтому публикуется ядру фильтром, а не импортом класса
	 * модуля сюда. Пустая строка — модуль выключен/удалён: кнопка «Завершить
	 * экзамен» в предпросмотре просто не сможет посчитать лист (JS это не ломает,
	 * запрос уйдёт на пустой action и получит -1 от admin-ajax.php).
	 */
	public const KEGE_PREVIEW_RESULT_FILTER = 'fs_lms_kege_preview_result_action';

	/**
	 * WP filter: имя AJAX-экшена листа ответов публичного экзамена (модуль
	 * PublicExams) — публикуется ядру тем же приёмом, что и предпросмотр.
	 */
	public const KEGE_PUBLIC_RESULT_FILTER = 'fs_lms_kege_public_result_action';

	/**
	 * WP filter: имя AJAX-экшена архива «Скачать все файлы» станции (модуль
	 * EgeComputer) — публикуется ядру тем же приёмом, что и лист предпросмотра.
	 */
	public const KEGE_FILES_ZIP_FILTER = 'fs_lms_kege_files_zip_action';

	/**
	 * Подключение изолированного бандла станции КЕГЭ (T15.10) — bare-документ
	 * на токенах плеера, свой JS/CSS. Модуль EgeComputer (опциональный, см.
	 * inc/Modules/EgeComputer/) взводит fs_lms_is_kege_route в
	 * AssessmentPageController; ядро о модуле не знает, только читает фильтр.
	 *
	 * @return void
	 */
	public function enqueueKege(): void {
		$this->enqueueBundle(
			'kege',
			'fs_lms_kege_vars',
			array(
				'ajax_url' => admin_url( 'admin-ajax.php' ),
				'actions'  => array(
					'startAttempt'      => AjaxHook::StartAttempt->jsAction(),
					'saveAttemptAnswer' => AjaxHook::SaveAttemptAnswer->jsAction(),
					'submitAttempt'     => AjaxHook::SubmitAttempt->jsAction(),
					'getAttemptResult'  => AjaxHook::GetAttemptResult->jsAction(),
					// Технические события станции (закрыта вкладка, сбой сохранения) — в журнал «Экзамены».
					'logExamClientEvent' => AjaxHook::LogExamClientEvent->jsAction(),
					// Задания 13-16 ОГЭ («Развёрнутый ответ») — двухшаговая загрузка
					// файла ответа (kege-exam.js, тот же контракт, что и générique
					// file_answer_task в assessmentVars() выше). Без этой пары ключей
					// kegeVars.actions.uploadAnswerFile пуст, и JS молча выходит из
					// обработчика выбора файла ДО первого запроса — не баг сервера,
					// файл вообще не пытался никуда уйти.
					'uploadAnswerFile'  => AjaxHook::UploadAnswerFile->jsAction(),
					'previewResult'     => (string) apply_filters( self::KEGE_PREVIEW_RESULT_FILTER, '' ),
					// Публичный экзамен: тот же лист, но для любого посетителя (модуль PublicExams).
					'publicResult'      => (string) apply_filters( self::KEGE_PUBLIC_RESULT_FILTER, '' ),
					// «Скачать все файлы» одним ZIP (модуль EgeComputer).
					'filesZip'          => (string) apply_filters( self::KEGE_FILES_ZIP_FILTER, '' ),
					// Гость экзамена: «Завершить сессию» на последнем экране — отзыв гостевой сессии и переход на главную.
					'endGuestSession'   => AjaxHook::EndExamGuestSession->jsAction(),
				),
				'nonces'   => array(
					'startAttempt'     => Nonce::StartAttempt->create(),
					'submitAttempt'    => Nonce::SubmitAttempt->create(),
					'uploadAnswerFile' => Nonce::UploadAnswerFile->create(),
					'endGuestSession'  => Nonce::ExamGuest->create(),
				),
			),
			array( 'jquery' )
		);

		$this->enqueueMathJax();
	}
}
