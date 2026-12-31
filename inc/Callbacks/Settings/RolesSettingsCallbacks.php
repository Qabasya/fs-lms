<?php

declare( strict_types=1 );

namespace Inc\Callbacks\Settings;

use Inc\Core\BaseController;
use Inc\Enums\Access\Capability;
use Inc\Enums\Access\UserRole;
use Inc\Enums\Wp\Nonce;
use Inc\Managers\Person\UserManager;
use Inc\Services\Course\TeacherSubjectsService;
use Inc\Shared\Traits\Authorizer;
use Inc\Shared\Traits\Sanitizer;

/**
 * AJAX-обработчики вкладки «Роли» в Настройках.
 *
 * Доступна только пользователям с Capability::ManageLmsRoles (исключительно administrator).
 * Защита: нельзя изменить роли administrator; нельзя снять с себя manage_lms_roles.
 */
class RolesSettingsCallbacks extends BaseController {

	use Authorizer;
	use Sanitizer;

	public function __construct(
		private readonly UserManager $userManager,
		private readonly TeacherSubjectsService $subjects,
	) {
		parent::__construct();
	}

	/**
	 * Сохраняет набор LMS-ролей для указанного пользователя.
	 * Params: user_id (int), roles[] (array of role slugs).
	 */
	public function ajaxSaveUserRoles(): void {
		$this->authorize( Nonce::SaveRoles, Capability::ManageLmsRoles );
		$this->saveRoles();
	}

	public function ajaxSaveManageRoles(): void {
		$this->authorizeAll( Nonce::SaveRoles, array( Capability::ManageLmsPlatform, Capability::ManageLmsRoles ) );
		$this->saveRoles();
	}

	public function ajaxSaveStaffSubjects(): void {
		$this->authorizeAll( Nonce::SaveRoles, array( Capability::ManageLmsPlatform, Capability::ManageLmsRoles ) );
		$userId = $this->requireInt( 'user_id' );
		if ( $userId === get_current_user_id() ) {
			$this->error( 'Нельзя изменить собственный предметный доступ.' );
			return;
		}
		try {
			$keys = json_decode( $this->unslashRawString( 'subjects' ), false, 32, JSON_THROW_ON_ERROR );
			$saved = $this->subjects->saveAssignedSubjects( $userId, $keys );
		} catch ( \JsonException ) {
			$this->error( 'Некорректный список предметов.' );
			return;
		} catch ( \InvalidArgumentException | \RuntimeException $error ) {
			$this->error( $error->getMessage() );
			return;
		}
		$this->success( array( 'subjects' => $saved ) );
	}

	private function saveRoles(): void {
		$user_id = $this->requireInt( 'user_id' );
		$roles   = $this->sanitizeKeyList( 'roles' );

		$target = get_userdata( $user_id );
		if ( ! $target ) {
			$this->error( 'Пользователь не найден.' );
			return;
		}

		// Защита: строка Administrator заблокирована для изменений.
		if ( in_array( 'administrator', (array) $target->roles, true ) ) {
			$this->error( 'Роли администратора изменить нельзя.' );
			return;
		}

		// Защита: нельзя снять manage_lms_roles с себя.
		// manage_lms_roles есть только у administrator — эта ветка теоретически не достижима,
		// но оставляем для явности.
		if ( $user_id === get_current_user_id() && ! in_array( 'administrator', (array) $target->roles, true ) ) {
			$this->error( 'Нельзя изменить собственные роли.' );
			return;
		}

		$assignable = array_column( UserRole::assignableStaff(), 'value' );
		$new = array_intersect( $roles, $assignable );

		foreach ( $assignable as $slug ) {
			if ( in_array( $slug, $new, true ) ) {
				$this->userManager->addRole( $user_id, $slug );
			} else {
				$this->userManager->removeRole( $user_id, $slug );
			}
		}

		$this->success( array( 'user_id' => $user_id ) );
	}
}
