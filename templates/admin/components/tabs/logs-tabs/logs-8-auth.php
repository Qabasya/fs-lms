<?php

declare( strict_types=1 );

use Inc\DTO\Log\AuthLogDTO;
use Inc\Enums\Access\Capability;
use Inc\Enums\Auth\AuthAction;
use Inc\Enums\Auth\AuthResult;
use Inc\Enums\Auth\LoginFailReason;
use Inc\Services\Log\LogNameResolver;
require_once FS_LMS_PATH . 'templates/admin/components/UI/ui_renderers.php';

defined( 'ABSPATH' ) || exit;

/**
 * @var AuthLogDTO[] $auth_rows
 * @var int                       $auth_total
 * @var int                       $auth_page
 * @var array                     $auth_filters
 * @var int                       $per_page
 * @var string                    $active_tab
 * @var string              $log_orderby
 * @var string              $log_order
 */

$page_slug   = sanitize_key( $_GET['page'] ?? 'fs_lms_logs' ); // phpcs:ignore
$per_page    = max( 1, $per_page );
$total_pages = (int) ceil( $auth_total / $per_page );
$base_url    = add_query_arg( array( 'page' => $page_slug, 'tab' => 'tab-8' ), admin_url( 'admin.php' ) );
$sort_params = array_filter( array( 'orderby' => 'id' !== $log_orderby ? $log_orderby : null, 'order' => 'desc' !== $log_order ? $log_order : null ) );
$filter_url  = add_query_arg( array_merge( $auth_filters, $sort_params ), $base_url );
$sort_url    = add_query_arg( $auth_filters, $base_url );

?>

<div class="fs-logs-tab" id="js-auth-log-tab">
    <p class="description">
        Каждое действие авторизации или отправки OTP фиксируется здесь.
    </p>
	<form method="get" action="<?php echo esc_url( admin_url( 'admin.php' ) ); ?>" class="fs-logs-filters">
		<input type="hidden" name="page" value="<?php echo esc_attr( $page_slug ); ?>">
		<input type="hidden" name="tab"  value="tab-8">

		<input type="search" name="login" value="<?php echo esc_attr( $auth_filters['login'] ?? '' ); ?>" placeholder="Логин или email">

		<select name="action">
			<option value="">Все действия</option>
            <?php foreach ( $auth_actions ?? array() as $actionValue ) :
            $action = AuthAction::tryFrom( $actionValue );
            ?>

                <option value="<?php echo esc_attr( $actionValue ); ?>"
                        <?php selected( $auth_filters['action'] ?? '', $actionValue ); ?>>
                    <?php echo esc_html( $action?->label() ?? $actionValue ); ?>
                </option>
			<?php endforeach; ?>
		</select>

		<select name="result">
			<option value="">Все результаты</option>
			<option value="success" <?php selected( $auth_filters['result'] ?? '', 'success' ); ?>>Успех</option>
			<option value="failure" <?php selected( $auth_filters['result'] ?? '', 'failure' ); ?>>Неудача</option>
		</select>

		<select name="reason">
			<option value="">Все причины</option>
			<?php foreach ( LoginFailReason::cases() as $reason ) : ?>
				<option value="<?php echo esc_attr( $reason->value ); ?>" <?php selected( $auth_filters['reason'] ?? '', $reason->value ); ?>>
					<?php echo esc_html( $reason->label() ); ?>
				</option>
			<?php endforeach; ?>
		</select>

		<input type="date" name="date_from" value="<?php echo esc_attr( $auth_filters['date_from'] ?? '' ); ?>">
		<span>—</span>
		<input type="date" name="date_to"   value="<?php echo esc_attr( $auth_filters['date_to'] ?? '' ); ?>">

		<button type="submit" class="button">Применить</button>
		<?php if ( ! empty( $auth_filters ) ) : ?>
			<a href="<?php echo esc_url( $base_url ); ?>" class="button">Сбросить</a>
		<?php endif; ?>

		<?php if ( current_user_can( Capability::ManageLmsPlatform->value ) && current_user_can( Capability::ExportPII->value ) ) : ?>
		<button type="button" class="button js-export-log-csv fs-logs__export-btn"
			data-channel="auth"
			data-filters="<?php echo esc_attr( wp_json_encode( $auth_filters ) ); ?>">
			<span class="dashicons dashicons-download"></span>
			Экспорт CSV
		</button>
		<?php endif; ?>
		<?php if ( current_user_can( Capability::Admin->value ) ) : ?>
			<div class="fs-logs__unlock-ip js-unlock-login-ip">
				<label for="fs-unlock-login-ip">Снять блокировку IP:</label>
				<input id="fs-unlock-login-ip" type="text" placeholder="IPv4 или IPv6" autocomplete="off">
				<button type="button" class="button js-unlock-login-ip-button">Разблокировать</button>
				<span class="js-unlock-login-ip-status" role="status"></span>
				<p class="description">Блокировка учётной записи снимается отдельно в карточке пользователя.</p>
			</div>
		<?php endif; ?>
	</form>

	<p class="fs-logs-summary">Найдено записей: <strong><?php echo number_format_i18n( $auth_total ); ?></strong></p>

	<?php if ( empty( $auth_rows ) ) : ?>
		<div class="notice notice-info inline fs-table__no-items"><p>Записи не найдены.</p></div>
	<?php else : ?>
		<table class="wp-list-table widefat fixed striped fs-table">
			<thead>
			<tr>
                <th class="tw-3"><?php echo LogNameResolver::sortableHeader( 'ID', 'id', $log_orderby, $log_order, $sort_url ); // phpcs:ignore ?></th>
                <th class="tw-7">Дата</th>
				<th class="tw-20">Логин</th>
				<th class="tw-15">Действие</th>
				<th class="tw-7" >Результат</th>
				<th>Причина</th>
                <th class="tw-10">IP</th>
			</tr>
			</thead>
			<tbody>


			<?php foreach ( $auth_rows as $row ) :
				$authResult = AuthResult::tryFrom( $row->result )?->value;

                $badge_color = 'success' === $authResult
                        ? 'green'
                        : 'red';

                $badge_label = AuthResult::tryFrom( $row->result )?->label();

				?>
				<tr>
					<td><?php echo (int) $row->id; ?></td>
					<td><?php echo esc_html( LogNameResolver::date( $row->createdAt ) ); ?></td>
					<td><?php echo LogNameResolver::personNameByLogin( $row->loginIdentifier ); // phpcs:ignore ?></td>
					<td><?php echo esc_html( AuthAction::tryFrom( $row->action )?->label() ?? $row->action ); ?></td>
                    <td>
                        <?php
                        render_fs_badge( $badge_label, $badge_color );
                        ?>
                    </td>
					<td>
						<?php echo esc_html( $row->reasonLabel() ); ?>
						<?php $detailLines = $row->detailLines(); ?>
						<?php if ( ! empty( $detailLines ) ) : ?>
							<details class="fs-code-sm">
								<summary>Подробнее</summary>
								<?php foreach ( $detailLines as $line ) : ?>
									<div><?php echo esc_html( $line ); ?></div>
								<?php endforeach; ?>
								<?php if ( null !== $row->actorUa ) : ?>
									<div class="fs-text-muted"><?php echo esc_html( $row->actorUa ); ?></div>
								<?php endif; ?>
							</details>
						<?php endif; ?>
					</td>
					<td><?php echo esc_html( $row->actorIp ); ?></td>
				</tr>
			<?php endforeach; ?>
			</tbody>
		</table>

		<?php if ( $total_pages > 1 ) : ?>
			<div class="tablenav bottom"><div class="tablenav-pages">
				<?php echo paginate_links( array( 'base' => add_query_arg( 'paged', '%#%', $filter_url ), 'format' => '', 'current' => $auth_page, 'total' => $total_pages, 'prev_text' => '&laquo;', 'next_text' => '&raquo;' ) ); // phpcs:ignore ?>
			</div></div>
		<?php endif; ?>
	<?php endif; ?>
</div>
