<?php

declare( strict_types=1 );

namespace Inc\Enums\Enrollment;

use Inc\Enums\Access\Capability;
use Inc\Enums\Wp\Menu;

enum UserDirectoryTab: string {
	case Applications = 'tab-1';
	case Students = 'tab-2';
	case Parents = 'tab-3';
	case Teachers = 'tab-4';
	case Archive = 'tab-5';
	case Leads = 'tab-6';
	case ExamGuests = 'tab-7';

	public function label(): string {
		return match ( $this ) {
			self::Applications => 'Заявки',
			self::Students => 'Ученики',
			self::Parents => 'Родители',
			self::Teachers => 'Преподаватели',
			self::Archive => 'Архив',
			self::Leads => 'Лиды с форм',
			self::ExamGuests => 'Гости экзамена',
		};
	}

	public function capability(): Capability {
		return self::ExamGuests === $this ? Capability::ManageExamGuests : Capability::ManageApplications;
	}

	public function native(): bool {
		return true;
	}

	public function filterKeys(): array {
		return match ( $this ) {
			self::Applications => array( 'status', 'orderby', 'order' ),
			self::Students => array( 'subject_key', 'group_id', 'student_name', 'orderby', 'order' ),
			self::Parents => array( 'parent_search', 'orderby', 'order' ),
			self::Archive => array( 'paged', 'arc_status', 'subject_key', 'group_id', 'reason', 'orderby', 'order' ),
			self::ExamGuests => array( 'paged', 'event_id', 'session_id', 'school', 'orderby', 'order' ),
			self::Leads => array( 'paged', 'lead_verdict', 'lead_reason', 'subnet' ),
			self::Teachers => array( 'paged' ),
		};
	}

	public static function forUser( int $userId ): array {
		$tabs = array();
		if ( ! user_can( $userId, Capability::ManageLmsPlatform->value ) ) {
			return $tabs;
		}
		foreach ( self::cases() as $tab ) {
			if ( user_can( $userId, $tab->capability()->value ) ) {
				$tabs[] = array(
					'id' => $tab->value,
					'label' => $tab->label(),
					'native' => $tab->native(),
					'href' => (string) add_query_arg( array( 'page' => Menu::UserList->value, 'tab' => $tab->value ), admin_url( 'admin.php' ) ),
				);
			}
		}
		return $tabs;
	}
}
