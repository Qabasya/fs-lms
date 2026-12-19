<?php

declare( strict_types=1 );

defined( 'ABSPATH' ) || exit;

/**
 * @var array $academic_periods Массив учебных периодов из репозитория
 */

require_once FS_LMS_PATH . 'templates/admin/components/UI/ui_renderers.php';
require_once FS_LMS_PATH . 'templates/admin/components/UI/row_actions.php';
?>

<div id="tab-academic-periods" class="tab-pane active fs-admin-ui">

	<div class="fs-page-header">
		<div class="fs-page-header__content">
			<h2 class="fs-page-header__title">Учебные периоды</h2>
		</div>
	</div>

	<?php settings_errors(); ?>

	<?php if ( empty( $academic_periods ) ) : ?>

		<div class="notice notice-info inline fs-table__no-items">
			<p>Вы еще не создали ни одного учебного периода.</p>
			<button type="button" class="page-title-action js-add-period">
				Добавить первый период
			</button>
		</div>

	<?php else : ?>

		<?php
		$rows = [];
		foreach ( $academic_periods as $period ) {
			$row_id = (string) $period['id'];
			$start_date = trim( (string) ( $period['start_date'] ?? '' ) );
			$end_date = trim( (string) ( $period['end_date'] ?? '' ) );
			$rows[] = [
				'period' => $period, 'row_id' => $row_id, 'row_name' => (string) $period['name'],
				'is_current' => (bool) ( $period['is_current'] ?? false ),
				'start_date' => $start_date, 'end_date' => $end_date,
				'group_count' => (int) ( $period_group_counts[ $row_id ] ?? 0 ),
				'start_display' => $start_date && strtotime( $start_date ) ? wp_date( 'd.m.Y', strtotime( $start_date ) ) : '—',
				'end_display' => $end_date && strtotime( $end_date ) ? wp_date( 'd.m.Y', strtotime( $end_date ) ) : '—',
			];
		}
		render_fs_table( [
			'class' => 'widefat fixed striped fs-table fs-table--boilerplate',
			'label' => 'Учебные периоды',
			'body_id' => 'fs-periods-list',
			'rows' => $rows,
			'row_id' => static fn( array $row ): string => 'period-row-' . $row['row_id'],
			'columns' => [
				'name' => [
					'label' => 'Название периода', 'header_class' => 'column-title', 'width' => 'tw-30', 'cell_class' => 'column-title',
					'render' => static function ( array $row ): void {
						$row_id = $row['row_id'];
						$row_name = $row['row_name'];
						$start_date = $row['start_date'];
						$end_date = $row['end_date'];
						$period = $row['period'];
						$is_current = $row['is_current'];
						?>
						<strong>
							<a class="row-title js-edit-period"
								href="#"
								data-id="<?php echo esc_attr( $row_id ); ?>"
								data-name="<?php echo esc_attr( $row_name ); ?>"
								data-start-date="<?php echo esc_attr( $start_date ); ?>"
								data-end-date="<?php echo esc_attr( $end_date ); ?>"
								data-holidays="<?php echo esc_attr( wp_json_encode( $period['holidays'] ?? array() ) ); ?>"
								data-current="<?php echo $is_current ? '1' : '0'; ?>">
								<?php echo esc_html( $period['name'] ); ?>
							</a>
						</strong>
						<?php
					},
				],
				'count' => [
					'label' => 'Кол-во групп', 'header_class' => 'column-title column-primary',
					'render' => static function ( array $row ): void {
						$group_count = $row['group_count'];
						?>
						<span class="dashicons dashicons-groups fs-dashicon fs-dashicon--muted"></span>
						<?php echo esc_html( (string) $group_count ); ?>
						<?php
					},
				],
				'dates' => [
					'label' => 'Сроки проведения', 'header_class' => 'column-title column-primary',
					'render' => static function ( array $row ): void {
						$start_display = $row['start_display'];
						$end_display = $row['end_display'];
						?>
						<span class="dashicons dashicons-calendar-alt fs-dashicon fs-dashicon--muted"></span>
						<code><?php echo esc_html( "{$start_display} — {$end_display}" ); ?></code>
						<?php
					},
				],
				'status' => [
					'label' => 'Статус', 'header_class' => 'column-title column-primary',
					'render' => static function ( array $row ): void {
						$is_current = $row['is_current'];
						if ( true === $is_current ) {
							render_fs_badge( 'Текущий', 'green' );
						} else {
							render_fs_badge( 'Архив', 'blue' );
						}
					},
				],
				'actions' => [
					'label' => 'Действия', 'header_class' => 'column-title column-primary', 'width' => 'tw-7', 'cell_class' => 'column-actions',
					'render' => static function ( array $row ): void {
						$row_id = $row['row_id'];
						$row_name = $row['row_name'];
						$start_date = $row['start_date'];
						$end_date = $row['end_date'];
						$period = $row['period'];
						$is_current = $row['is_current'];
						render_fs_row_actions( array(
							array(
								'label' => __( 'Изменить', 'fs-lms' ),
								'class' => 'js-edit-period',
								'data-id' => $row_id,
								'data-name' => $row_name,
								'data-start-date' => $start_date,
								'data-end-date' => $end_date,
								'data-holidays' => wp_json_encode( $period['holidays'] ?? array() ),
								'data-current' => $is_current ? '1' : '0',
							),
							array(
								'label' => __( 'Удалить', 'fs-lms' ),
								'class' => 'js-delete-period fs-text-danger',
								'data-key' => $row_id,
								'data-name' => $row_name,
							),
						) );
					},
				],
			],
			'footer' => static fn() => render_fs_add_button( 'js-add-period', 'Добавить новый период' ),
		] );
		?>

	<?php endif; ?>

</div>
