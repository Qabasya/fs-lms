<?php

declare( strict_types=1 );

namespace Inc\Callbacks\Log;

use Inc\Core\BaseController;
use Inc\DTO\Log\ErrorLogDTO;
use Inc\DTO\Log\LogPageQueryDTO;
use Inc\Enums\Access\Capability;
use Inc\Enums\Log\ErrorCode;
use Inc\Enums\Log\LogChannel;
use Inc\Enums\Wp\Menu;
use Inc\Enums\Wp\Nonce;
use Inc\Services\Log\LogNameResolver;
use Inc\Repositories\WPDBRepositories\Log\LogNameRepository;
use Inc\Services\Log\Pages\ErrorLogPageProvider;
use Inc\Services\Log\Pages\ManageLogView;
use Inc\Shared\Traits\Authorizer;
use Inc\Shared\Traits\Sanitizer;

final class ManageLogsCallbacks extends BaseController {

	use Authorizer;
	use Sanitizer;

	public function __construct( private readonly ErrorLogPageProvider $errors, private readonly ManageLogView $view, private readonly LogNameRepository $names ) {
		parent::__construct();
	}

	public function ajaxGetManageErrorLog(): void {
		// Не расширяем право чтения старой страницы журналов.
		$this->authorizeAll( Nonce::ManageLogs, array( Capability::ManageLmsPlatform, Capability::Admin ) );
		$query = $this->query();
		$data = $this->errors->data( $query, 'POST' );
		$users = $this->names->users( array_column( $data['error_rows'], 'userId' ) );
		$this->success( array(
			'tabs' => $this->tabs(),
			'filters' => (object) $data['error_filters'],
			'page' => $query->page,
			'perPage' => $query->perPage,
			'total' => $data['error_total'],
			'orderby' => $query->orderby,
			'order' => strtolower( $query->order ),
			'codes' => $query->includeOptions ? array_map( fn( string $code ): array => array( 'value' => $code, 'label' => $code . ' — ' . ( ErrorCode::fromCode( $code )?->label() ?? '' ) ), $data['error_codes'] ) : null,
			'rows' => array_map( fn( $row ) => $this->row( $row, $users ), $data['error_rows'] ),
		) );
	}

	public function ajaxGetManageLog(): void {
		$this->authorizeAll( Nonce::ManageLogs, array( Capability::ManageLmsPlatform, Capability::Admin ) );
		$id = $this->sanitizeKey( 'tab' );
		$channel = LogChannel::fromAdminTabId( $id );
		$tab = LogChannel::adminTabs()[ $id ] ?? array();
		if ( ( 'attention' !== $id && ! ManageLogView::supports( $channel ) ) || ! $this->nativeTab( $id, $tab ) ) {
			$this->error( 'Журнал пока недоступен в Управлении.' );
			return;
		}
		$query = $this->query();
		$data = 'attention' === $id ? $this->view->attention( $query ) : $this->view->data( $channel, $query );
		if ( ! $query->includeOptions ) {
			$data['options'] = null;
		}
		$this->success( $data + array(
			'tab' => $id,
			'tabs' => $this->tabs(),
			'page' => $query->page,
			'perPage' => $query->perPage,
			'orderby' => $query->orderby,
			'order' => strtolower( $query->order ),
		) );
	}

	private function nativeTab( string $id, array $tab ): bool {
		if ( 'attention' === $id ) {
			return ( $tab['file'] ?? '' ) === '/components/tabs/logs-tabs/logs-12-attention.php';
		}
		$channel = LogChannel::fromAdminTabId( $id );
		return ( LogChannel::Errors === $channel || ManageLogView::supports( $channel ) )
			&& ( $tab['channel'] ?? null ) === $channel
			&& ( $tab['file'] ?? '' ) === '/components/tabs/logs-tabs/' . $channel->adminTab()['partial'] . '.php'
			&& ! isset( $tab['load'] ) && ! isset( $tab['data'] )
			&& ! isset( $tab['path'] );
	}

	private function tabs(): array {
		$tabs = array();
		foreach ( LogChannel::adminTabs() as $id => $tab ) {
			$tabs[] = array(
				'id' => $id,
				'label' => $tab['label'],
				'native' => $this->nativeTab( $id, $tab ),
				'href' => (string) add_query_arg( array( 'page' => Menu::Logs->value, 'tab' => $id ), admin_url( 'admin.php' ) ),
			);
		}
		return $tabs;
	}

	private function query(): LogPageQueryDTO {
		$orderby = $this->sanitizeKey( 'orderby' );
		return new LogPageQueryDTO(
			page: max( 1, min( 1000000, $this->sanitizeInt( 'paged' ) ) ),
			perPage: 50,
			orderby: in_array( $orderby, array( 'id', 'created_at' ), true ) ? $orderby : 'id',
			order: 'asc' === $this->sanitizeKey( 'order' ) ? 'ASC' : 'DESC',
			dateFrom: $this->sanitizeText( 'date_from' ),
			dateTo: $this->sanitizeText( 'date_to' ),
			actorId: $this->sanitizeInt( 'actor_id' ) ?: null,
			personId: $this->sanitizeInt( 'person_id' ) ?: null,
			includeOptions: ! $this->sanitizeBool( 'skip_options' ),
		);
	}

	private function row( ErrorLogDTO $row, array $users ): array {
		$details = $row->context;
		if ( $row->actorUa ) {
			$details['user_agent'] = $row->actorUa;
		}
		$entries = array();
		foreach ( $details as $key => $value ) {
			$entries[] = array( 'key' => (string) $key, 'value' => is_scalar( $value ) ? (string) $value : (string) wp_json_encode( $value, JSON_UNESCAPED_UNICODE ) );
		}
		return array(
			'id' => $row->id,
			'ref' => $row->ref,
			'date' => LogNameResolver::date( $row->createdAt ),
			'userId' => $row->userId,
			'user' => $row->userId ? html_entity_decode( esc_html( $users[ $row->userId ] ?? '#' . $row->userId ), ENT_QUOTES, 'UTF-8' ) : 'Гость',
			'code' => $row->code,
			'codeLabel' => ErrorCode::fromCode( $row->code )?->label() ?? '',
			'source' => $row->source,
			'message' => $row->message,
			'action' => $row->action,
			'path' => $row->url ? (string) wp_parse_url( $row->url, PHP_URL_PATH ) : '',
			'ip' => $row->actorIp,
			'details' => $entries,
		);
	}
}
