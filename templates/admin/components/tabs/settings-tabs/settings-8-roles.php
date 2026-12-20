<?php
declare( strict_types=1 );

defined( 'ABSPATH' ) || exit;

use Inc\Enums\Access\Capability;
use Inc\Enums\Wp\AjaxHook;
use Inc\Enums\Wp\Nonce;

if ( ! current_user_can( Capability::ManageLmsRoles->value ) ) {
	return;
}

$staff = isset( $load_staff_roles ) ? $load_staff_roles() : array( 'assignable' => array(), 'rows' => array() );
$assignable = $staff['assignable'];

$nonce       = Nonce::SaveRoles->create();
$ajax_action = AjaxHook::SaveUserRoles->jsAction();
?>

<div id="tab-roles" class="tab-pane active">

	<div class="fs-page-header">
		<div class="fs-page-header__content">
			<h2 class="fs-page-header__title">Роли персонала</h2>
		</div>
	</div>

	<?php settings_errors(); ?>

	<div class="fs-lms-roles-tab" data-nonce="<?php echo esc_attr( $nonce ); ?>" data-action="<?php echo esc_attr( $ajax_action ); ?>">

		<table class="wp-list-table widefat fixed striped fs-table">
			<thead>
				<tr>
					<th class="column-title tw-20">Пользователь</th>
					<?php foreach ( $assignable as $slug => $label ) : ?>
						<th class="column-title column-primary"><?php echo esc_html( $label ); ?></th>
					<?php endforeach; ?>
				</tr>
			</thead>
			<tbody id="fs-staff-roles-list">
				<?php foreach ( $staff['rows'] as $user ) : ?>
				<tr data-user-id="<?php echo esc_attr( (string) $user['id'] ); ?>">
					<td class="column-title">
						<strong><?php echo esc_html( $user['name'] ); ?></strong><br>
						<span class="description"><?php echo esc_html( $user['email'] ); ?></span>
					</td>
					<?php foreach ( $assignable as $slug => $label ) :
						$checked = in_array( $slug, $user['roles'], true );
					?>
					<td>
						<label>
							<input
								type="checkbox"
								class="fs-role-checkbox"
								value="<?php echo esc_attr( $slug ); ?>"
								<?php checked( $checked ); ?>
								<?php disabled( $user['locked'] ); ?>
							>
						</label>
					</td>
					<?php endforeach; ?>
				</tr>
				<?php endforeach; ?>
			</tbody>
		</table>

	</div>

</div>
