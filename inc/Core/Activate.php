<?php

declare( strict_types=1 );

namespace Inc\Core;

use Inc\Enums\Wp\PageRoutes;
use Inc\Enums\Wp\ShortCode;
use Inc\Enums\Wp\CronHook;
use Inc\Managers\Wp\CronManager;
use Inc\Managers\Person\RoleManager;
use Inc\Migrations\Migration_1_0_0;
use Inc\Migrations\MigrationRunner;
use Inc\Repositories\OptionsRepositories\ConsentDefinitionsRepository;
use Inc\Repositories\OptionsRepositories\SubjectRepository;
use Inc\Services\Subject\SubjectPagesService;
use Inc\Services\System\PageGeneratorService;
use Inc\Services\Security\PiiCryptoService;

/**
 * Class Activate
 *
 * Класс, отвечающий за действия при активации плагина.
 *
 * @package Inc\Core
 *
 * ### Основные обязанности:
 *
 * 1. **Создание ролей пользователей** — регистрация кастомных ролей (преподаватель, ученик, родитель).
 * 2. **Генерация страниц** — автоматическое создание страниц входа, регистрации и профиля.
 * 3. **Обновление правил перезаписи** — сброс ЧПУ для корректной работы кастомных маршрутов.
 *
 * ### Архитектурная роль:
 *
 * Вызывается через register_activation_hook при активации плагина.
 * Использует DI-контейнер для получения сервисов и отдельный сервис PageGeneratorService
 * для создания страниц.
 */
class Activate {

	/**
	 * Основной метод активации плагина.
	 *
	 * @return void
	 */
	public static function activate(): void {
		// Создание экземпляра DI-контейнера
		$container = new Container();

		/** @var RoleManager $role_manager */
		$role_manager = $container->get( RoleManager::class );
		$role_manager->registerAll();

		/** @var CronManager $cron_manager */
		$cron_manager = $container->get( CronManager::class );
		$cron_manager->addCustomInterval( 'every_15_minutes', 900, 'Every 15 minutes' );
		add_filter( 'cron_schedules', array( $cron_manager, 'filterCronSchedules' ) );
		$cron_manager->schedule( CronHook::ExpireApplications->value, 'daily' );
		$cron_manager->schedule( CronHook::RetentionCleanup->value, 'daily' );
		$cron_manager->schedule( CronHook::RecoveryTick->value, 'every_15_minutes' );

		$migration_runner = new MigrationRunner();
		$migration_runner->register( new Migration_1_0_0() );
		$migration_runner->register( new \Inc\Migrations\Migration_1_0_8() );
		$migration_runner->register( new \Inc\Migrations\Migration_1_0_32() );
		$migration_runner->register( new \Inc\Migrations\Migration_1_0_33() );
		$migration_runner->register( new \Inc\Migrations\Migration_1_0_37() );
		$migration_runner->register( new \Inc\Migrations\Migration_1_0_54() );
		$migration_runner->register( new \Inc\Migrations\Migration_1_0_62() );
		$migration_runner->register( new \Inc\Migrations\Migration_1_0_70() );
		$migration_runner->register( new \Inc\Migrations\Migration_1_0_84() );
		$migration_runner->register( new \Inc\Migrations\Migration_1_0_85() );
		$migration_runner->register( new \Inc\Migrations\Migration_1_0_86() );
		$migration_runner->register( new \Inc\Migrations\Migration_1_0_87() );
		$migration_runner->register( new \Inc\Migrations\Migration_1_0_88() );
		$migration_runner->register( new \Inc\Migrations\Migration_1_0_81() );
		$migration_runner->register( new \Inc\Migrations\Migration_1_0_82() );
		$migration_runner->register( new \Inc\Migrations\Migration_1_0_83() );
		$migration_runner->register( new \Inc\Migrations\Migration_1_0_89() );
		$migration_runner->register( new \Inc\Migrations\Migration_1_0_90() );
		$migration_runner->register( new \Inc\Migrations\Migration_1_0_91() );
		$migration_runner->register( new \Inc\Migrations\Migration_1_0_92() );
		$migration_runner->register( new \Inc\Migrations\Migration_1_0_93() );
		$migration_runner->register( new \Inc\Migrations\Migration_1_0_94() );
		$migration_runner->register( new \Inc\Migrations\Migration_1_0_95() );
		$migration_runner->register( new \Inc\Migrations\Migration_1_0_96() );
		$migration_runner->register( new \Inc\Migrations\Migration_1_0_97() );
		$migration_runner->register( new \Inc\Migrations\Migration_1_0_98() );
		$migration_runner->register( new \Inc\Migrations\Migration_1_0_99() );
		$migration_runner->register( new \Inc\Migrations\Migration_1_0_100() );
		$migration_runner->register( new \Inc\Migrations\Migration_1_0_101() );
		$migration_runner->register( new \Inc\Migrations\Migration_1_0_102() );
		$migration_runner->register( new \Inc\Migrations\Migration_1_0_103() );
		$migration_runner->register( new \Inc\Migrations\Migration_1_0_104() );
		$migration_runner->register( new \Inc\Migrations\Migration_1_0_105() );
		$migration_runner->register( new \Inc\Migrations\Migration_1_0_106() );
		$migration_runner->register( new \Inc\Migrations\Migration_1_0_107() );
		$migration_runner->register( new \Inc\Migrations\Migration_1_0_108() );
		$migration_runner->register( new \Inc\Migrations\Migration_1_0_109() );
		$migration_runner->register( new \Inc\Migrations\Migration_1_0_110() );
		$migration_runner->register( new \Inc\Migrations\Migration_1_0_111() );
		$migration_runner->register( new \Inc\Migrations\Migration_1_0_112() );
		$migration_runner->register( new \Inc\Migrations\Migration_1_0_113() );
		$migration_runner->register( new \Inc\Migrations\Migration_1_0_114() );
		$migration_runner->register( new \Inc\Migrations\Migration_1_0_115() );
		$migration_runner->register( new \Inc\Migrations\Migration_1_0_116() );
		$migration_runner->register( new \Inc\Migrations\Migration_1_0_117() );
		$migration_runner->register( new \Inc\Migrations\Migration_1_0_118() );
		$migration_runner->register( new \Inc\Migrations\Migration_1_0_119() );
		$migration_runner->run();

		// Автоматическое создание страниц входа, регистрации и профиля
		self::generatePages( $container );

		// Лендинги предметов: добор для заведённых до появления разделов и
		// восстановление страниц, удалённых вручную.
		self::generateSubjectPages( $container );

		// flush_rewrite_rules() — сбрасывает и пересобирает правила ЧПУ в WordPress
		// Необходимо после регистрации новых CPT, таксономий или маршрутов
		flush_rewrite_rules();
	}

	/**
	 * Выводит admin notice с инструкцией по добавлению констант шифрования.
	 *
	 * @return void
	 */
	public static function showConfigNotice(): void {
		$config_url = admin_url( 'admin.php?page=fs_lms_settings&tab=tab-7' );
		echo '<div class="notice notice-error"><p>'
			. '<strong>FS LMS:</strong> Ключи шифрования не настроены — плагин работает в ограниченном режиме. '
			. '<a href="' . esc_url( $config_url ) . '"><strong>Перейти к настройке &rarr;</strong></a>'
			. '</p></div>';
	}

	/**
	 * Генерирует служебные страницы плагина, если они не существуют.
	 *
	 * @return void
	 */
	private static function generatePages( Container $container ): void {
		$generator = $container->get( PageGeneratorService::class );

		$generator->ensurePublished( PageRoutes::SignIn, 'Авторизация', ShortCode::LoginForm->tag() );
		$generator->ensurePublished( PageRoutes::Apply, 'Подать заявку', ShortCode::ApplyForm->tag() );
		$generator->ensurePublished( PageRoutes::UserProfile, 'Личный кабинет', ShortCode::Profile->tag() );
		foreach ( PageRoutes::guestExamPages() as $route ) {
			$generator->ensurePublished( $route, $route->guestExamTitle(), $route->guestExamShortCode()->tag() );
		}
		$generator->ensurePublished( PageRoutes::LessonPlayer, 'Урок', '' );
		$generator->ensurePublished( PageRoutes::CoursePreview, 'Просмотр курса', '' );

		self::createDefaultConsentIfNeeded();
	}

	/**
	 * Заводит недостающие страницы лендинга каждому предмету.
	 *
	 * @param Container $container DI-контейнер активации.
	 *
	 * @return void
	 */
	private static function generateSubjectPages( Container $container ): void {
		/** @var SubjectPagesService $pages */
		$pages = $container->get( SubjectPagesService::class );

		/** @var SubjectRepository $subjects */
		$subjects = $container->get( SubjectRepository::class );

		foreach ( $subjects->readAll() as $subject ) {
			$pages->ensureForSubject( $subject );
		}
	}

	/**
	 * Создаёт согласие 'pd_processing' при активации.
	 * Пересоздаёт страницу если определение есть, но страница удалена или не опубликована.
	 */
	private static function createDefaultConsentIfNeeded(): void {
		$repo    = new ConsentDefinitionsRepository();
		$name    = 'Согласие на обработку персональных данных';
		$slug    = 'lms-consent-pd-processing';
		$content = self::defaultConsentContent();

		$existing = $repo->findByKey( 'pd_processing' );

		if ( null !== $existing ) {
			$pageId = (int) ( $existing['page_id'] ?? 0 );
			$page   = $pageId > 0 ? get_post( $pageId ) : null;

			// Страница существует и опубликована — всё в порядке
			if ( $page instanceof \WP_Post && 'publish' === $page->post_status ) {
				return;
			}

			// Страница удалена или это черновик — пересоздаём
		}

		// Ищем уже существующую страницу по slug (могла быть создана вручную)
		$existing_page = get_page_by_path( $slug );
		if ( $existing_page instanceof \WP_Post ) {
			// Обновляем её до publish с нужным контентом
			$pageId = wp_update_post( array(
				'ID'           => $existing_page->ID,
				'post_status'  => 'publish',
				'post_content' => $existing_page->post_content ?: $content,
			) );
		} else {
			$pageId = wp_insert_post( array(
				'post_title'   => $name,
				'post_name'    => $slug,
				'post_status'  => 'publish',
				'post_type'    => 'page',
				'post_content' => $content,
			) );
		}

		if ( $pageId && ! is_wp_error( $pageId ) ) {
			$repo->save( 'pd_processing', $name, (int) $pageId );
		}
	}

	private static function defaultConsentContent(): string {
		return '<p>Настоящим я, в соответствии с Федеральным законом № 152-ФЗ «О персональных данных», '
			. 'свободно, своей волей и в своём интересе даю согласие на обработку моих персональных данных '
			. 'и персональных данных моего ребёнка (подопечного).</p>'
			. '<h3>Перечень персональных данных</h3>'
			. '<p>Фамилия, имя, отчество; дата рождения; сведения об образовании (школа, класс); '
			. 'контактные данные (телефон, электронная почта); реквизиты документа, удостоверяющего личность; ИНН.</p>'
			. '<h3>Цели обработки</h3>'
			. '<p>Заключение и исполнение договора об оказании образовательных услуг.</p>'
			. '<h3>Срок действия</h3>'
			. '<p>До отзыва настоящего согласия или до истечения срока, установленного законодательством РФ.</p>'
			. '<p><em>Текст согласия носит ознакомительный характер. Перед публикацией замените его актуальным '
			. 'юридическим текстом, согласованным с вашим юристом.</em></p>';
	}
}
