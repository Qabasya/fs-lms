<?php

declare( strict_types=1 );

namespace Inc\Controllers\Log;

use Inc\Controllers\System\AjaxController;
use Inc\Core\DeferredCallbacks;

use Inc\Callbacks\Log\LogArchiveCallbacks;
use Inc\Callbacks\Log\LogsCallbacks;
use Inc\Callbacks\Log\ManageLogsCallbacks;
use Inc\Callbacks\Log\LoginSecurityCallbacks;
use Inc\Enums\Wp\AjaxHook;

/**
 * Class LogsController
 *
 * Контроллер для экспорта логов (аудит и доступ к PII).
 *
 * @package Inc\Controllers
 *
 * ### Основные обязанности:
 *
 * 1. **Регистрация AJAX-обработчиков** — подключение коллбеков для экспорта логов.
 *
 * ### Архитектурная роль:
 *
 * Наследует AjaxController для регистрации AJAX-хуков.
 * Делегирует бизнес-логику LogsCallbacks.
 *
 * ### Экспортируемые логи:
 *
 * - **AuditLog** — системный журнал действий пользователей
 * - **PiiAccessLog** — журнал доступа к персональным данным
 *
 * Экспорт доступен только пользователям с правами Capability::Admin.
 */
class LogsController extends AjaxController {

	/** Регистрирует обработчики без преждевременной сборки графа экспорта и журналов. */
	public function __construct( private readonly DeferredCallbacks $deferred ) {
		parent::__construct();
	}

	/**
	 * Регистрирует все компоненты контроллера.
	 *
	 * @return void
	 */
	public function register(): void {
		// Регистрация AJAX-обработчиков (унаследовано из AjaxController)
		parent::register();
	}

	/**
	 * Возвращает список AJAX-действий для регистрации.
	 *
	 * @return array
	 */
	protected function ajaxActions(): array {
		return array(
			// Доменный экспорт
			$this->deferred->ajax( AjaxHook::ExportGroups, LogsCallbacks::class ),
			$this->deferred->ajax( AjaxHook::ExportStudents, LogsCallbacks::class ),
			$this->deferred->ajax( AjaxHook::ExportParents, LogsCallbacks::class ),
			$this->deferred->ajax( AjaxHook::ExportArchive, LogsCallbacks::class ),
			// Журналы
			$this->deferred->ajax( AjaxHook::ExportEntityAuditLog, LogsCallbacks::class ),
			$this->deferred->ajax( AjaxHook::ExportEnrollmentLog, LogsCallbacks::class ),
			$this->deferred->ajax( AjaxHook::ExportPiiLog, LogsCallbacks::class ),
			$this->deferred->ajax( AjaxHook::ExportExportLog, LogsCallbacks::class ),
			$this->deferred->ajax( AjaxHook::ExportDataChangeLog, LogsCallbacks::class ),
			$this->deferred->ajax( AjaxHook::ExportConsentChangeLog, LogsCallbacks::class ),
			$this->deferred->ajax( AjaxHook::ExportEmailLog, LogsCallbacks::class ),
			$this->deferred->ajax( AjaxHook::ExportAuthLog, LogsCallbacks::class ),
			$this->deferred->ajax( AjaxHook::UnlockLoginIp, LoginSecurityCallbacks::class ),
			$this->deferred->ajax( AjaxHook::GetManageLog, ManageLogsCallbacks::class ),
			$this->deferred->ajax( AjaxHook::GetManageErrorLog, ManageLogsCallbacks::class ),
			$this->deferred->ajax( AjaxHook::ExportErrorLog, LogsCallbacks::class ),
			// Месячный архив тяжёлых журналов
			$this->deferred->ajax( AjaxHook::GetLogArchiveStatus, LogArchiveCallbacks::class ),
			$this->deferred->ajax( AjaxHook::ExportLogArchive, LogArchiveCallbacks::class ),
			$this->deferred->ajax( AjaxHook::PurgeLogArchive, LogArchiveCallbacks::class ),
		);
	}
}
