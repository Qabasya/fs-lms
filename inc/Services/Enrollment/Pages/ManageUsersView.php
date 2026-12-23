<?php

declare( strict_types=1 );

namespace Inc\Services\Enrollment\Pages;

use Inc\DTO\Lead\LeadDTO;
use Inc\Enums\Access\UserRole;
use Inc\Enums\Lead\LeadRejectReason;
use Inc\Enums\Lead\LeadVerdict;
use Inc\Repositories\OptionsRepositories\SubjectRepository;
use Inc\Repositories\OptionsRepositories\UserRepository;
use Inc\Repositories\WPDBRepositories\GroupsRepository;
use Inc\Repositories\WPDBRepositories\LeadRepository;
use Inc\Services\Security\PiiCryptoService;

/** Read-only projections for directory tables; never return encrypted blobs or complete user objects. */
class ManageUsersView {
	public const PER_PAGE = 20;

	public function __construct(
		private readonly LeadRepository $leads,
		private readonly PiiCryptoService $crypto,
		private readonly GroupsRepository $groups,
		private readonly SubjectRepository $subjects,
		private readonly UserRepository $users,
	) {}

	public function leads( int $page, array $filters ): array {
		$filters = array_filter( array(
			'verdict' => LeadVerdict::tryFrom( $filters['lead_verdict'] ?? '' )?->value ?? '',
			'reason' => LeadRejectReason::tryFrom( $filters['lead_reason'] ?? '' )?->value ?? '',
			'subnet' => $filters['subnet'] ?? '',
		) );
		$total = $this->leads->count( $filters );
		$page = self::validPage( $page, $total );
		return array(
			'page' => $page,
			'perPage' => self::PER_PAGE,
			'total' => $total,
			'filters' => array( 'lead_verdict' => $filters['verdict'] ?? '', 'lead_reason' => $filters['reason'] ?? '', 'subnet' => $filters['subnet'] ?? '' ),
			'options' => array(
				'lead_verdict' => array_map( static fn( LeadVerdict $v ): array => array( 'value' => $v->value, 'label' => $v->label() ), LeadVerdict::cases() ),
				'lead_reason' => array_map( static fn( LeadRejectReason $r ): array => array( 'value' => $r->value, 'label' => $r->label() ), LeadRejectReason::cases() ),
			),
			'topSubnets' => (object) $this->leads->topSubnets(),
			'rows' => array_map( $this->leadRow( ... ), $this->leads->list( $filters, $page, self::PER_PAGE ) ),
		);
	}

	private function leadRow( LeadDTO $lead ): array {
		$captchaLabels = array( 'passed' => 'Пройдена', 'failed' => 'Не пройдена', 'unavailable' => 'Яндекс не ответил', 'skipped' => 'Не загрузилась', 'off' => 'Выключена' );
		$captcha = ( $captchaLabels[ $lead->captcha ] ?? $lead->captcha ) . ( $lead->captchaChallenge ? ', задание' : '' );
		$phone = $this->decrypt( $lead->phoneEnc );
		$digits = (string) preg_replace( '/\D+/', '', $phone );
		if ( '' !== $digits ) {
			$phone = '+' . ( 11 === strlen( $digits ) && '8' === $digits[0] ? '7' . substr( $digits, 1 ) : $digits );
		}
		return array(
			'id' => $lead->id,
			'date' => get_date_from_gmt( $lead->receivedAt, 'd.m.Y H:i:s' ),
			'name' => $this->decrypt( $lead->nameEnc ),
			'phone' => $phone,
			'verdict' => $lead->verdict->value,
			'verdictLabel' => $lead->verdict->label(),
			'reason' => $lead->reason?->label() ?? '',
			'mailFailed' => false === $lead->mailSent,
			'path' => ( wp_parse_url( $lead->pageUrl, PHP_URL_PATH ) ?: '/' ) . ( '' !== $lead->formId ? ' (' . $lead->formId . ')' : '' ),
			'ip' => $lead->ip,
			'subnet' => $lead->subnet,
			'checks' => sprintf( 'Заполнение %d с · капча: %s · %s', $lead->fillSeconds, $captcha, $lead->mobile ? 'телефон/планшет' : 'компьютер' ),
			'userAgent' => $lead->userAgent,
			'userAgentShort' => mb_strimwidth( $lead->userAgent, 0, 70, '…' ),
		);
	}

	private function decrypt( string $blob ): string {
		try {
			return '' === $blob ? '—' : $this->crypto->decrypt( $blob );
		} catch ( \Throwable ) {
			return '—';
		}
	}

	public function teachers( int $page ): array {
		$total = $this->users->countByRole( UserRole::FSTeacher );
		$page = self::validPage( $page, $total );
		$teachers = $this->users->pageByRole( UserRole::FSTeacher, $page, self::PER_PAGE );
		$groups = array();
		foreach ( $this->groups->findAll() as $group ) {
			if ( (int) ( $group->teacher_id ?? 0 ) > 0 ) {
				$groups[(int) $group->teacher_id][] = $group;
			}
		}
		$subjects = array();
		foreach ( $this->subjects->readAll() as $subject ) {
			$subjects[$subject->key] = $subject->name;
		}
		$rows = array();
		foreach ( $teachers as $teacher ) {
			$subjectGroups = array();
			foreach ( $groups[$teacher->id] ?? array() as $group ) {
				$key = $group->subject_key ?? '';
				if ( '' === $key ) { continue; }
				$subjectGroups[$key] ??= array( 'name' => $subjects[$key] ?? $key, 'groups' => array() );
				$subjectGroups[$key]['groups'][] = $group->name ?? '';
			}
			$rows[] = array( 'id' => (int) $teacher->id, 'name' => $teacher->displayName, 'email' => $teacher->email, 'subjects' => array_values( $subjectGroups ) );
		}
		return array( 'page' => $page, 'perPage' => self::PER_PAGE, 'total' => $total, 'rows' => $rows );
	}

	private static function validPage( int $page, int $total ): int {
		return max( 1, min( $page, (int) ceil( $total / self::PER_PAGE ) ) );
	}
}
