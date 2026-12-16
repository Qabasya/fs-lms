<?php
use Inc\Enums\Access\Capability;
use Inc\Enums\Settings\TableName;
use Inc\Services\Profile\AttentionLogService;

if ( ! current_user_can( Capability::ManageLmsPlatform->value ) ) {
	return;
}
global $wpdb;
$table = TableName::AttentionLog->prefixed();
$page = max( 1, absint( $_GET['attention_page'] ?? 1 ) );
$size = 50;
$role = sanitize_key( $_GET['role'] ?? '' );
$type = sanitize_key( $_GET['event_type'] ?? '' );
$name = sanitize_text_field( wp_unslash( $_GET['actor_name'] ?? '' ) );
$from = sanitize_text_field( $_GET['from'] ?? '' );
$to = sanitize_text_field( $_GET['to'] ?? '' );
$where = array( '1=1' );
$args = array( $table );
foreach ( array( 'actor_role' => $role, 'event_type' => $type ) as $column => $value ) {
	if ( '' !== $value ) {
		$where[] = $column . ' = %s';
		$args[] = $value;
	}
}
if ( '' !== $name ) {
	$where[] = 'actor_name LIKE %s';
	$args[] = '%' . $wpdb->esc_like( $name ) . '%';
}
if ( preg_match( '/^\d{4}-\d{2}-\d{2}$/', $from ) ) {
	$where[] = 'created_at >= %s';
	$args[] = get_gmt_from_date( $from . ' 00:00:00' );
}
if ( preg_match( '/^\d{4}-\d{2}-\d{2}$/', $to ) ) {
	$where[] = 'created_at <= %s';
	$args[] = get_gmt_from_date( $to . ' 23:59:59' );
}
$conditions = implode( ' AND ', $where );
$total = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE {$conditions}", ...$args ) );
$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i WHERE {$conditions} ORDER BY id DESC LIMIT %d OFFSET %d", ...array_merge( $args, array( $size, ( $page - 1 ) * $size ) ) ) );
$filters = array_filter( array(
	'role' => $role,
	'event_type' => $type,
	'actor_name' => $name,
	'from' => $from,
	'to' => $to,
), static fn( $value ) => '' !== $value );
$base_url = add_query_arg( array( 'page' => $page_slug, 'tab' => 'attention' ), admin_url( 'admin.php' ) );
$filter_url = add_query_arg( $filters, $base_url );
$total_pages = (int) ceil( $total / $size );
?>

<div class="fs-logs-tab" id="js-attention-log-tab">
	<p class="description">История появления ситуаций, требующих внимания администрации.</p>

	<form method="get" action="<?php echo esc_url( admin_url( 'admin.php' ) ); ?>" class="fs-logs-filters">
		<input type="hidden" name="page" value="<?php echo esc_attr( $page_slug ); ?>">
		<input type="hidden" name="tab" value="attention">

		<input type="search" name="actor_name" placeholder="ФИО" value="<?php echo esc_attr( $name ); ?>">
		<select name="role" aria-label="Роль">
			<option value="">Все роли</option>
			<option value="student" <?php selected( $role, 'student' ); ?>>Ученик</option>
			<option value="staff" <?php selected( $role, 'staff' ); ?>>Сотрудник</option>
		</select>
		<select name="event_type" aria-label="Тип события">
			<option value="">Все события</option>
			<?php foreach ( AttentionLogService::LABELS as $key => $label ) : ?>
				<option value="<?php echo esc_attr( $key ); ?>" <?php selected( $type, $key ); ?>><?php echo esc_html( $label ); ?></option>
			<?php endforeach; ?>
		</select>

		<input type="date" name="from" aria-label="С даты" value="<?php echo esc_attr( $from ); ?>">
		<span>—</span>
		<input type="date" name="to" aria-label="По дату" value="<?php echo esc_attr( $to ); ?>">

		<button type="submit" class="button">Применить</button>
		<?php if ( ! empty( $filters ) ) : ?>
			<a href="<?php echo esc_url( $base_url ); ?>" class="button">Сбросить</a>
		<?php endif; ?>
	</form>

	<p class="fs-logs-summary">
		Найдено записей: <strong><?php echo esc_html( number_format_i18n( $total ) ); ?></strong>
		<?php if ( ! empty( $filters ) ) : ?><em>(с фильтрами)</em><?php endif; ?>
	</p>

	<?php if ( empty( $rows ) ) : ?>
		<div class="notice notice-info inline fs-table__no-items"><p>Записи не найдены.</p></div>
	<?php else : ?>
		<table class="wp-list-table widefat fixed striped fs-table">
			<thead>
			<tr>
				<th class="tw-3">ID</th>
				<th class="tw-10">Дата и время</th>
				<th class="tw-10">Роль</th>
				<th class="tw-15">Пользователь</th>
				<th class="tw-20">Тип события</th>
				<th>Описание</th>
			</tr>
			</thead>
			<tbody>
			<?php foreach ( $rows as $row ) : ?>
				<tr>
					<td><?php echo esc_html( $row->id ); ?></td>
					<td><?php echo esc_html( get_date_from_gmt( $row->created_at, 'd.m.Y H:i:s' ) ); ?></td>
					<td><?php echo 'student' === $row->actor_role ? 'Ученик' : 'Сотрудник'; ?></td>
					<td><?php echo esc_html( $row->actor_name ); ?></td>
					<td><?php echo esc_html( AttentionLogService::LABELS[ $row->event_type ] ?? $row->event_type ); ?></td>
					<td><?php echo esc_html( AttentionLogService::displayDescription( $row->description, $row->actor_name, $row->event_type ) ); ?></td>
				</tr>
			<?php endforeach; ?>
			</tbody>
		</table>

		<?php if ( $total_pages > 1 ) : ?>
			<div class="tablenav bottom">
				<div class="tablenav-pages">
					<?php echo wp_kses_post( paginate_links( array(
						'base' => add_query_arg( 'attention_page', '%#%', $filter_url ),
						'format' => '',
						'current' => $page,
						'total' => $total_pages,
						'prev_text' => '&laquo;',
						'next_text' => '&raquo;',
					) ) ); ?>
				</div>
			</div>
		<?php endif; ?>
	<?php endif; ?>
</div>
