<?php

declare( strict_types=1 );

namespace Inc\Managers\Person;

use Inc\Enums\Access\Capability;
use Inc\Enums\Wp\Menu;
use Inc\Enums\Wp\MetaKeys;
use Inc\Enums\Wp\PageRoutes;
use Inc\Enums\Access\UserRole;
use Inc\Shared\Traits\Sanitizer;

/**
 * Class UserBehaviorManager
 *
 * Управляет поведением пользователей: доступ в админку, фильтрация медиафайлов,
 * редиректы при входе, блокировка сброса пароля и очистка зашифрованных паролей.
 *
 * @package Inc\Managers
 *
 * ### Основные обязанности:
 *
 * 1. **Ограничение доступа в админку** — редирект пользователей без прав с wp-admin.
 * 2. **Фильтрация медиафайлов** — ограничение доступа к чужим вложениям.
 * 3. **Редирект после входа** — перенаправление пользователей на нужные страницы.
 * 4. **Блокировка сброса пароля** — запрет сброса пароля для LMS-ролей.
 * 5. **Очистка зашифрованного пароля** — удаление мета-поля при смене пароля.
 *
 * ### Архитектурная роль:
 *
 * Делегирует поиск пользователей UserManager.
 * Используется в AuthController и других местах для централизованного
 * управления поведением пользователей в системе.
 */
class UserBehaviorManager {

	use Sanitizer;

	/**
	 * Конструктор менеджера.
	 *
	 * @param UserManager $userManager Менеджер пользователей
	 */
	public function __construct(
		private readonly UserManager $userManager,
	) {}

	/**
	 * Целиком ли роли пользователя — фронт-кабинетные, без единой офисной
	 * (FSOffice/FSMethodist) — {@see UserRole::isPureFrontCabinet()}. Только
	 * такой пользователь не имеет причин быть в wp-admin: дуал-роль (напр.
	 * методист + преподаватель) сохраняет полный доступ в админку — методисту
	 * он нужен для авторинга, — при этом `/profile/` для неё всё равно открыт
	 * ({@see \Inc\Services\Profile\ProfileViewResolver::context()}), так что
	 * цикла редиректов не возникает: ни одна из сторон не выталкивает такого
	 * пользователя принудительно.
	 */
	private function isPureFrontCabinetUser( int $userId ): bool {
		$user = $this->userManager->find( $userId );

		return UserRole::isPureFrontCabinet( $user ? (array) $user->roles : array() );
	}

	/**
	 * Ограничивает доступ к админ-панели для пользователей без прав.
	 * Перенаправляет на страницу профиля.
	 *
	 * @return void
	 */
	public function restrictAdminAccess(): void {
		// Только фронт wp-admin (не AJAX и не залогиненный интерим-логин).
		if ( ! is_admin() || wp_doing_ajax() || ! is_user_logged_in() ) {
			return;
		}

		if ( current_user_can( Capability::Admin->value ) ) {
			return;
		}
		// В «Управлении» часть разрешённых разделов по-прежнему открывается в WordPress.
		$page = Menu::tryFrom( $this->sanitizeKey( 'page', 'GET' ) );
		if ( current_user_can( Capability::ManageLmsPlatform->value ) && in_array( $page, Menu::platformRoutes(), true ) ) {
			return;
		}

		// В админку не пускаем только тех, чьи роли целиком фронт-кабинетные.
		// Офисные роли (FSOffice/методист/маркетолог) и дуал-роли с офисной
		// ролью в наборе — работают в wp-admin.
		if ( $this->isPureFrontCabinetUser( get_current_user_id() ) ) {
			wp_safe_redirect( home_url( '/profile/' ) );
			exit;
		}
	}

	/**
	 * Скрывает верхнюю админ-панель WordPress фронт-кабинетным ролям (преподаватель/
	 * ученик/родитель) — им она не нужна, весь их UI живёт в `/profile/`. Офисные роли
	 * (FSOffice/методист/маркетолог) и чистый администратор работают в wp-admin —
	 * панель им оставляем. Та же проверка, что и в {@see restrictAdminAccess()}.
	 * Подключается к фильтру 'show_admin_bar'.
	 */
	public function hideAdminBarForFrontCabinet( bool $show ): bool {
		if ( ! is_user_logged_in() || current_user_can( Capability::Admin->value ) ) {
			return $show;
		}

		if ( $this->isPureFrontCabinetUser( get_current_user_id() ) ) {
			return false;
		}

		return $show;
	}

	/**
	 * Ограничивает выбор файлов в медиатеке для ученика и родителя: в списке (модалка выбора,
	 * экран «Медиафайлы») они видят только свои загрузки. Сотрудники и администратор видят все файлы.
	 * На показ картинок, видео и вложений на страницах это не влияет — фильтруется только список.
	 * Используется в хуках 'ajax_query_attachments_args' и 'request'.
	 *
	 * @param array $query Параметры запроса
	 *
	 * @return array
	 */
	public function getMediaFilterArgs( array $query ): array {
		$user_id = get_current_user_id();
		if ( 0 === $user_id || current_user_can( Capability::Admin->value ) ) {
			return $query;
		}

		$user  = $this->userManager->find( $user_id );
		$roles = $user ? array_values( (array) $user->roles ) : array();
		$own   = array( UserRole::FSStudent->value, UserRole::FSParent->value );

		// Только «чистые» ученик/родитель: любая сотрудническая роль в наборе снимает ограничение.
		if ( array() !== $roles && array() === array_diff( $roles, $own ) ) {
			$query['author'] = $user_id;
		}

		return $query;
	}

	/**
	 * Определяет URL редиректа после успешного входа в систему.
	 * Подключается к фильтру 'login_redirect'.
	 *
	 * @param string            $redirect_to           Изначальный URL редиректа
	 * @param string            $requested_redirect_to Запрошенный URL редиректа
	 * @param \WP_User|\WP_Error $user                  Объект пользователя или ошибка
	 *
	 * @return string
	 */
	public function resolveLoginRedirect( string $redirect_to, string $requested_redirect_to, \WP_User|\WP_Error $user ): string {
		if ( ! ( $user instanceof \WP_User ) ) {
			return $redirect_to;
		}

		// Интерим-логин (модалка wp-auth-check при истёкшей сессии): не навязываем
		// свой URL. Ядро WP само покажет экран успеха и закроет модалку; любой
		// принудительный редирект здесь прогрузил бы полноценную админку внутрь
		// модального окна поверх текущей страницы.
		if ( $this->hasParam( 'interim-login', 'REQUEST' ) ) {
			return $redirect_to;
		}

		// Администраторы и редакторы — в админку
		if ( array_intersect( array( 'administrator', 'editor' ), $user->roles ) ) {
			return admin_url();
		}

		// Остальные — на страницу личного кабинета
		return PageRoutes::UserProfile->url();
	}

	/**
	 * Блокирует сброс пароля для пользователей с LMS-ролями.
	 * Подключается к фильтру 'allow_password_reset'.
	 *
	 * @param bool $allow   Разрешён ли сброс пароля
	 * @param int  $userId  ID пользователя
	 *
	 * @return bool
	 */
	public function blockPasswordReset( bool $allow, int $userId ): bool {
		$user = get_userdata( $userId );
		if ( ! $user ) {
			return $allow;
		}

		// userRole::lmsRoles() — статический метод enum, возвращающий список LMS-ролей
		foreach ( UserRole::lmsRoles() as $role ) {
			if ( in_array( $role->value, (array) $user->roles, true ) ) {
				// Запрещаем сброс пароля для LMS-ролей
				return false;
			}
		}
		return $allow;
	}

	/**
	 * Удаляет мета-поле с зашифрованным паролем при смене пароля пользователя.
	 * Вызывается через хук 'profile_update'.
	 *
	 * @param int      $userId  ID пользователя
	 * @param \WP_User $oldUser Старый объект пользователя
	 *
	 * @return void
	 */
	public function clearEncryptedPasswordIfChanged( int $userId, \WP_User $oldUser ): void {
		$newUser = $this->userManager->find( $userId );
		if ( null !== $newUser && $newUser->user_pass !== $oldUser->user_pass ) {
			// delete_user_meta() — удаление мета-поля пользователя
			delete_user_meta( $userId, MetaKeys::EncPassword->value );
		}
	}
}
