<?php

declare( strict_types=1 );

namespace Inc\Modules\AdSync\Callbacks;

use Inc\Core\BaseController;
use Inc\Enums\Access\Capability;
use Inc\Enums\Wp\Nonce;
use Inc\Modules\AdSync\Config\AdSyncConfig;
use Inc\Modules\AdSync\Controllers\AdSyncSettingsController;
use Inc\Modules\AdSync\Repositories\AdOutboxRepository;
use Inc\Modules\AdSync\Repositories\AdSyncStateRepository;
use Inc\Modules\AdSync\Services\AdDeliveryService;
use Inc\Modules\AdSync\Services\AdExclusionService;
use Inc\Modules\AdSync\Services\AdFullSyncService;
use Inc\Repositories\OptionsRepositories\SubjectRepository;
use Inc\Shared\PluginLogger;
use Inc\Shared\Traits\Authorizer;
use Inc\Shared\Traits\Sanitizer;

/**
 * Class AdSyncSettingsCallbacks
 *
 * AJAX-обработчики настроек модуля AdSync.
 * Включение/выключение модуля перенесено на Dashboard (fs_lms_module_toggle_ad_sync).
 * HMAC-секрет генерируется на клиенте и не хранится в БД. Сохраняемые поля:
 * `provision_subjects` (направления с доменными учётками), `server_url` (адрес
 * сервера в офисе), `reconcile_apply` (сверка отключает лишние учётки), `excluded_usernames` (логины без AD).
 * Плюс действия над доставкой: проверка соединения, отправка сейчас, «мёртвые» — в очередь.
 *
 * @package Inc\Modules\AdSync\Callbacks
 */
class AdSyncSettingsCallbacks extends BaseController {

	use Authorizer;
	use Sanitizer;

	public function __construct(
		private readonly AdSyncConfig       $config,
		private readonly SubjectRepository  $subjects,
		private readonly AdDeliveryService  $delivery,
		private readonly AdOutboxRepository $outbox,
		private readonly AdExclusionService $exclusions,
		private readonly AdFullSyncService $fullSync,
		private readonly AdSyncStateRepository $state,
	) {
		parent::__construct();
	}

	public function ajaxManageSettings(): void {
		$this->authorize( Nonce::ManageSettings, Capability::ManageLmsPlatform );
		if ( ! $this->config->isEnabled() ) {
			$this->error( 'Модуль AD выключен.' );
			return;
		}

		$status = $this->manageStatus();
		if ( $this->sanitizeBool( 'status_only' ) ) {
			$this->success( array( 'status' => $status ) );
			return;
		}

		$this->success( array(
			'status' => $status,
			'server_url' => $this->config->serverUrl(),
			'hmac_configured' => '' !== $this->config->hmacSecret(),
			'cert_status' => $this->config->hasServerCert() ? 'configured' : ( '' !== $this->config->serverCertPath() ? 'missing' : 'unset' ),
			'excluded_usernames' => $this->config->excludedUsernames(),
			'provision_subjects' => $this->config->provisionSubjects(),
			'subjects' => array_values( array_map( static fn( $subject ): array => array(
				'key' => $subject->key, 'name' => $subject->name, 'archived' => $subject->archived,
			), $this->subjects->readAll() ) ),
			'reconcile_apply' => $this->config->reconcileApply(),
			'edit' => $this->hasCapability( Capability::Admin ) ? array(
				'nonce' => Nonce::Config->create(), 'actions' => array(
					'save' => AdSyncSettingsController::SAVE_ACTION,
					'check' => AdSyncSettingsController::CHECK_ACTION,
					'flush' => AdSyncSettingsController::FLUSH_ACTION,
					'retry' => AdSyncSettingsController::RETRY_ACTION,
					'sync' => AdSyncSettingsController::SYNC_ACTION,
				),
			) : null,
		) );
	}

	private function manageStatus(): array {
		$state = $this->state->get();
		$pausedUntil = $this->state->pausedUntil();
		return array(
			'counts' => $this->outbox->countByStatus(),
			'last_delivery' => ! empty( $state['last_delivery_at'] ) ? wp_date( 'd.m.Y H:i', (int) $state['last_delivery_at'] ) : '',
			'paused_until' => $pausedUntil > 0 ? wp_date( 'd.m.Y H:i', $pausedUntil ) : '',
			'last_error' => (string) ( $state['last_error'] ?? '' ),
			'last_reconcile' => ! empty( $state['last_reconcile_at'] ) ? wp_date( 'd.m.Y H:i', (int) $state['last_reconcile_at'] ) : '',
			'last_reconcile_result' => (string) ( $state['last_reconcile_result'] ?? '' ),
		);
	}

	public function ajaxSaveSettings(): void {
		$this->authorize( Nonce::Config, Capability::Admin );

		$raw = $this->unslashArray( 'provision_subjects' );

		// Валидация по readAll() (не readActive): уже сохранённый архивный предмет не должен выпадать молча.
		$validKeys = array_map( static fn( $s ) => $s->key, $this->subjects->readAll() );
		$keys      = array();
		foreach ( $raw as $key ) {
			$key = $this->sanitizeKeyValue( $key );
			if ( '' !== $key && in_array( $key, $validKeys, true ) ) {
				$keys[] = $key;
			}
		}

		$serverUrl = trim( $this->sanitizeText( 'server_url' ) );
		if ( '' !== $serverUrl && ! $this->isServerUrl( $serverUrl ) ) {
			$this->error( 'Адрес сервера — вида https://92.101.127.156:8443, только HTTPS.' );
			return;
		}

		$excluded = preg_split( '/[\s,;]+/u', trim( $this->sanitizeText( 'excluded_usernames' ) ), -1, PREG_SPLIT_NO_EMPTY );
		$excluded = is_array( $excluded ) ? $excluded : array();
		try {
			$result = $this->exclusions->save( $excluded );
		} catch ( \RuntimeException $error ) {
			$this->error( $error->getMessage() );
			return;
		}
		$this->config->save( array(
			'provision_subjects' => array_values( array_unique( $keys ) ),
			'server_url'         => rtrim( $serverUrl, '/' ),
			'reconcile_apply'    => $this->sanitizeBool( 'reconcile_apply' ),
		) );

		$this->success(
			array(
				'message' => sprintf( 'Настройки сохранены. Отменено заданий: %d. Удалений из домена в очереди: %d.', $result['cancelled'], $result['queued'] ),
				'counts'  => $this->outbox->countByStatus(),
			)
		);
	}

	/** Полная синхронизация: start, step и finish — отдельные короткие запросы. */
	public function ajaxFullSync(): void {
		$this->authorize( Nonce::Config, Capability::Admin );
		if ( ! $this->config->isEnabled() ) {
			$this->error( 'Модуль AD выключен.' );
			return;
		}
		try {
			$result = match ( $this->sanitizeKey( 'phase' ) ) {
				'start' => $this->fullSync->start(),
				'step' => $this->fullSync->step( $this->requireText( 'run_id' ) ),
				'finish' => $this->fullSync->finish( $this->requireText( 'run_id' ) ),
				default => throw new \RuntimeException( 'Неизвестный этап синхронизации.' ),
			};
		} catch ( \Throwable $error ) {
			if ( ! $error instanceof \RuntimeException ) {
				PluginLogger::exception( 'AdFullSync', $error, array(), true );
			}
			$this->error( $error instanceof \RuntimeException ? $error->getMessage() : 'Не удалось завершить синхронизацию. Задания остаются в очереди; повторный запуск продолжит прогон.' );
			return;
		}
		$this->success( $result );
	}

	/** Проверка соединения с сервером в офисе. */
	public function ajaxCheckConnection(): void {
		$this->authorize( Nonce::Config, Capability::Admin );

		$result = $this->delivery->checkConnection();
		$result['ok'] ? $this->success( $result ) : $this->error( $result['message'] );
	}

	/** Отправить очередь сейчас, не дожидаясь cron (и паузы простоя). */
	public function ajaxDeliverNow(): void {
		$this->authorize( Nonce::Config, Capability::Admin );

		$report  = $this->delivery->deliverPending( 50, true );
		$message = sprintf( 'Отправлено: %d, ошибок: %d, без данных: %d, отменено устаревших: %d.', $report['sent'], $report['failed'], $report['dead'], $report['cancelled'] ?? 0 )
			. ( '' !== $report['skipped'] ? ' ' . $report['skipped'] : '' );

		$this->success( array( 'message' => $message, 'counts' => $this->outbox->countByStatus() ) );
	}

	/** «Мёртвые» задания — снова в очередь. */
	public function ajaxRetryDead(): void {
		$this->authorize( Nonce::Config, Capability::Admin );

		try {
			$result = $this->delivery->retryDead();
		} catch ( \RuntimeException $error ) {
			$this->error( $error->getMessage() );
			return;
		}
		$this->success( array(
			'message' => sprintf( 'Возвращено в очередь: %d. Отменено устаревших заданий: %d.', $result['retried'], $result['cancelled'] ),
			'counts'  => $this->outbox->countByStatus(),
		) );
	}

	/** https://хост[:порт][/путь] — сайт ходит в офис только по HTTPS. */
	private function isServerUrl( string $url ): bool {
		$parts = wp_parse_url( $url );

		return is_array( $parts )
			&& 'https' === ( $parts['scheme'] ?? '' )
			&& '' !== ( $parts['host'] ?? '' )
			&& ! isset( $parts['query'] )
			&& ! isset( $parts['user'] );
	}
}
