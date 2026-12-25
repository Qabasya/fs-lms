<?php

declare( strict_types=1 );

namespace Inc;

use Inc\Contracts\ServiceInterface;
use Inc\Enums\Settings\OptionName;
use Inc\Modules\AdSync\AdSyncModule;
use Inc\Modules\ArticleBlocks\ArticleBlocksModule;
use Inc\Modules\DaData\DaDataModule;
use Inc\Modules\EgeComputer\EgeComputerModule;
use Inc\Modules\PublicExams\PublicExamsModule;
use Inc\Modules\SmartCaptcha\SmartCaptchaModule;
use Inc\Modules\VideoLibrary\VideoLibraryModule;
use Inc\Controllers\Enrollment\ApplicationController;
use Inc\Controllers\Pages\ApplyPageController;
use Inc\Controllers\Person\ConsentController;
use Inc\Controllers\System\CronController;
use Inc\Controllers\System\AdminController;
use Inc\Controllers\System\AdminFooterModalsController;
use Inc\Controllers\System\MediaUploadController;
use Inc\Controllers\System\ModulesDashboardController;
use Inc\Controllers\System\PageCacheController;
use Inc\Controllers\Task\BoilerplateController;
use Inc\Controllers\Task\LegacyTaskImportController;
use Inc\Controllers\Task\TaskBulkEditController;
use Inc\Controllers\Enrollment\EnrollmentController;
use Inc\Controllers\Lead\LeadController;
use Inc\Controllers\Enrollment\ManageUsersController;
use Inc\Controllers\System\ManageOperationalController;
use Inc\Controllers\Course\LessonController;
use Inc\Controllers\Course\LessonMetaBoxController;
use Inc\Controllers\Course\WorkController;
use Inc\Controllers\Course\WorkMetaBoxController;
use Inc\Controllers\Course\CourseBuilderController;
use Inc\Controllers\Course\CourseController;
use Inc\Controllers\Course\CourseMetaBoxController;
use Inc\Controllers\Assessment\AssessmentMetaBoxController;
use Inc\Controllers\Course\BankChromeController;
use Inc\Controllers\Course\BankListTableController;
use Inc\Controllers\Course\BankRowActionsController;
use Inc\Controllers\Course\LearningMenuController;
use Inc\Controllers\Subject\ContentDeletionGuard;
use Inc\Controllers\Problems\ProblemsController;
use Inc\Controllers\Task\MetaBoxController;
use Inc\Controllers\Person\AuthPageController;
use Inc\Controllers\Person\LmsSessionController;
use Inc\Controllers\Person\LoginGuardController;
use Inc\Controllers\Person\UserEnumerationController;
use Inc\Controllers\Person\PresenceController;
use Inc\Controllers\Person\PiiController;
use Inc\Controllers\Person\ProfileController;
use Inc\Controllers\Enrollment\ExpulsionController;
use Inc\Controllers\Enrollment\RecoveryController;
use Inc\Controllers\Group\StudentGroupController;
use Inc\Controllers\Subject\SubjectController;
use Inc\Controllers\Task\TaskRevisionController;
use Inc\Controllers\Task\TaskCreationController;
use Inc\Controllers\Task\TaskEditorButtonsController;
use Inc\Controllers\Pages\AllTasksPageController;
use Inc\Controllers\Article\ArticleMetaBoxController;
use Inc\Controllers\Article\ArticleSlugController;
use Inc\Controllers\Media\StaleImageUrlController;
use Inc\Controllers\Seo\ContentSeoController;
use Inc\Controllers\Pages\ArticlePageController;
use Inc\Controllers\Pages\SubjectLandingController;
use Inc\Controllers\Pages\AssessmentPageController;
use Inc\Controllers\Pages\TaskPageController;
use Inc\Controllers\Pages\TypographyController;
use Inc\Controllers\Log\LogsController;
use Inc\Controllers\Settings\AvatarController;
use Inc\Controllers\Settings\ConfigController;
use Inc\Controllers\Settings\SettingsController;
use Inc\Services\Update\GithubReleaseUpdater;
use Inc\Controllers\Subscribers\AuthLogController; // логирует общие WP-события (wp_login, wp_login_failed)
use Inc\Controllers\Subscribers\ContentReportController;
use Inc\Controllers\Subscribers\ExamLogController;
use Inc\Controllers\Subscribers\ErrorLogController;
use Inc\Controllers\Subscribers\EntityAuditSubscriber;
use Inc\Controllers\Subscribers\PostEntityAuditController;
use Inc\Controllers\Subscribers\EnrollmentAuditSubscriber;
use Inc\Controllers\Subscribers\PiiAccessSubscriber;
use Inc\Controllers\Subscribers\DataChangeSubscriber;
use Inc\Controllers\Subscribers\ConsentChangeSubscriber;
use Inc\Controllers\Subscribers\EmailSubscriber;
use Inc\Controllers\Subscribers\DeletionSubscriber;
use Inc\Controllers\Subscribers\LearningEventSubscriber;
use Inc\Controllers\Subscribers\NotificationSubscriber;
use Inc\Controllers\Deletion\DeletionController;
use Inc\Controllers\Assessment\AssessmentController;
use Inc\Controllers\Group\ScheduleController;
use Inc\Controllers\Group\SubstitutionController;
use Inc\Controllers\Group\RoomController;
use Inc\Controllers\Exam\ExamGuestPageController;
use Inc\Controllers\Exam\ExamVariantGuardController;
use Inc\Controllers\Exam\WooExamController;
use Inc\Controllers\Exam\ExamController;
use Inc\Controllers\Profile\ProfileDashboardController;
use Inc\Controllers\Profile\LearnerProfileController;
use Inc\Controllers\Profile\NotificationController;
use Inc\Controllers\Group\JournalController;
use Inc\Controllers\Course\CoursePreviewController;
use Inc\Controllers\Course\PreviewSolveController;
use Inc\Controllers\Course\LessonPlayerController;
use Inc\Controllers\Course\LessonProgressController;
use Inc\Controllers\Course\SubmissionController;
use Inc\Cli\LogArchiveCommand;
use Inc\Cli\SubjectBundleCommand;
use Inc\Cli\TaskConditionCleanupCommand;
use Inc\Cli\AttemptRegradeCommand;
use Inc\Cli\TaskFileSchemeCommand;
use Inc\Cli\TaskFileRenameCommand;
use Inc\Cli\TaskFileDeduplicateCommand;
use Inc\Controllers\Task\TaskFileIndexController;
use Inc\Cli\ExamCommand;
use Inc\Cli\ExamStandCommand;
use Inc\Controllers\Import\ImportController;
use Inc\Controllers\Print\PrintCenterController;
use Inc\Controllers\Person\UserController;
use Inc\Services\Export\ExportServiceBootstrap;
use Inc\Contracts\ClockInterface;
use Inc\Contracts\LogEventDispatcherInterface;
use Inc\Core\Container;
use Inc\Core\Enqueue;
use Inc\Migrations\SchemaMigrationCatalog;
use Inc\Services\Log\LogEventDispatcher;
use Inc\Services\Shared\WpClock;

/**
 * Class Init
 *
 * Точка входа для инициализации всех сервисов плагина.
 *
 * Реализует паттерн Service Registry — централизованно управляет
 * списком всех сервисов, которые необходимо зарегистрировать.
 *
 * Использует DI-контейнер для автоматического разрешения зависимостей
 * и гарантирует, что каждый сервис реализует интерфейс ServiceInterface.
 *
 * @package Inc
 *
 * @example
 * // Запуск плагина
 * Init::run();
 */
final class Init {

	/**
	 * Возвращает список всех сервисов плагина.
	 *
	 * Сервисы регистрируются в порядке добавления.
	 * Каждый сервис должен реализовывать интерфейс ServiceInterface.
	 *
	 * @return array<int, class-string<ServiceInterface>> Массив имён классов сервисов
	 */
	public static function getServices(): array {
		return array(
			PageCacheController::class,
			\Inc\Controllers\Course\SelfPacedContentGuardController::class,
			Enqueue::class,                   // Подключение скриптов и стилей (фасад Core/Assets)
			AdminFooterModalsController::class, // Модалки Confirm/Alert в admin_footer
			AdminController::class,           // Административное меню
			ModulesDashboardController::class, // AJAX и локализация для Dashboard-модулей
			MediaUploadController::class,     // Проверка типов загружаемых файлов (.txt, принятый finfo за CSV)
			SubjectController::class, // Управление предметами и CPT
			TaskRevisionController::class, // История изменений заданий (ревизии с метой)
			MetaBoxController::class,        // Метабоксы заданий
			LearningMenuController::class,   // Меню «Обучение» (банки контента): пункты + подсветка
			BankChromeController::class,     // Шапка банков над list-table + лендинг-фолбэки
			BankListTableController::class,  // Фильтры list-table банков + статус «Незавершённая»
			BankRowActionsController::class, // «Дублировать» в строках банков + модалка черновика
			LessonMetaBoxController::class,  // Метабокс урока
			LessonController::class,         // AJAX конструктора урока
			WorkMetaBoxController::class,    // Метабокс работы
			WorkController::class,           // AJAX конструктора работы
			CourseController::class,             // AJAX конструктора курса
			\Inc\Cli\WorkPointsRecalculateCommand::class,
			\Inc\Cli\LoginSecurityCommand::class,
			CourseBuilderController::class,      // Stepik-конструктор курса (страница + AJAX)
			CourseMetaBoxController::class,      // Метабоксы страницы редактирования курса
			AssessmentMetaBoxController::class,  // Метабокс контрольной / экзамена
			ProblemsController::class,       // CPT fs_lms_problems + problem_tag + шаблон
			ContentDeletionGuard::class,     // Гейт удаления / архивации банков
			TaskCreationController::class, // Создание заданий
			TaskEditorButtonsController::class, // Кнопки таблицы/кода/формулы на панели TinyMCE
			TaskPageController::class,       // Frontend-страница задания
			AllTasksPageController::class,   // Frontend-страница «Все задания» (тренажёр)
			ArticleMetaBoxController::class, // Метабокс краткого описания статьи
			ArticleSlugController::class,    // Слаг статьи: article-task-{задание}-{номер}
			ArticlePageController::class,    // Frontend-страница статьи
			ContentSeoController::class,     // Title, description, схема и noindex-фильтры страниц заданий и статей (Rank Math)
			StaleImageUrlController::class,  // Картинки с пропавшим файлом (оптимизатор заменил .png на .avif) получают адрес существующего файла
			SubjectLandingController::class, // Разделы лендинга предмета (шорткоды страниц)
			TypographyController::class,     // Неразрывные пробелы после предлогов на всех публичных страницах
			AssessmentPageController::class, // Frontend-страница контрольной
			BoilerplateController::class,  // Типовые условия (boilerplate)
			UserController::class,
			ApplyPageController::class,
			AuthPageController::class,       // Страница входа /sign-in/ (шорткод + перехват wp-login.php)
			LmsSessionController::class,
			LoginGuardController::class,     // Лимит неудачных входов + капча на входе
			UserEnumerationController::class, // Логины не утекают гостям (REST, архивы авторов, сброс пароля)
			PresenceController::class,       // Отметка «преподаватель в системе» для «Преподавателя нет на месте»
			ProfileController::class,
			StudentGroupController::class,
			CronController::class,
			ConsentController::class,
			ApplicationController::class,
			EnrollmentController::class,
			ManageUsersController::class,
			ManageOperationalController::class,
			LeadController::class,   // Заявки с лид-форм сайта: приём от темы по хуку + удаление в «Пользователях»
			PiiController::class,
			RecoveryController::class,
			ExpulsionController::class,
			DeletionController::class,
			ImportController::class,   // Импорт учеников из CSV
			PrintCenterController::class, // Центр печати: документы по шаблонам
			LegacyTaskImportController::class, // AJAX разового переноса заданий со старой версии сайта
			TaskBulkEditController::class, // AJAX массовой правки заданий через CSV
			LogArchiveCommand::class, // WP-CLI: возврат журналов из месячного архива (только под WP_CLI)
			SubjectBundleCommand::class, // WP-CLI: перенос предмета пакетом (регистрируется только под WP_CLI)
			AttemptRegradeCommand::class, // WP-CLI: пересчёт автоматически проверяемых заданий сданных попыток станции
			TaskFileSchemeCommand::class, // WP-CLI: http:// → https:// в ссылках на файлы заданий
			TaskFileIndexController::class,
			TaskFileDeduplicateCommand::class, // WP-CLI: дедупликация публичных архивов заданий
			TaskFileRenameCommand::class, // WP-CLI: нормализация имён файлов заданий
			TaskConditionCleanupCommand::class, // WP-CLI: пустые строки по краям условий заданий
			ExamCommand::class, // WP-CLI: команды управления экзаменами
			ExamStandCommand::class, // WP-CLI: самопроверка схемы и стенд параллельных запросов (только dev)
			ConfigController::class,
			AvatarController::class, // AJAX вкладки «Настройки → Аватары»
			SettingsController::class,
			GithubReleaseUpdater::class, // Индикатор «Доступно обновление» из GitHub Releases (Qabasya/fs-lms)
			LogsController::class,
			AuthLogController::class,
			ContentReportController::class, // журнал «Найденные ошибки»: «Нашли ошибку?» на заданиях и статьях
			ExamLogController::class, // журнал «Экзамены»: подписка на действия служб экзаменов
			ErrorLogController::class, // журнал «Ошибки»: отказы AJAX, истёкшие сессии, сбои из браузера
			EntityAuditSubscriber::class,
			PostEntityAuditController::class,
			EnrollmentAuditSubscriber::class,
			PiiAccessSubscriber::class,
			DataChangeSubscriber::class,
			ConsentChangeSubscriber::class,
			EmailSubscriber::class,
			DeletionSubscriber::class,
			ExportServiceBootstrap::class,
			// ==== Этап 2 — программа группы ====
			ScheduleController::class,        // AJAX программы группы
			SubstitutionController::class,    // AJAX замен преподавателя (Эпик 5)
			RoomController::class,            // AJAX справочника кабинетов (Эпик 9)
			ProfileDashboardController::class,// AJAX «Главной» кабинета (Эпик 6)
			LearnerProfileController::class,  // AJAX профиля учащегося/родителя (Эпик 7)
			NotificationController::class,    // AJAX уведомлений кабинета (колокольчик)
			JournalController::class,         // AJAX журнала и посещаемости (Эпик 2)
			LessonPlayerController::class,    // пошаговый плеер урока (/lesson/?gid=&gl=)
			CoursePreviewController::class,   // preview-плеер курса (Фаза 5, D3/D4): /course-preview/?course=
			PreviewSolveController::class,    // dry-run проверка заданий/работ/контрольных в предпросмотре (#5)
			LessonProgressController::class,  // AJAX записи прогресса шага
			LearningEventSubscriber::class,   // лента событий обучения
			NotificationSubscriber::class,    // событийные продюсеры уведомлений кабинета
			// ==== Этап 3 — сдача работ ====
			WooExamController::class,        // Совместимость с HPOS WooCommerce (экзамены)
			ExamController::class,           // AJAX контроллер управления экзаменами
			ExamGuestPageController::class,  // Публичные страницы гостя: запись по ссылке школы, вход, результат
			ExamVariantGuardController::class, // Неизменяемость варианта экзамена после старта
			SubmissionController::class,       // AJAX сдачи / проверки / журнала
			AssessmentController::class,       // AJAX попыток контрольных
			// ==== Опциональные модули (изолированы, вырезаются удалением каталога + этой строки) ====
			AdSyncModule::class,              // Inc\Modules\AdSync — синхронизация заявок с AD (флаг-гейт)
			EgeComputerModule::class,         // Inc\Modules\EgeComputer — плеер ЕГЭ (Компьютер) (флаг-гейт, T7.20)
			PublicExamsModule::class,         // Inc\Modules\PublicExams — публичные экзамены ЕГЭ без авторизации (флаг-гейт)
			DaDataModule::class,              // Inc\Modules\DaData — автодополнение DaData на /lms/join (флаг-гейт)
			SmartCaptchaModule::class,        // Inc\Modules\SmartCaptcha — капча Yandex на /lms/apply и /sign-in/ (флаг-гейт)
			VideoLibraryModule::class,        // Inc\Modules\VideoLibrary — видеозаписи занятий S3 + REST (флаг-гейт)
			ArticleBlocksModule::class,       // Inc\Modules\ArticleBlocks — блоки статей для WPBakery (флаг-гейт редактора)
		);
	}

	/**
	 * Команды из Inc\Cli не обслуживают HTTP/cron, а их register() вне WP-CLI
	 * ничего не регистрирует. Не создаём их DI-граф заранее; порядок остальных
	 * сервисов и полный каталог для WP-CLI сохраняем.
	 * @return array<int, class-string<ServiceInterface>>
	 */
	private static function servicesForContext( bool $wpCli ): array {
		$services = self::getServices();
		return $wpCli ? $services : array_values( array_filter(
			$services,
			static fn( string $class ): bool => ! str_starts_with( $class, 'Inc\\Cli\\' )
		) );
	}

	/**
	 * Запускает регистрацию всех сервисов плагина.
	 *
	 * Процесс инициализации:
	 * 1. Создаёт DI-контейнер
	 * 2. Для каждого сервиса из списка получает экземпляр через контейнер
	 * 3. Проверяет, реализует ли объект интерфейс ServiceInterface
	 * 4. Вызывает метод register() для инициализации сервиса
	 *
	 * @return void
	 */
	public static function run(): void {
		// Dev CLI only: no timers or trace hooks in normal requests.
		$profile = PHP_SAPI === 'cli' && defined( 'FS_LMS_BOOTSTRAP_PROFILE' ) && FS_LMS_BOOTSTRAP_PROFILE;
		$started = $profile ? hrtime( true ) : 0;
		$container = new Container();
		$container->bind( ClockInterface::class, WpClock::class );
		$container->bind( LogEventDispatcherInterface::class, LogEventDispatcher::class );

		if ( $profile ) {
			self::trace( 'container', 'bindings', $started, hrtime( true ) );
		}

		foreach ( self::servicesForContext( defined( 'WP_CLI' ) && WP_CLI ) as $class ) {
			$started = $profile ? hrtime( true ) : 0;
			$service = $container->get( $class );
			$resolved = $profile ? hrtime( true ) : 0;

			// Проверяем, что объект реализует интерфейс ServiceInterface
			if ( $service instanceof ServiceInterface ) {
				$service->register();
			}
			if ( $profile ) {
				self::trace( 'service', $class, $started, $resolved );
			}
		}

		// Синхронизация capabilities администратора при несоответствии версии.
		// Запись в БД происходит только один раз при смене FS_LMS_CAPS_VERSION.
		$started = $profile ? hrtime( true ) : 0;
		$capsVersion = '5.9'; // 5.9: + AssignGroupCourses
		if ( get_option( OptionName::CapsVersion->value ) !== $capsVersion ) {
			$roleManager = $container->get( \Inc\Managers\Person\RoleManager::class );
			$roleManager->registerAll();
			update_option( OptionName::CapsVersion->value, $capsVersion );
		}

		if ( $profile ) {
			self::trace( 'migration', 'capabilities', $started, $started );
		}

		// Один каталог для обновления и активации; уже выполненные миграции не создаём.
		$started = $profile ? hrtime( true ) : 0;
		$resolved = $started;
		SchemaMigrationCatalog::run();
		if ( $profile ) {
			self::trace( 'migration', 'schema', $started, $resolved );
		}
		self::runDataMigration( $container, \Inc\Migrations\RankingSubjectMigration::class, $profile );

		// Data-миграция (не схема): ссылки на файлы заданий со старой схемой
		// http:// ломают скачивание по кнопке — для браузера это чужой origin,
		// и атрибут download игнорируется. Гейт — собственная опция, поэтому на
		// уже мигрированной установке это одно чтение опции.
		self::runDataMigration( $container, \Inc\Migrations\TaskFileSchemeMigration::class, $profile );

		// Data-миграции: удалённый шаблон «с общим условием» → Стандартное;
		// баллы первой сдачи работ (без них карточки рисовали крестики).
		self::runDataMigration( $container, \Inc\Migrations\CommonTemplateMigration::class, $profile );

		// Шаг «Трансляция» в уроках больше не хранится (плеер строит его сам из ссылки группы).
		self::runDataMigration( $container, \Inc\Migrations\BroadcastStepRemovalMigration::class, $profile );
		self::runDataMigration( $container, \Inc\Migrations\SubmissionScoreBackfillMigration::class, $profile );
		// Время работы — суммой по всем попыткам, а не последней.
		self::runDataMigration( $container, \Inc\Migrations\SubmissionDurationTotalMigration::class, $profile );
		// Адреса экзаменов — по ID вместо названия (кириллица в ссылке).
		self::runDataMigration( $container, \Inc\Migrations\AssessmentSlugMigration::class, $profile );
		// Лента «Активность»: события ученика писали ID персоны вместо WP-пользователя.
		self::runDataMigration( $container, \Inc\Migrations\LearningEventActorMigration::class, $profile );
		// Имя аккаунта: ученик — «Фамилия Имя», родитель — полное ФИО (раньше было вперемешку).
		self::runDataMigration( $container, \Inc\Migrations\AccountDisplayNameMigration::class, $profile );
		// Уроки-черновики больше не открываются по дате — уже открытые фиксируем в БД.
		self::runDataMigration( $container, \Inc\Migrations\DraftLessonOpenMigration::class, $profile );
		// Страницы создаются через wp_insert_post → get_permalink, которому нужен $wp_rewrite: на загрузке плагина его ещё нет (фатал),
		// поэтому миграция откладывается до `init`.
		add_action(
			'init',
			static function () use ( $container, $profile ): void {
				self::runDataMigration( $container, \Inc\Migrations\ExamPagesMigration::class, $profile );
			},
			20
		);
		// Пересчёт уже сданных попыток станции после исправления проверки (табличные ответы, №19 связки, пустое ручное задание) —
		// порциями. Строго после `init`: проверка читает термы номеров заданий, а таксономии предметов регистрируются на `init`;
		// на `plugins_loaded` номера не находятся, и пересчёт шёл бы с неполным контекстом (другие баллы, не сработал бы табличный фильтр).
		add_action(
			'init',
			static function () use ( $container, $profile ): void {
				self::runDataMigration( $container, \Inc\Migrations\AttemptRegradeMigration::class, $profile );
			},
			99
		);
	}

	/** Normal requests keep the original lazy per-request DI and migration order. */
	private static function runDataMigration( Container $container, string $class, bool $profile ): void {
		$started = $profile ? hrtime( true ) : 0;
		$migration = $container->get( $class );
		$resolved = $profile ? hrtime( true ) : 0;
		$migration->run();
		if ( $profile ) {
			self::trace( 'migration', $class, $started, $resolved );
		}
	}

	/** @internal Enabled only by the isolated CLI profiler, never by HTTP parameters. */
	private static function trace( string $kind, string $name, int $started, int $resolved ): void {
		$finished = hrtime( true );
		do_action( 'fs_lms_bootstrap_timing', $kind, $name, ( $resolved - $started ) / 1e6, ( $finished - $resolved ) / 1e6 );
	}

}
