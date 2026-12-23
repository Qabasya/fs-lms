<?php

declare( strict_types=1 );

namespace Inc\Services\Log\Pages;

use Inc\DTO\Log\LogPageQueryDTO;
use Inc\Repositories\WPDBRepositories\Log\AttentionLogRepository;
use Inc\Services\Profile\AttentionLogService;
use Inc\Shared\Traits\Sanitizer;

/** Attention is a separate history, not a LogChannel: keep its filters and local-time bounds. */
readonly class AttentionLogPageProvider {

	use Sanitizer;

	public function __construct( private AttentionLogRepository $repository ) {}

	public function data( LogPageQueryDTO $query, string $source = 'GET' ): array {
		$page = 'GET' === $source ? max( 1, min( 1000000, $this->sanitizeInt( 'attention_page', 'GET' ) ) ) : $query->page;
		$filters = array_filter( array(
			'role' => $this->sanitizeKey( 'role', $source ),
			'event_type' => $this->sanitizeKey( 'event_type', $source ),
			'actor_name' => $this->sanitizeText( 'actor_name', $source ),
			'date_from' => 'GET' === $source ? $this->sanitizeText( 'from', 'GET' ) : $query->dateFrom,
			'date_to' => 'GET' === $source ? $this->sanitizeText( 'to', 'GET' ) : $query->dateTo,
		), static fn( $value ) => '' !== $value );
		$data = $this->repository->page( $filters, $page, $query->perPage );
		$options = array();
		foreach ( AttentionLogService::LABELS as $value => $label ) {
			$options[] = array( 'value' => $value, 'label' => $label );
		}
		return array(
			'filters' => (object) $filters,
			'page' => $page,
			'perPage' => $query->perPage,
			'total' => $data['total'],
			'options' => array(
				'role' => array( array( 'value' => 'student', 'label' => 'Ученик' ), array( 'value' => 'staff', 'label' => 'Сотрудник' ) ),
				'event_type' => $options,
			),
			'rows' => array_map( static fn( $row ) => array(
				'id' => (int) $row->id,
				'date' => get_date_from_gmt( $row->created_at, 'd.m.Y H:i:s' ),
				'role' => 'student' === $row->actor_role ? 'Ученик' : 'Сотрудник',
				'actor' => $row->actor_name,
				'type' => AttentionLogService::LABELS[ $row->event_type ] ?? $row->event_type,
				'description' => AttentionLogService::displayDescription( $row->description, $row->actor_name, $row->event_type ),
			), $data['rows'] ),
		);
	}
}
