<?php

declare( strict_types=1 );

namespace Inc\Shared\Traits;

use Inc\DTO\Course\GroupLessonDTO;
use Inc\Services\Course\GroupAccessGuard;
use Inc\Services\Group\ProgramCompositionService;

/**
 * Trait ProgramAccess
 *
 * Общие гарды AJAX-коллбэков КТП: доступ к группе, доступ к строке программы
 * и запрет правок опубликованной (заблокированной) КТП.
 *
 * @package Inc\Shared\Traits
 *
 * Все методы прерывают ответ JSON-ошибкой через `AjaxResponse::error()`,
 * поэтому применимы только внутри AJAX-коллбэков. Класс-потребитель отдаёт
 * трейту свои зависимости через {@see accessGuard()} и {@see programService()}.
 */
trait ProgramAccess {

	/**
	 * Гард доступа к группе (проверка прав преподавателя/офиса).
	 */
	abstract protected function accessGuard(): GroupAccessGuard;

	/**
	 * Сервис состава программы (строки КТП и состояние публикации).
	 */
	abstract protected function programService(): ProgramCompositionService;

	/**
	 * Прерывает ответ, если у текущего пользователя нет доступа к группе.
	 *
	 * @param int  $groupId ID группы
	 * @param bool $teachingOnly Только преподавательский доступ
	 *
	 * @return void
	 */
	protected function requireGroupAccess( int $groupId, bool $teachingOnly = false ): void {
		if ( ! $this->hasProgramAccess( $groupId, $teachingOnly ) ) {
			$this->error( __( 'Нет доступа к группе.', 'fs-lms' ) );
		}
	}

	protected function requirePlanningAccess( int $groupId ): void {
		$guard = $this->accessGuard();
		if ( $this->sanitizeBool( 'teacher_view' ) || $guard->isSelfPacedGroup( $groupId ) || ! $guard->canPlanGroup( $groupId, get_current_user_id() ) ) {
			$this->error( __( 'Нет доступа к группе.', 'fs-lms' ) );
		}
	}

	/**
	 * Возвращает строку программы, проверив доступ к её группе.
	 *
	 * @param int         $groupLessonId ID строки программы
	 * @param string|null $message       Текст ошибки (по умолчанию — про доступ к группе)
	 * @param bool        $teachingOnly  Только преподавательский доступ
	 *
	 * @return GroupLessonDTO
	 */
	protected function requireProgramRow( int $groupLessonId, ?string $message = null, bool $teachingOnly = false ): GroupLessonDTO {
		$row = $this->programService()->getProgramRow( $groupLessonId );

		if ( null === $row || ! $this->hasProgramAccess( $row->groupId, $teachingOnly ) ) {
			$this->error( $message ?? __( 'Нет доступа к группе.', 'fs-lms' ) );
		}

		return $row;
	}

	/** Право назначения курса не даёт прав проведения занятий чужой группы. */
	private function hasProgramAccess( int $groupId, bool $teachingOnly ): bool {
		$guard = $this->accessGuard();
		if ( $guard->isSelfPacedGroup( $groupId ) ) {
			return false;
		}

		$userId = get_current_user_id();
		$teacherView = $this->sanitizeBool( 'teacher_view' );
		return $guard->canTeachGroup( $groupId, $userId, $teacherView ) || ( ! $teacherView && ! $teachingOnly && $guard->canPlanGroup( $groupId, $userId ) );
	}

	/**
	 * Индивидуальная группа: публикации КТП нет (занятия ставятся вручную).
	 * Прерывает ответ JSON-ошибкой.
	 *
	 * @param int    $groupId ID группы
	 * @param string $message Текст ошибки
	 *
	 * @return void
	 */
	protected function denyIfIndividualGroup( int $groupId, string $message ): void {
		if ( $this->programService()->isIndividualGroup( $groupId ) ) {
			$this->error( $message );
		}
	}

	/**
	 * T1.8: блокирует правку опубликованной (locked) КТП. Прерывает ответ JSON-ошибкой.
	 *
	 * @param int $groupId ID группы
	 *
	 * @return void
	 */
	protected function denyIfProgramLocked( int $groupId ): void {
		if ( $this->programService()->isProgramLocked( $groupId ) ) {
			$this->error( __( 'КТП опубликована и заблокирована для изменений. Снимите публикацию, чтобы редактировать.', 'fs-lms' ) );
		}
	}
}
