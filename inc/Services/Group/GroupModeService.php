<?php

declare( strict_types=1 );

namespace Inc\Services\Group;

use Inc\Enums\Course\AccessMode;
use Inc\Enums\Course\GroupType;
use Inc\Repositories\WPDBRepositories\GroupsRepository;
use Inc\Repositories\WPDBRepositories\StudentRecordRepository;
use Inc\Shared\Traits\TransactionRunner;

/**
 * Class GroupModeService
 *
 * Смена режима группы между «по расписанию» и «индивидуальная».
 *
 * @package Inc\Services\Group
 *
 * Режим «открытая» (Эпик 15) задаётся при создании и не меняется: у неё опубликована вся
 * программа курса. Само создание группы с любым режимом — `StudentGroupCallbacks`.
 */
readonly class GroupModeService {

	use TransactionRunner;

	/**
	 * @param GroupsRepository        $groups  Группы
	 * @param StudentRecordRepository $records Записи учеников (число активных)
	 */
	public function __construct(
		private GroupsRepository        $groups,
		private StudentRecordRepository $records,
	) {}

	/**
	 * Переводит группу в другой режим.
	 *
	 * В индивидуальную — только группу с не более чем одним активным учеником.
	 * Плавающий график снимает регулярные слоты и публикацию КТП, фиксированный сохраняет их.
	 * Уже назначенные занятия не изменяются.
	 *
	 * @param int        $groupId ID группы
	 * @param AccessMode $target  Новый режим
	 *
	 * @return bool true — режим изменён, false — группа уже в этом режиме.
	 *
	 * @throws \InvalidArgumentException Если группа не найдена
	 * @throws \DomainException          Если режим менять нельзя (открытая группа, больше одного ученика)
	 */
	public function change( int $groupId, AccessMode $target, ?GroupType $type = null, array $fields = array() ): bool {
		return (bool) $this->inTransaction( function () use ( $groupId, $target, $type, $fields ): bool {
			// Под блокировкой строки группы: зачисление ученика параллельно со сменой режима ждёт своей очереди.
			$this->groups->lockForUpdate( $groupId );

			$group = $this->groups->findById( $groupId );
			if ( ! $group ) {
				throw new \InvalidArgumentException( 'Группа не найдена.' );
			}

			if ( (int) ( $group->self_paced_course_id ?? 0 ) > 0 ) {
				throw new \DomainException( 'Служебная группа изменяется только через настройки курса.' );
			}

			$current = AccessMode::fromValueOrDefault( (string) ( $group->access_mode ?? '' ) );
			$currentType = GroupType::fromGroup( $group );
			$type ??= $current === $target
				? $currentType
				: GroupType::fromStorage( $target->value, $currentType->isShared() && AccessMode::Scheduled === $target );
			if ( $type->accessMode() !== $target ) {
				throw new \InvalidArgumentException( 'Тип группы не соответствует режиму доступа.' );
			}
			if ( ( $currentType->isLegacy() || $type->isLegacy() ) && $currentType !== $type ) {
				throw new \DomainException( 'Старое сочетание типов требует отдельной проверки прогресса; здесь его можно только сохранить.' );
			}
			if ( $current !== $target && ( AccessMode::Open === $current || AccessMode::Open === $target ) ) {
				throw new \DomainException( 'Режим открытой группы изменить нельзя: он задаётся при создании.' );
			}

			if ( AccessMode::Individual === $target && $currentType !== $type ) {
				$active = $this->records->countActiveByGroup( $groupId );
				if ( $active > 1 ) {
					throw new \DomainException( sprintf( 'В группе %d учеников — индивидуальной может быть только группа из одного ученика.', $active ) );
				}
			}

			// Поля карточки и смена типа сохраняются одной операцией под блокировкой группы.
			$fields = array_intersect_key( $fields, array_flip( array( 'teacher_id', 'broadcast_url', 'room_id', 'meetings' ) ) );
			if ( ! $type->hasSchedule() ) {
				unset( $fields['room_id'], $fields['meetings'] );
			}
			if ( GroupType::IndividualFixed === $type ) {
				$meetings = json_decode( (string) ( $fields['meetings'] ?? $group->meetings ?? '[]' ), true );
				if ( ! is_array( $meetings ) || ! MeetingsNormalizer::isValidFixedSchedule( $meetings ) ) {
					throw new \DomainException( 'Для фиксированного графика укажите хотя бы одно занятие в неделю.' );
				}
			}
			if ( $currentType->isShared() !== $type->isShared() ) {
				$fields['is_shared'] = $type->isShared() ? 1 : 0;
			}
			if ( ( GroupType::IndividualFixed === $currentType ) !== ( GroupType::IndividualFixed === $type ) ) {
				$fields['individual_schedule_fixed'] = GroupType::IndividualFixed === $type ? 1 : 0;
			}
			if ( $current !== $target ) {
				$fields['access_mode'] = $target->value;
			}
			if ( $currentType !== $type && $type->hasFloatingIndividualSchedule() ) {
				$fields = array_merge( $fields, array( 'meetings' => '[]', 'room_id' => null, 'program_locked_at' => null ) );
			}
			if ( $fields && ! $this->groups->update( $groupId, $fields ) ) {
				throw new \DomainException( 'Ошибка обновления группы.' );
			}
			return $currentType !== $type;
		} );
	}
}
