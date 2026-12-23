<?php

declare( strict_types=1 );

use Inc\Enums\Access\Capability;
use Inc\Enums\Person\ConsentType;
use Inc\Services\Log\LogNameResolver;

defined( 'ABSPATH' ) || exit;

/**
 * @var \Inc\DTO\Log\ConsentChangeLogDTO[] $consent_rows
 * @var int                                $consent_total
 * @var int                                $consent_page
 * @var array                              $consent_filters
 * @var int                                $per_page
 * @var string                             $active_tab
 * @var string                             $log_orderby
 * @var string                             $log_order
 * @var string[]                           $consent_type_options
 */

$page_slug   = sanitize_key( $_GET['page'] ?? 'fs_lms_logs' ); // phpcs:ignore
$per_page    = max( 1, $per_page );
$total_pages = (int) ceil( $consent_total / $per_page );
$base_url    = add_query_arg( array( 'page' => $page_slug, 'tab' => 'tab-5' ), admin_url( 'admin.php' ) );
$sort_params = array_filter( array( 'orderby' => 'id' !== $log_orderby ? $log_orderby : null, 'order' => 'desc' !== $log_order ? $log_order : null ) );
$filter_url  = add_query_arg( array_merge( $consent_filters, $sort_params ), $base_url );
$sort_url    = add_query_arg( $consent_filters, $base_url );
?>

<div class="fs-logs-tab" id="js-consent-change-log-tab">
    <p class="description">
        Каждое подписание согласия на обработку персональных данных фиксируется здесь.
    </p>
	<form method="get" action="<?php echo esc_url( admin_url( 'admin.php' ) ); ?>" class="fs-logs-filters">
		<input type="hidden" name="page" value="<?php echo esc_attr( $page_slug ); ?>">
		<input type="hidden" name="tab"  value="tab-5">

		<select name="consent_type">
			<option value="">Все типы согласия</option>
			<?php foreach ( $consent_type_options ?? array() as $ctVal ) :
				$ct = ConsentType::tryFrom( $ctVal );
			?>
				<option value="<?php echo esc_attr( $ctVal ); ?>" <?php selected( $consent_filters['consent_type'] ?? '', $ctVal ); ?>>
					<?php echo esc_html( $ct ? $ct->label() : $ctVal ); ?>
				</option>
			<?php endforeach; ?>
		</select>

		<input type="date" name="date_from" value="<?php echo esc_attr( $consent_filters['date_from'] ?? '' ); ?>">
		<span>—</span>
		<input type="date" name="date_to"   value="<?php echo esc_attr( $consent_filters['date_to'] ?? '' ); ?>">

		<button type="submit" class="button">Применить</button>
		<?php if ( ! empty( $consent_filters ) ) : ?>
			<a href="<?php echo esc_url( $base_url ); ?>" class="button">Сбросить</a>
		<?php endif; ?>

		<?php if ( current_user_can( Capability::ManageLmsPlatform->value ) && current_user_can( Capability::ExportPII->value ) ) : ?>
		<button type="button" class="button js-export-log-csv fs-logs__export-btn"
			data-channel="consent_change"
			data-filters="<?php echo esc_attr( wp_json_encode( $consent_filters ) ); ?>">
			<span class="dashicons dashicons-download"></span>
			Экспорт CSV
		</button>
		<?php endif; ?>
	</form>

	<p class="fs-logs-summary">Найдено записей: <strong><?php echo number_format_i18n( $consent_total ); ?></strong></p>

	<?php if ( empty( $consent_rows ) ) : ?>
		<div class="notice notice-info inline fs-table__no-items"><p>Записи не найдены.</p></div>
	<?php else : ?>
		<table class="wp-list-table widefat fixed striped fs-table">
			<thead>
			<tr>
                <th class="tw-3"><?php echo LogNameResolver::sortableHeader( 'ID', 'id', $log_orderby, $log_order, $sort_url ); // phpcs:ignore ?></th>
                <th class="tw-7">Дата</th>
				<th class="tw-20">Тип согласия</th>
				<th>Хеш согласия</th>
				<th class="tw-10">IP</th>
				<th>User-Agent</th>
			</tr>
			</thead>
			<tbody>
			<?php foreach ( $consent_rows as $row ) : ?>
				<tr>
					<td><?php echo (int) $row->id; ?></td>
					<td><?php echo esc_html( LogNameResolver::date( $row->createdAt ) ); ?></td>
					<td><?php echo esc_html( ConsentType::tryFrom( $row->consentType )?->label() ?? $row->consentType ); ?></td>
					<td><?php echo $row->newHash ? esc_html( substr( $row->newHash, 0, 32 ) ) . '…' : '—'; ?></td>
					<td><?php echo esc_html( $row->actorIp ?? '—' ); ?></td>
					<td title="<?php echo esc_attr( $row->actorUa ?? '' ); ?>"><?php echo $row->actorUa ? esc_html( substr( $row->actorUa, 0, 60 ) ) . ( strlen( $row->actorUa ) > 60 ? '…' : '' ) : '—'; ?></td>
				</tr>
			<?php endforeach; ?>
			</tbody>
		</table>

		<?php if ( $total_pages > 1 ) : ?>
			<div class="tablenav bottom"><div class="tablenav-pages">
				<?php echo paginate_links( array( 'base' => add_query_arg( 'paged', '%#%', $filter_url ), 'format' => '', 'current' => $consent_page, 'total' => $total_pages, 'prev_text' => '&laquo;', 'next_text' => '&raquo;' ) ); // phpcs:ignore ?>
			</div></div>
		<?php endif; ?>
	<?php endif; ?>
</div>
