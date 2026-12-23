<?php
use Inc\Enums\Access\Capability;
use Inc\Services\Profile\AttentionLogService;

if ( ! current_user_can( Capability::ManageLmsPlatform->value ) ) {
	return;
}
$page = $attention['page'];
$size = $attention['perPage'];
$total = $attention['total'];
$rows = $attention['rows'];
$filters = (array) $attention['filters'];
$role = $filters['role'] ?? '';
$type = $filters['event_type'] ?? '';
$name = $filters['actor_name'] ?? '';
$from = $filters['date_from'] ?? '';
$to = $filters['date_to'] ?? '';
unset( $filters['date_from'], $filters['date_to'] );
$filters = $filters + array_filter( array( 'from' => $from, 'to' => $to ) );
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
					<td><?php echo esc_html( $row['id'] ); ?></td>
					<td><?php echo esc_html( $row['date'] ); ?></td>
					<td><?php echo esc_html( $row['role'] ); ?></td>
					<td><?php echo esc_html( $row['actor'] ); ?></td>
					<td><?php echo esc_html( $row['type'] ); ?></td>
					<td><?php echo esc_html( $row['description'] ); ?></td>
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
