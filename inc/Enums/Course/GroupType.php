<?php

declare( strict_types=1 );

namespace Inc\Enums\Course;

/** Тип в интерфейсе; индивидуальный график не меняет режим доступа. */
enum GroupType: string {
	case Scheduled = 'scheduled';
	case Individual = 'individual';
	case IndividualFixed = 'individual_fixed';
	case Open = 'open';
	case Shared = 'shared';
	case LegacyOpenShared = 'legacy_open_shared';
	case LegacyIndividualShared = 'legacy_individual_shared';

	public function label(): string {
		return match ( $this ) {
			self::Scheduled => 'Групповые занятия',
			self::Individual => 'Индивидуальная (плавающий график)',
			self::IndividualFixed => 'Индивидуальная (фиксированный график)',
			self::Open => 'Открытая (свободное прохождение)',
			self::Shared => 'Общий курс',
			self::LegacyOpenShared => 'Открытая + общая (старое сочетание)',
			self::LegacyIndividualShared => 'Индивидуальная + общая (старое сочетание)',
		};
	}

	public function accessMode(): AccessMode {
		return match ( $this ) {
			self::Individual, self::IndividualFixed, self::LegacyIndividualShared => AccessMode::Individual,
			self::Open, self::LegacyOpenShared => AccessMode::Open,
			default => AccessMode::Scheduled,
		};
	}

	public function isShared(): bool {
		return in_array( $this, array( self::Shared, self::LegacyOpenShared, self::LegacyIndividualShared ), true );
	}

	public function isLegacy(): bool {
		return self::LegacyOpenShared === $this || self::LegacyIndividualShared === $this;
	}

	public function hasSchedule(): bool {
		return in_array( $this, array( self::Scheduled, self::Shared, self::IndividualFixed ), true );
	}

	public function hasFloatingIndividualSchedule(): bool {
		return self::Individual === $this || self::LegacyIndividualShared === $this;
	}

	public static function fromGroup( object $group ): self {
		return self::fromStorage( (string) ( $group->access_mode ?? '' ), ! empty( $group->is_shared ), ! empty( $group->individual_schedule_fixed ) );
	}

	public static function fromStorage( string $mode, bool $shared, bool $fixed = false ): self {
		return match ( AccessMode::fromValueOrDefault( $mode ) ) {
			AccessMode::Open => $shared ? self::LegacyOpenShared : self::Open,
			AccessMode::Individual => $shared ? self::LegacyIndividualShared : ( $fixed ? self::IndividualFixed : self::Individual ),
			AccessMode::Scheduled => $shared ? self::Shared : self::Scheduled,
		};
	}

	/** @return list<self> */
	public static function selectable(): array {
		return array( self::Scheduled, self::Individual, self::IndividualFixed, self::Shared, self::Open );
	}
}
