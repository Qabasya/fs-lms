<?php

declare( strict_types=1 );

namespace Inc\Managers\Person;

use Inc\DTO\Person\UserInputDTO;
use Inc\Enums\Wp\MetaKeys;

/**
 * Class UserManager
 *
 * CRUD-обёртка над WordPress User API.
 *
 * @package Inc\Managers
 */
class UserManager {

	/** Names for a bounded set of IDs, fetched in one WordPress query. */
	public function displayNames( array $ids ): array {
		$ids = array_values( array_filter( array_unique( array_map( 'intval', $ids ) ), static fn( int $id ): bool => $id > 0 ) );
		if ( array() === $ids ) {
			return array();
		}
		$names = array();
		foreach ( get_users(
			array(
				'include' => $ids,
				'fields'  => array( 'ID', 'display_name', 'user_login' ),
				'number'  => count( $ids ),
			)
		) as $user ) {
			$names[ (int) $user->ID ] = $user->display_name ?: $user->user_login;
		}
		return $names;
	}

	/**
	 * Находит WP-пользователя по ID.
	 *
	 * @param int $id ID пользователя WordPress
	 *
	 * @return \WP_User|null null если пользователь не найден
	 */
	public function find( int $id ): ?\WP_User {
		$user = get_userdata( $id );

		return false !== $user ? $user : null;
	}

	/**
	 * Возвращает ID записи person, привязанной к WP-пользователю.
	 *
	 * @param int $userId ID пользователя WordPress
	 *
	 * @return int|null null если usermeta не установлена
	 */
	public function getPersonId( int $userId ): ?int {
		$value = get_user_meta( $userId, MetaKeys::PersonID->value, true );

		return $value !== '' && $value !== false ? (int) $value : null;
	}

	/**
	 * Генерирует WP password reset key для пользователя.
	 *
	 * Сохраняет хэш ключа в user_activation_key. Предыдущий ключ
	 * при этом автоматически инвалидируется WordPress.
	 *
	 * @param int $userId ID пользователя WordPress
	 *
	 * @return string Сырой ключ для включения в URL (не хэшированный)
	 *
	 * @throws \RuntimeException Если пользователь не найден или WP вернул WP_Error
	 */
	public function generatePasswordResetKey( int $userId ): string {
		$user = $this->find( $userId );

		if ( null === $user ) {
			throw new \RuntimeException( "Пользователь с ID {$userId} не найден." );
		}

		$key = get_password_reset_key( $user );

		if ( is_wp_error( $key ) ) {
			throw new \RuntimeException(
				'Ошибка генерации ключа сброса пароля: ' . $key->get_error_message()
			);
		}

		return $key;
	}

	/**
	 * Инвалидирует ссылку сброса пароля, очищая user_activation_key.
	 *
	 * @param int $userId ID пользователя WordPress
	 *
	 * @return void
	 *
	 * @throws \RuntimeException Если пользователь не найден или обновление не удалось
	 */
	public function clearActivationKey( int $userId ): void {
		if ( null === $this->find( $userId ) ) {
			throw new \RuntimeException( "Пользователь с ID {$userId} не найден." );
		}

		$result = wp_update_user(
			array(
				'ID'                  => $userId,
				'user_activation_key' => '',
			)
		);

		if ( is_wp_error( $result ) ) {
			throw new \RuntimeException(
				'Ошибка инвалидации ключа: ' . $result->get_error_message()
			);
		}
	}

	public function create( UserInputDTO $dto ): int {
		$result = wp_insert_user( $dto->toArray() );

		if ( is_wp_error( $result ) ) {
			throw new \RuntimeException( 'Ошибка создания пользователя: ' . $result->get_error_message() );
		}

		return (int) $result;
	}

	public function update( int $id, array $data ): bool {
		$result = wp_update_user( array_merge( $data, array( 'ID' => $id ) ) );

		return ! is_wp_error( $result );
	}

	/**
	 * Меняет логин уже существующего пользователя.
	 *
	 * `wp_update_user()`/`wp_insert_user()` ядра WP игнорируют `user_login` при
	 * обновлении: значение попадает в набор для записи только при создании
	 * (`! $update`, см. `wp-includes/user.php`) — единственный рабочий способ сменить
	 * логин уже созданного пользователя — прямой `UPDATE` таблицы + сброс кэша объекта.
	 *
	 * @param int    $userId  ID пользователя WordPress
	 * @param string $newLogin Новый логин (будет прогнан через sanitize_user())
	 *
	 * @throws \RuntimeException Если пользователь не найден, логин пуст после
	 *                           санитайзинга или уже занят другим пользователем.
	 */
	public function changeLogin( int $userId, string $newLogin ): void {
		global $wpdb;

		if ( null === $this->find( $userId ) ) {
			throw new \RuntimeException( "Пользователь с ID {$userId} не найден." );
		}

		$newLogin = sanitize_user( $newLogin, true );
		if ( '' === $newLogin ) {
			throw new \RuntimeException( 'Некорректный логин.' );
		}

		$existing = $this->findByLogin( $newLogin );
		if ( null !== $existing && $existing->ID !== $userId ) {
			throw new \RuntimeException( 'Логин уже занят другим пользователем.' );
		}

		$wpdb->update(
			$wpdb->users,
			array(
				'user_login'    => $newLogin,
				'user_nicename' => sanitize_title( $newLogin ),
			),
			array( 'ID' => $userId )
		);

		clean_user_cache( $userId );
	}

	public function findByEmail( string $email ): ?\WP_User {
		$user = get_user_by( 'email', $email );

		return false !== $user ? $user : null;
	}

	public function findByLogin( string $login ): ?\WP_User {
		$user = get_user_by( 'login', $login );

		return false !== $user ? $user : null;
	}

	/**
	 * Совпадает ли пароль с хешем пользователя. Без побочных эффектов (рехеш — в ядре при входе).
	 */
	public function checkPassword( \WP_User $user, #[\SensitiveParameter] string $password ): bool {
		return wp_check_password( $password, $user->user_pass, $user->ID );
	}

	public function exists( int $id ): bool {
		return false !== get_userdata( $id );
	}

	public function setRole( int $id, string $role ): void {
		$user = $this->find( $id );

		if ( null !== $user ) {
			$user->set_role( $role );
		}
	}

	public function addRole( int $id, string $role ): void {
		$user = $this->find( $id );

		if ( null !== $user ) {
			$user->add_role( $role );
		}
	}

	public function removeRole( int $id, string $role ): void {
		$user = $this->find( $id );

		if ( null !== $user ) {
			$user->remove_role( $role );
		}
	}

	public function delete( int $id ): void {
		// В WP-Cron wp-admin/includes/user.php не загружен.
		if ( ! function_exists( 'wp_delete_user' ) ) {
			require_once ABSPATH . 'wp-admin/includes/user.php';
		}

		wp_delete_user( $id );
	}

	public function randomizePassword( int $id ): void {
		wp_set_password( wp_generate_password( 64, true, true ), $id );
	}

	public function setPersonId( int $userId, int $personId ): void {
		update_user_meta( $userId, MetaKeys::PersonID->value, $personId );
	}

	public function setStatus( int $userId, string $status ): void {
		update_user_meta( $userId, MetaKeys::UserStatus->value, $status );
	}

	public function lastOpenedLesson( int $userId, int $groupId ): int {
		return (int) get_user_meta( $userId, MetaKeys::LastOpenedLessonPrefix->value . $groupId, true );
	}

	public function rememberOpenedLesson( int $userId, int $groupId, int $lessonId ): void {
		update_user_meta( $userId, MetaKeys::LastOpenedLessonPrefix->value . $groupId, $lessonId );
	}

	/** Время последнего запроса пользователя к сайту ('Y-m-d H:i:s', местное) или null. */
	public function getLastSeenAt( int $userId ): ?string {
		$value = get_user_meta( $userId, MetaKeys::LastSeenAt->value, true );

		return is_string( $value ) && '' !== $value ? $value : null;
	}

	public function setLastSeenAt( int $userId, string $datetime ): void {
		update_user_meta( $userId, MetaKeys::LastSeenAt->value, $datetime );
	}


	/**
	 * Сохранённая раскладка главной пользователя (как записана, без проверки) или пустой массив.
	 *
	 * @return array<string, mixed>
	 */
	public function homeLayout( int $userId ): array {
		$value = get_user_meta( $userId, MetaKeys::HomeLayout->value, true );

		return is_array( $value ) ? $value : array();
	}

	/** @param array<string, mixed> $layout Уже проверенная раскладка ({@see \Inc\Services\Profile\HomeLayoutService}) */
	public function setHomeLayout( int $userId, array $layout ): void {
		update_user_meta( $userId, MetaKeys::HomeLayout->value, $layout );
	}
}
