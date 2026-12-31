<?php

declare( strict_types=1 );

namespace Inc\Shared\Traits;

use Inc\Enums\Access\Capability;
use Inc\Enums\Log\ErrorCode;
use Inc\Enums\Wp\Nonce;
use Inc\Services\Course\TeacherSubjectsService;

/**
 * Trait Authorizer
 *
 * Предоставляет метод для авторизации AJAX-запросов.
 *
 * @package Inc\Shared\Traits
 *
 * ### Основные обязанности:
 *
 * 1. **Проверка nonce** — защита от CSRF-атак.
 * 2. **Проверка прав доступа** — гарантия, что пользователь имеет необходимые права.
 *
 * ### Архитектурная роль:
 *
 * Объединяет проверку nonce и прав доступа в одном вызове.
 * Используется в классах-обработчиках AJAX-запросов.
 */
trait Authorizer {
	protected function requireStaffSubject( string $subject ): void {
		if ( ! TeacherSubjectsService::allowsSubject( get_current_user_id(), $subject ) ) {
			wp_send_json_error( 'Предмет недоступен.', 403 );
		}
	}

	protected function hasCapability( Capability $capability ): bool {
		return current_user_can( $capability->value );
	}
	
	/**
	 * Выполняет авторизацию AJAX-запроса.
	 *
	 * @param Nonce      $nonceEnum  Enum с данными nonce (значение и имя action)
	 * @param Capability $capability Необходимое право доступа (по умолчанию ADMIN)
	 * @param string     $queryArg   Имя параметра в запросе, где передан nonce (по умолчанию 'security')
	 *
	 * @return void
	 */
	public function authorize(
		Nonce $nonceEnum,
		Capability $capability = Capability::Admin,
		string $queryArg = 'security'
	): void {
		// 1. Проверка Nonce
		// verify() — метод enum Nonce, внутри вызывает check_ajax_referer()
		// check_ajax_referer() — WordPress-функция, проверяет nonce и вызывает die() при ошибке
		$nonceEnum->verify( $queryArg );
		
		// 2. Проверка прав доступа
		// current_user_can() — WordPress-функция, проверяет, имеет ли пользователь указанное право
		// 403 — HTTP-статус "Forbidden" (доступ запрещён)
		if ( ! current_user_can( $capability->value ) ) {
			$this->denyCapability( $capability );
		}
	}

	/**
	 * Выполняет авторизацию AJAX-запроса, требуя **все** перечисленные права.
	 *
	 * Нужен там, где одно право открывает раздел, а второе — конкретную
	 * чувствительную операцию внутри него (напр. `ManageLmsPlatform` даёт доступ
	 * к разделу «Ученики», а `ExportPII` — право выгружать персональные данные).
	 *
	 * @param Nonce        $nonceEnum    Enum с данными nonce
	 * @param Capability[] $capabilities Права, каждое из которых обязательно
	 * @param string       $queryArg     Имя параметра запроса с nonce
	 *
	 * @return void
	 */
	public function authorizeAll(
		Nonce $nonceEnum,
		array $capabilities,
		string $queryArg = 'security'
	): void {
		$nonceEnum->verify( $queryArg );

		foreach ( $capabilities as $capability ) {
			if ( ! current_user_can( $capability->value ) ) {
				$this->denyCapability( $capability );
			}
		}
	}

	/**
	 * Авторизация AJAX-запроса по **любому** из перечисленных прав (раздел открывают разные роли: преподаватель — `ManageExams`,
	 * офис — `ResolveExamPayments`). Конкретную область (какое проведение) решает сервис, а не право.
	 *
	 * @param Capability[] $capabilities Права, достаточно одного
	 */
	public function authorizeAny(
		Nonce $nonceEnum,
		array $capabilities,
		string $queryArg = 'security'
	): void {
		$nonceEnum->verify( $queryArg );

		foreach ( $capabilities as $capability ) {
			if ( current_user_can( $capability->value ) ) {
				return;
			}
		}

		// Отказ пишется в журнал «Ошибки» с первым из перечисленных прав — по нему видно, какого доступа не хватило.
		if ( array() !== $capabilities ) {
			$this->denyCapability( reset( $capabilities ) );
		}

		wp_send_json_error( 'У вас недостаточно прав', 403 );
	}

	/**
	 * Отказ по правам: 403 + запись в журнал «Ошибки» — иначе по скриншоту
	 * «недостаточно прав» не понять, какого права не хватило.
	 */
	private function denyCapability( Capability $capability ): void {
		$message = 'У вас недостаточно прав';

		ErrorCode::Ajax->report( $message, array( 'capability' => $capability->value ) );
		wp_send_json_error( $message, 403 );
	}

	/**
	 * Проверяет право доступа для страниц (не AJAX).
	 * При отсутствии права вызывает wp_die().
	 */
	protected function requireCap( Capability $capability ): void {
		if ( ! current_user_can( $capability->value ) ) {
			wp_die( 'Недостаточно прав.', 403 );
		}
	}

	/**
	 * Авторизация в хуке save_post (не AJAX).
	 * Проверяет nonce и право редактировать пост. Возвращает false при неуспехе.
	 *
	 * @param Nonce  $nonceEnum  Enum nonce
	 * @param int    $postId     ID сохраняемого поста
	 * @param string $nonceField Имя поля nonce в $_POST
	 */
	protected function authorizePostSave( Nonce $nonceEnum, int $postId, string $nonceField = 'fs_lms_meta_nonce' ): bool {
		if ( empty( $_POST[ $nonceField ] ) ) {
			return false;
		}
		return wp_verify_nonce( $_POST[ $nonceField ], $nonceEnum->value ) !== false
			&& current_user_can( 'edit_post', $postId );
	}
}
