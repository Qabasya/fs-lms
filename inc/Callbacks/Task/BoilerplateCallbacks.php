<?php

declare( strict_types=1 );

namespace Inc\Callbacks\Task;

use Inc\Contracts\LogEventDispatcherInterface;
use Inc\Core\BaseController;
use Inc\DTO\Log\Events\EntityChangedEvent;
use Inc\DTO\Task\TaskTypeBoilerplateDTO;
use Inc\Enums\Log\EntityType;
use Inc\Enums\Log\LogEvent;
use Inc\Enums\Access\Capability;
use Inc\Enums\Wp\Nonce;
use Inc\Enums\Log\OperationType;
use Inc\Repositories\OptionsRepositories\BoilerplateRepository;
use Inc\Shared\Traits\Authorizer;
use Inc\Shared\Traits\Sanitizer;

/**
 * Class BoilerplateCallbacks
 *
 * AJAX-обработчики для CRUD-операций с типовыми условиями (boilerplate).
 *
 * @package Inc\Callbacks
 *
 * ### Основные обязанности:
 *
 * 1. **Сохранение boilerplate** — создание или обновление шаблона через AJAX.
 * 2. **Удаление boilerplate** — удаление шаблона по UID через AJAX.
 *
 * ### Архитектурная роль:
 *
 * Делегирует бизнес-логику BoilerplateRepository, а сам занимается только валидацией,
 * авторизацией и форматированием ответа.
 */
class BoilerplateCallbacks extends BaseController {

	use Authorizer;   // Трейт с методами authorize(), requireKey(), requireText() и др.
	use Sanitizer;    // Трейт с методами sanitizeText(), sanitizeInt(), sanitizeEditorContent()

	/**
	 * Конструктор.
	 *
	 * @param BoilerplateRepository $boilerplates Репозиторий типовых условий
	 */
	public function __construct(
		private readonly BoilerplateRepository       $boilerplates,
		private readonly LogEventDispatcherInterface $logEvents,
	) {
		parent::__construct();
	}

	// ============================ AJAX-КОЛЛБЕКИ ============================ //

	/**
	 * Сохраняет (создаёт или обновляет) boilerplate-шаблон.
	 *
	 * @return void
	 */
	public function ajaxSaveBoilerplate(): void {
		// authorize() — метод трейта Authorizer
		// Проверяет nonce (wp_verify_nonce) и права текущего пользователя
		$this->authorize( Nonce::SaveBoilerplate, Capability::ManageSubjects );

		// requireKey() — требует наличия непустого ключа в POST-данных
		$subject_key = $this->requireKey( 'subject_key', error: 'Предмет и тип задания обязательны' );
		$this->requireStaffSubject( $subject_key );
		$term_slug   = $this->requireKey( 'term_slug', error: 'Предмет и тип задания обязательны' );

		// sanitizeText() — очищает строку от тегов и спецсимволов
		$uid = $this->sanitizeText( 'uid' );
		// ?: — оператор Elvis, возвращает 'Без названия' если $title пустой
		$title = $this->sanitizeText( 'title' ) ?: 'Без названия';
		// sanitizeInt() — преобразует значение в целое число
		$is_default = $this->sanitizeInt( 'is_default' ) === 1;
		// sanitizeEditorContent() — очищает HTML от вредоносных тегов (wp_kses_post)
		$content = $this->sanitizeEditorContent( 'content' );

		// Создание DTO (Data Transfer Object) для передачи данных в репозиторий
		$dto = new TaskTypeBoilerplateDTO(
			uid: $uid,
			subject_key: $subject_key,
			term_slug: $term_slug,
			title: $title,
			content: $content,
			is_default: $is_default,
		);

		// Определяем isNew и старый заголовок ДО сохранения
		$existing = $this->boilerplates->findBoilerplate( $subject_key, $term_slug, $uid );
		$isNew    = null === $existing;
		$oldLabel = $isNew ? $title : ( $existing->title ?? $title );

		$result = $this->boilerplates->save( $dto );

		if ( $result ) {
			$this->logEvents->dispatch(
				$isNew ? LogEvent::BoilerplateCreated : LogEvent::BoilerplateUpdated,
				new EntityChangedEvent(
					get_current_user_id(),
					$isNew ? OperationType::Create : OperationType::Update,
					EntityType::Boilerplate,
					$uid,
					$oldLabel,
				)
			);
		}

		// respond() — метод трейта Authorizer, отправляет JSON-ответ
		// При успехе — wp_send_json_success(), при ошибке — wp_send_json_error()
		$this->respond(
			$result,
			error_msg: 'Не удалось сохранить шаблон',
			success_msg: 'Шаблон успешно сохранён',
			extra_data: array( 'uid' => $uid )
		);
	}

	/**
	 * Удаляет boilerplate-шаблон по UID.
	 *
	 * @return void
	 */
	public function ajaxDeleteBoilerplate(): void {
		// Проверка прав доступа
		$this->authorize( Nonce::SaveBoilerplate, Capability::ManageSubjects );

		// sanitizeKey() — очищает строку для использования в качестве ключа/слага
		$subject_key = $this->sanitizeKey( 'subject_key' );
		$this->requireStaffSubject( $subject_key );
		$term_slug   = $this->sanitizeKey( 'term_slug' );
		// requireText() — требует наличия текстового значения
		$uid = $this->requireText( 'uid', error: 'UID шаблона обязателен' );

		$existing = $this->boilerplates->findBoilerplate( $subject_key, $term_slug, $uid );
		$oldLabel = $existing?->title;

		// Каскадное удаление через репозиторий
		$result = $this->boilerplates->remove( $subject_key, $term_slug, $uid );

		if ( $result ) {
			$this->logEvents->dispatch(
				LogEvent::BoilerplateDeleted,
				new EntityChangedEvent( get_current_user_id(), OperationType::Delete, EntityType::Boilerplate, $uid, $oldLabel )
			);
		}

		// Отправка ответа
		$this->respond(
			$result,
			error_msg:'Не удалось удалить шаблон',
			success_msg: 'Шаблон успешно удалён'
		);
	}
}
