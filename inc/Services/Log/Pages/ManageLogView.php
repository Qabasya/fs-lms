<?php

declare( strict_types=1 );

namespace Inc\Services\Log\Pages;

use Inc\DTO\Log\LogPageQueryDTO;
use Inc\Enums\Auth\AuthAction;
use Inc\Enums\Auth\AuthResult;
use Inc\Enums\Auth\LoginFailReason;
use Inc\Enums\Log\EntityType;
use Inc\Enums\Log\OperationType;
use Inc\Enums\Email\EmailTemplateType;
use Inc\Enums\Exam\ExamLogAction;
use Inc\DTO\Log\ExamLogDTO;
use Inc\DTO\Log\ContentReportLogDTO;
use Inc\Enums\Export\DataFieldType;
use Inc\Enums\Export\ExportActionType;
use Inc\Enums\Export\ExportTarget;
use Inc\Enums\Log\LogChannel;
use Inc\Enums\Person\ConsentType;
use Inc\Enums\Person\PiiAccessReason;
use Inc\Services\Log\LogNameResolver;
use Inc\Repositories\WPDBRepositories\Log\LogNameRepository;
use Inc\Managers\Wp\PostManager;

/** Explicit display projections: never serialize complete log DTOs into the SPA. */
readonly class ManageLogView {

	public function __construct(
		private PiiAccessLogPageProvider $pii,
		private ExportLogPageProvider $export,
		private DataChangeLogPageProvider $changes,
		private ConsentChangeLogPageProvider $consents,
		private EmailLogPageProvider $email,
		private EntityAuditLogPageProvider $entities,
		private EnrollmentAuditLogPageProvider $enrollment,
		private AuthLogPageProvider $auth,
		private ContentReportLogPageProvider $reports,
		private ExamLogPageProvider $exams,
		private AttentionLogPageProvider $attention,
		private LogNameRepository $names,
		private PostManager $posts,
	) {}

	public static function supports( ?LogChannel $channel ): bool {
		return in_array( $channel, array( LogChannel::PiiAccess, LogChannel::Export, LogChannel::DataChange, LogChannel::ConsentChange, LogChannel::Email, LogChannel::EntityAudit, LogChannel::EnrollmentAudit, LogChannel::Auth, LogChannel::ContentReports, LogChannel::Exams ), true );
	}

	public function data( LogChannel $channel, LogPageQueryDTO $query ): array {
		switch ( $channel ) {
			case LogChannel::PiiAccess:
				$data = $this->pii->data( $query );
				$users = $this->names->users( array_column( $data['pii_rows'], 'actorUserId' ) );
				$persons = $this->names->persons( array_column( $data['pii_rows'], 'personId' ) );
				return $this->view( 'pii', $data, array(), array_map( fn( $row ) => $this->base( $row ) + array(
					'actor' => $this->name( $users, $row->actorUserId ),
					'person' => $this->name( $persons, $row->personId, 'Person #' ),
					'fields' => implode( ', ', array_map( fn( $field ) => DataFieldType::tryFrom( trim( $field ) )?->label() ?? trim( $field ), explode( ',', $row->fieldsAccessed ) ) ),
					'reason' => PiiAccessReason::tryFrom( $row->accessReason )?->label() ?? $row->accessReason,
					'ip' => $row->actorIp,
				), $data['pii_rows'] ) );
			case LogChannel::Export:
				$data = $this->export->data( $query, 'POST' );
				$users = $this->names->users( array_column( $data['export_rows'], 'actorUserId' ) );
				$targets = $this->exportPreviews( $data['export_rows'] );
				return $this->view( 'export', $data, array(
					'actor_id' => $this->options( $data['export_actor_options'] ),
					'data_type' => $this->enumOptions( $data['export_data_types'], ExportTarget::class ),
				), array_map( fn( $row ) => $this->base( $row ) + array(
					'actor' => $this->name( $users, $row->actorUserId ),
					'type' => ExportTarget::tryFrom( $row->dataType )?->label() ?? $row->dataType,
					'action' => ExportActionType::tryFrom( $row->actionType )?->label() ?? $row->actionType,
					'targets' => $targets[ $row->id ],
					'ip' => $row->actorIp,
				), $data['export_rows'] ) );
			case LogChannel::DataChange:
				$data = $this->changes->data( $query );
				$users = $this->names->users( array_column( $data['data_change_rows'], 'actorUserId' ) );
				$persons = $this->names->persons( array_column( $data['data_change_rows'], 'targetPersonId' ) );
				return $this->view( 'data_change', $data, array(
					'actor_id' => $this->options( $data['data_change_actor_options'] ),
					'person_id' => $this->options( $data['data_change_person_options'] ),
				), array_map( fn( $row ) => $this->base( $row ) + array(
					'actor' => $this->name( $users, $row->actorUserId ),
					'person' => $this->name( $persons, $row->targetPersonId, 'Person #' ),
					'field' => DataFieldType::tryFrom( $row->fieldName )?->label() ?? $row->fieldName,
					'old' => $row->oldValueEnc ? '••••••' : '—',
					'new' => $row->newValueEnc ? '••••••' : '—',
				), $data['data_change_rows'] ) );
			case LogChannel::ConsentChange:
				$data = $this->consents->data( $query, 'POST' );
				return $this->view( 'consent', $data, array(
					'consent_type' => $this->enumOptions( $data['consent_type_options'], ConsentType::class ),
				), array_map( fn( $row ) => $this->base( $row ) + array(
					'type' => ConsentType::tryFrom( $row->consentType )?->label() ?? $row->consentType,
					'hash' => $row->newHash ? substr( $row->newHash, 0, 32 ) . '…' : '—',
					'ip' => $row->actorIp ?? '—',
					'ua' => $row->actorUa ?? '—',
				), $data['consent_rows'] ) );
			case LogChannel::Email:
				$data = $this->email->data( $query, 'POST' );
				$users = $this->names->users( array_column( $data['email_rows'], 'actorUserId' ) );
				$persons = $this->names->persons( array_column( $data['email_rows'], 'targetPersonId' ) );
				$emails = $this->names->identifiers( array_column( array_filter( $data['email_rows'], static fn( $row ) => ! $row->targetPersonId ), 'recipientEmail' ), false );
				return $this->view( 'email', $data, array(
					'email_type' => $this->enumOptions( $data['email_type_options'], EmailTemplateType::class ),
					'person_id' => $this->options( $data['email_person_options'] ),
				), array_map( fn( $row ) => $this->base( $row ) + array(
					'actor' => $this->name( $users, $row->actorUserId ),
					'type' => EmailTemplateType::tryFrom( $row->emailType )?->label() ?? $row->emailType,
					'person' => $row->targetPersonId ? $this->name( $persons, $row->targetPersonId, 'Person #' ) : $this->identifier( $emails, $row->recipientEmail ),
					'email' => $row->recipientEmail ?: '—',
					'status' => $row->status,
				), $data['email_rows'] ) );
			case LogChannel::EntityAudit:
				$data = $this->entities->data( $query, 'POST' );
				$users = $this->names->users( array_column( $data['entity_audit_rows'], 'actorUserId' ) );
				$entities = $this->entityNames( $data['entity_audit_rows'] );
				return $this->view( 'entity_audit', $data, array(
					'actor_id' => $this->options( $data['entity_audit_actor_options'] ),
					'operation' => $this->enumOptions( $data['entity_audit_operations'], OperationType::class ),
					'entity_type' => $this->enumOptions( $data['entity_audit_types'], EntityType::class ),
				), array_map( fn( $row ) => $this->base( $row ) + array(
					'actor' => $this->name( $users, $row->actorUserId ),
					'operation' => $row->operation->label(),
					'type' => $row->entityType?->label() ?? $row->entityTypeRaw,
					'entity' => $this->entityName( $row, $entities ),
					'entityId' => $row->entityId,
					'old' => OperationType::Update === $row->operation ? ( $row->oldLabel ?? '' ) : '',
					'ip' => $row->actorIp,
				), $data['entity_audit_rows'] ) );
			case LogChannel::EnrollmentAudit:
				$data = $this->enrollment->data( $query, 'POST' );
				$users = $this->names->users( array_column( $data['audit_rows'], 'actorUserId' ) );
				$persons = $this->names->persons( array_column( array_filter( $data['audit_rows'], static fn( $row ) => 'application' !== $row->targetType ), 'targetId' ) );
				$groupIds = array_map( fn( $row ) => (int) ( $this->enrollmentDetails( $row )['group_id'] ?? 0 ), $data['audit_rows'] );
				$groups = $this->names->groups( $groupIds );
				return $this->view( 'audit', $data, array(
					'action_filter' => array_map( fn( string $value ): array => array( 'value' => $value, 'label' => LogNameResolver::auditActionLabel( $value ) ), $data['audit_actions'] ),
					'actor_id' => $this->options( $data['audit_actor_options'] ),
				), array_map( fn( $row ) => $this->enrollmentRow( $row, $users, $persons, $groups ), $data['audit_rows'] ) );
			case LogChannel::Auth:
				$data = $this->auth->data( $query, 'POST' );
				$logins = $this->names->identifiers( array_column( $data['auth_rows'], 'loginIdentifier' ), true );
				return $this->view( 'auth', $data, array(
					'action_filter' => $this->enumOptions( $data['auth_actions'], AuthAction::class ),
					'result' => $this->enumOptions( array_column( AuthResult::cases(), 'value' ), AuthResult::class ),
					'reason' => $this->enumOptions( array_column( LoginFailReason::cases(), 'value' ), LoginFailReason::class ),
				), array_map( fn( $row ) => $this->base( $row ) + array(
					'login' => $this->identifier( $logins, $row->loginIdentifier ),
					'action' => AuthAction::tryFrom( $row->action )?->label() ?? $row->action,
					'result' => $row->result,
					'resultLabel' => AuthResult::tryFrom( $row->result )?->label() ?? $row->result,
					'reason' => $row->reasonLabel(),
					'details' => $row->detailLines(),
					'ua' => $row->actorUa,
					'ip' => $row->actorIp,
				), $data['auth_rows'] ) );
			case LogChannel::ContentReports:
				$data = $this->reports->data( $query );
				$titles = $this->postTitles( array_column( $data['report_rows'], 'postId' ) );
				return $this->view( 'report', $data, array(), array_map( fn( $row ) => $this->reportRow( $row, $titles ), $data['report_rows'] ) );
			case LogChannel::Exams:
				$data = $this->exams->data( $query, 'POST' );
				return $this->view( 'exam', $data, array(
					'action_filter' => $this->enumOptions( $data['exam_actions'], ExamLogAction::class ),
					'result' => array( array( 'value' => 'success', 'label' => 'Успех' ), array( 'value' => 'failure', 'label' => 'Отказ / сбой' ) ),
				), array_map( fn( $row ) => $this->examRow( $row, $data['exam_names'] ), $data['exam_rows'] ) );
			default:
				throw new \InvalidArgumentException( 'Unsupported log channel' );
		}
	}

	public function attention( LogPageQueryDTO $query ): array {
		return $this->attention->data( $query, 'POST' );
	}

	private function reportRow( ContentReportLogDTO $row, array $titles ): array {
		$title = $titles[ $row->postId ] ?? '';
		$url = $row->url ?? '';
		// Reports are submitted by readers; allow only ordinary web links in the manager.
		$parts = wp_parse_url( $url );
		$safeUrl = is_array( $parts ) && in_array( strtolower( $parts['scheme'] ?? '' ), array( 'http', 'https' ), true ) && ! empty( $parts['host'] )
			? esc_url_raw( $url ) : '';
		return $this->base( $row ) + array(
			'title' => '' !== $title ? $title : $url,
			'url' => $safeUrl,
			'message' => $row->message,
		);
	}

	private function examRow( ExamLogDTO $row, array $names ): array {
		$labels = array(
			'school_name' => 'Школа', 'teacher_name' => 'Преподаватель', 'grade' => 'Класс',
			'discount_percent' => 'Скидка, %', 'scheduled_at_utc' => 'Начало (UTC)',
			'room_id' => 'Кабинет (ID)', 'assessment_id' => 'Вариант (ID)', 'visible_to_students' => 'Виден ученикам (1 — да)',
		);
		$details = array();
		foreach ( $row->context as $key => $value ) {
			if ( 'changes' === $key && is_array( $value ) ) {
				foreach ( $value as $field => $pair ) {
					if ( is_array( $pair ) ) {
						$details[] = ( $labels[ $field ] ?? $field ) . ': «' . $this->detailText( $pair[0] ?? '' ) . '» → «' . $this->detailText( $pair[1] ?? '' ) . '»';
					}
				}
			} else {
				$details[] = $key . ': ' . $this->detailText( $value );
			}
		}
		$actor = match ( $row->actorType ) {
			'guest' => 'Гость',
			'system' => 'Система',
			default => ( $names['actors'][ $row->actorUserId ?? 0 ] ?? '' ) ?: ( $row->actorLabel ?? 'Пользователь #' . (int) $row->actorUserId ),
		};
		$event = $names['events'][ $row->eventId ?? 0 ] ?? '';
		$session = $names['sessions'][ $row->sessionId ?? 0 ] ?? '';
		return $this->base( $row ) + array(
			'action' => ExamLogAction::tryFrom( $row->action )?->label() ?? $row->action,
			'details' => $details,
			'actor' => $actor,
			'person' => $row->subjectLabel ?? '—',
			'event' => $event,
			'session' => '' !== $session ? mysql2date( 'd.m.Y H:i', $session ) : '',
			'result' => $row->result,
			'ip' => $row->actorIp,
		);
	}

	private function detailText( mixed $value ): string {
		return is_scalar( $value ) ? (string) $value : (string) wp_json_encode( $value, JSON_UNESCAPED_UNICODE );
	}

	private function enrollmentRow( \Inc\DTO\Log\AuditLogDTO $row, array $users, array $persons, array $groups ): array {
		$details = $this->enrollmentDetails( $row );
		$groupId = $details['group_id'] ?? null;
		return $this->base( $row ) + array(
			'actor' => $this->name( $users, $row->actorUserId ),
			'action' => LogNameResolver::auditActionLabel( $row->action ),
			'note' => is_string( $details['note'] ?? null ) ? $details['note'] : '',
			'person' => 'application' === $row->targetType ? 'Заявка №' . (int) $row->targetId : $this->name( $persons, $row->targetId, 'Person #' ),
			'group' => $groupId ? $this->text( esc_html( ( $groups[ (int) $groupId ] ?? '' ) ?: '#' . (int) $groupId ) ) : '—',
			'ip' => $row->actorIp,
		);
	}

	/** Keep previews bounded to the three names that are actually shown. */
	private function exportPreviews( array $rows ): array {
		$idsByType = $decoded = $names = $previews = array();
		foreach ( $rows as $row ) {
			$values = json_decode( $row->targetIdsJson ?? '', true );
			if ( ! in_array( $row->dataType, array( 'groups', 'students', 'parents', 'archive' ), true ) || ! is_array( $values ) || ! array_is_list( $values ) ) {
				$previews[ $row->id ] = LogNameResolver::exportTargets( $row->dataType, $row->targetIdsJson, 3 );
				continue;
			}
			$ids = array_values( array_filter( array_map( 'intval', $values ) ) );
			$decoded[ $row->id ] = $ids;
			$idsByType[ $row->dataType ] = array_merge( $idsByType[ $row->dataType ] ?? array(), array_slice( $ids, 0, 3 ) );
		}
		foreach ( $idsByType as $type => $ids ) {
			$names[ $type ] = $this->names->exportTargets( $type, $ids );
		}
		foreach ( $rows as $row ) {
			if ( ! isset( $decoded[ $row->id ] ) ) {
				continue;
			}
			$ids = $decoded[ $row->id ];
			$labels = array_map( static function( int $id ) use ( $row, $names ): string {
				$name = trim( $names[ $row->dataType ][ $id ] ?? '' );
				return '' !== $name ? $name : '#' . $id;
			}, array_slice( $ids, 0, 3 ) );
			$previews[ $row->id ] = $labels ? implode( ', ', $labels ) . ( count( $ids ) > 3 ? ' …' : '' ) : '—';
		}
		return $previews;
	}

	private function enrollmentDetails( \Inc\DTO\Log\AuditLogDTO $row ): array {
		$details = $row->detailsJson ? json_decode( $row->detailsJson, true ) : array();
		return is_array( $details ) ? $details : array();
	}

	private function name( array $names, ?int $id, string $fallback = '#' ): string {
		return $id ? $this->text( esc_html( $names[ $id ] ?? $fallback . $id ) ) : '—';
	}

	private function identifier( array $names, ?string $identifier ): string {
		return $identifier ? $this->text( esc_html( $names[ $identifier ] ?? $identifier ) ) : '—';
	}

	private function postTitles( array $ids ): array {
		$ids = array_values( array_unique( array_filter( $ids ) ) );
		if ( array() !== $ids ) {
			$this->posts->primePostCache( $ids );
		}
		$titles = array();
		foreach ( $ids as $id ) {
			$titles[ $id ] = get_the_title( $id );
		}
		return $titles;
	}

	private function entityNames( array $rows ): array {
		$posts = $groups = $persons = array();
		foreach ( $rows as $row ) {
			if ( in_array( $row->entityTypeRaw, array( 'task', 'article', 'problem' ), true ) ) {
				$posts[] = $row->entityId;
			} elseif ( 'group' === $row->entityTypeRaw ) {
				$groups[] = $row->entityId;
			} elseif ( in_array( $row->entityTypeRaw, array( 'student', 'parent', 'teacher' ), true ) ) {
				$persons[] = $row->entityId;
			}
		}
		return array( 'posts' => $this->postTitles( $posts ), 'groups' => $this->names->groups( $groups ), 'persons' => $this->names->persons( $persons ) );
	}

	private function entityName( object $row, array $names ): string {
		$id = $row->entityId;
		$fallback = $row->oldLabel ?: ( $id ? '#' . $id : '—' );
		if ( ! $id ) {
			return $this->text( esc_html( $fallback ) );
		}
		if ( in_array( $row->entityTypeRaw, array( 'task', 'article', 'problem' ), true ) ) {
			return $this->text( esc_html( ( $names['posts'][ $id ] ?? '' ) ?: '#' . $id ) );
		}
		if ( 'group' === $row->entityTypeRaw ) {
			return $this->text( esc_html( ( $names['groups'][ $id ] ?? '' ) ?: $fallback ) );
		}
		if ( in_array( $row->entityTypeRaw, array( 'student', 'parent', 'teacher' ), true ) ) {
			return $this->name( $names['persons'], $id, 'Person #' );
		}
		return $this->text( esc_html( $fallback ) );
	}

	private function base( object $row ): array {
		return array( 'id' => $row->id, 'date' => LogNameResolver::date( $row->createdAt ) );
	}

	private function text( string $value ): string {
		return html_entity_decode( $value, ENT_QUOTES, 'UTF-8' );
	}

	private function view( string $prefix, array $data, array $options, array $rows ): array {
		$filters = $data[ $prefix . '_filters' ];
		// Form names, URL and export action share a contract; repository names stay internal.
		foreach ( array( 'actor_user_id' => 'actor_id', 'target_person_id' => 'person_id', 'action' => 'action_filter' ) as $from => $to ) {
			if ( isset( $filters[ $from ] ) ) {
				$filters[ $to ] = $filters[ $from ];
				unset( $filters[ $from ] );
			}
		}
		return array(
			'filters' => (object) $filters,
			'total' => $data[ $prefix . '_total' ],
			'options' => (object) $options,
			'rows' => $rows,
		);
	}

	private function options( array $values ): array {
		$options = array();
		foreach ( $values as $value => $label ) {
			$options[] = array( 'value' => (string) $value, 'label' => $label );
		}
		return $options;
	}

	private function enumOptions( array $values, string $enum ): array {
		return array_map( fn( string $value ): array => array( 'value' => $value, 'label' => $enum::tryFrom( $value )?->label() ?? $value ), $values );
	}
}
