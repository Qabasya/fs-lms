<?php

declare( strict_types=1 );
/**
 * Таб "Родители" — таблица зарегистрированных родителей/представителей.
 * Рендерится из templates/admin/userlist.php.
 *
 * @package FS LMS
 */

use Inc\Enums\Access\Capability;
use Inc\Repositories\WPDBRepositories\PersonRepository;
use Inc\Repositories\WPDBRepositories\StudentRecordRepository;
use Inc\Services\Log\LogNameResolver;

require_once FS_LMS_PATH . 'templates/admin/components/UI/ui_renderers.php';
require_once FS_LMS_PATH . 'templates/admin/components/UI/row_actions.php';

defined( 'ABSPATH' ) || exit;

if ( ! current_user_can( Capability::ManageApplications->value ) ) {
	echo '<p>' . esc_html__( 'Доступ запрещён.', 'fs-lms' ) . '</p>';
	return;
}

$canExport = current_user_can( Capability::ManageLmsPlatform->value ) && current_user_can( Capability::ExportPII->value );

$personRepo = new PersonRepository();
$recordRepo = new StudentRecordRepository();

$orderby = 'child_name' === sanitize_key( wp_unslash( $_GET['orderby'] ?? '' ) ) ? 'child_name' : 'name';
$order   = 'desc' === sanitize_key( wp_unslash( $_GET['order'] ?? '' ) ) ? 'DESC' : 'ASC';

$searchFilter = trim( sanitize_text_field( wp_unslash( $_GET['parent_search'] ?? '' ) ) );

// Без пагинации: массовый экспорт работает по отмеченным строкам — все родители должны быть на странице.
$total         = $personRepo->countParents( $searchFilter );
$parentPersons = $personRepo->listParents( 1, 0, $orderby, $order, $searchFilter );

$pageSlug  = sanitize_key( $_GET['page'] ?? '' );
$baseUrl   = add_query_arg( array( 'page' => $pageSlug, 'tab' => 'tab-3' ), admin_url( 'admin.php' ) );
// Поиск должен пережить и сортировку по колонке, и переход по страницам.
$activeFilters = array_filter( array( 'parent_search' => $searchFilter ) );
$sortUrl       = add_query_arg( $activeFilters, $baseUrl );

?>

<div class="fs-lms-parents fs-logs-tab">

	<div class="tablenav top fs-students-bulk-bar">
		<div class="alignleft actions bulkactions">
			<label for="js-parents-bulk-action" class="screen-reader-text">Выберите действие</label>
			<select id="js-parents-bulk-action">
				<option value="">— Массовые действия —</option>
				<?php if ( $canExport ) : ?>
					<option value="export">Экспортировать</option>
				<?php endif; ?>
			</select>
			<button type="button" id="js-parents-bulk-apply" class="button action">Применить</button>
		</div>
	</div>

	<form method="get" action="<?php echo esc_url( admin_url( 'admin.php' ) ); ?>" class="fs-logs-filters fs-logs-filters--wide">
		<input type="hidden" name="page" value="<?php echo esc_attr( $pageSlug ); ?>">
		<input type="hidden" name="tab"  value="tab-3">

		<?php // Поиск по ФИО целиком — и по родителю, и по его ученику: в таблице показано и то, и другое. ?>
		<label for="fs-parents-search" class="screen-reader-text">Поиск по ФИО родителя или ученика</label>
		<input type="search" id="fs-parents-search" name="parent_search"
			value="<?php echo esc_attr( $searchFilter ); ?>"
			placeholder="ФИО родителя или ученика">

		<button type="submit" class="button">Применить</button>

		<?php if ( '' !== $searchFilter ) : ?>
			<a href="<?php echo esc_url( $baseUrl ); ?>" class="button">Сбросить</a>
		<?php endif; ?>
	</form>

	<p class="fs-logs-summary">
		Найдено родителей: <strong><?php echo number_format_i18n( $total ); ?></strong>
		<?php if ( '' !== $searchFilter ) : ?><em>(с поиском)</em><?php endif; ?>
	</p>

	<table class="wp-list-table widefat fixed striped fs-table fs-table--applications">

		<thead>
		<tr>
			<th class="check-column">
				<input type="checkbox" id="js-select-all-parents">
			</th>
			<th class="column-title column-primary">
				<?php echo LogNameResolver::sortableHeader( 'ФИО родителя', 'name', $orderby, strtolower( $order ), $sortUrl ); // phpcs:ignore ?>
			</th>
			<th class="column-title">
				<?php echo LogNameResolver::sortableHeader( 'ФИО ребёнка', 'child_name', $orderby, strtolower( $order ), $sortUrl ); // phpcs:ignore ?>
			</th>
			<th class="column-title tw-7">
				<?php esc_html_e( 'Действия', 'fs-lms' ); ?>
			</th>
		</tr>
		</thead>

		<tbody id="the-list">
		<?php if ( empty( $parentPersons ) ) : ?>
			<tr>
				<td colspan="4">
					<div class="notice notice-info inline fs-table__no-items">
						<p><?php esc_html_e( 'Родителей пока нет.', 'fs-lms' ); ?></p>
					</div>
				</td>
			</tr>
		<?php else : ?>
			<?php foreach ( $parentPersons as $parentPerson ) :
				$childNames    = array();
				$childPersonId = 0;

				$activeRecords   = $recordRepo->findActiveByParent( $parentPerson->id );
				$seenStudentIds  = array();
				foreach ( $activeRecords as $record ) {
					if ( in_array( $record->studentPersonId, $seenStudentIds, true ) ) { continue; }
					$seenStudentIds[] = $record->studentPersonId;
					$studentPerson    = $personRepo->find( $record->studentPersonId );
					if ( $studentPerson !== null ) {
						$childNames[]  = $studentPerson->fullName();
						$childPersonId = $record->studentPersonId;
					}
				}

				$childNamesStr  = implode( ', ', $childNames ) ?: '—';
				$parentFullName = $parentPerson->fullName();
				$parentWpUser   = $parentPerson->wpUserId ? get_userdata( $parentPerson->wpUserId ) : null;

				$childPerson = $childPersonId ? $personRepo->find( $childPersonId ) : null;

				$parentModalData = array(
					'person_id'        => $parentPerson->id,
					'wp_user_id'       => $parentPerson->wpUserId ?? 0,
					'full_name'        => $parentFullName,
					'last_name'        => $parentPerson->lastName,
					'first_name'       => $parentPerson->firstName,
					'middle_name'      => $parentPerson->middleName ?? '',
					'birth_date'       => $parentPerson->birthDate ?? '',
					'children'         => $childNamesStr,
					'child_person_id'  => $childPersonId,
					'child_birth_date' => $childPerson?->birthDate ?? '',
					'phone'            => '',
				);
			?>
			<tr data-parent="<?php echo esc_attr( (string) wp_json_encode( $parentModalData ) ); ?>">

				<td class="check-column">
					<input type="checkbox" class="js-parent-cb" value="<?php echo esc_attr( (string) $parentPerson->id ); ?>">
				</td>

				<td class="column-title">
					<?php echo esc_html( $parentFullName ); ?>
				</td>

				<td class="column-title">
					<?php echo esc_html( $childNamesStr ); ?>
				</td>

				<td class="column-actions">
					<?php
					render_fs_row_actions( array(
						array(
							'label' => __( 'Просмотреть', 'fs-lms' ),
							'class' => 'js-view-person',
							'icon' => \Inc\Enums\Ui\Icon::ActionView,
							'data-person-id' => (string) $parentPerson->id,
							'data-wp-user-id' => (string) ( $parentPerson->wpUserId ?? 0 ),
							'data-person-type' => 'parent',
							'data-display-name' => $parentFullName,
							'data-email' => $parentWpUser ? $parentWpUser->user_email : '',
						),
						$canExport ? array(
							'label' => __( 'Экспорт', 'fs-lms' ),
							'class' => 'js-export-person',
							'data-person-id' => (string) $parentPerson->id,
							'data-person-type' => 'parent',
						) : null,
					), ! empty( $manage_panel ) );
					?>
				</td>

			</tr>
			<?php endforeach; ?>
		<?php endif; ?>
		</tbody>
	</table>


</div>

<?php require_once FS_LMS_PATH . 'templates/admin/components/modals/enrollment/person/parent-person-modal.php'; ?>

<?php require_once FS_LMS_PATH . 'templates/admin/components/modals/pii-export-modal.php'; ?>
