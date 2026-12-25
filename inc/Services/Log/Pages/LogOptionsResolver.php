<?php

declare( strict_types=1 );

namespace Inc\Services\Log\Pages;

use Inc\Repositories\WPDBRepositories\Log\LogNameRepository;

/**
 * Class LogOptionsResolver
 *
 * Превращает набор ID в подписи для выпадающих фильтров страницы «Журналы»:
 * пользователи → display_name, физлица → ФИО.
 *
 * @package Inc\Services\Log\Pages
 *
 * Общий для всех провайдеров вкладок, чтобы правило «нет записи → `User #12`»
 * не расползалось по каналам.
 */
readonly class LogOptionsResolver {

	public function __construct(
		private LogNameRepository $names,
	) {}

	/**
	 * Подписи пользователей WP.
	 *
	 * @param int[] $userIds ID пользователей
	 *
	 * @return array<int, string> id => display_name
	 */
	public function actors( array $userIds ): array {
		$options = array();

		$names = $this->names->users( $userIds );
		foreach ( $userIds as $uid ) {
			$options[ $uid ] = $names[ $uid ] ?? "User #{$uid}";
		}

		return $options;
	}

	/**
	 * Подписи физлиц.
	 *
	 * @param int[] $personIds ID физлиц
	 *
	 * @return array<int, string> id => ФИО
	 */
	public function persons( array $personIds ): array {
		if ( empty( $personIds ) ) {
			return array();
		}

		$persons = $this->names->personOptions( $personIds );
		$options = array();

		foreach ( $personIds as $pid ) {
			$options[ $pid ] = $persons[ $pid ] ?? "Person #{$pid}";
		}

		return $options;
	}
}
