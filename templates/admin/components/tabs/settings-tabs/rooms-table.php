<?php

declare( strict_types=1 );

defined( 'ABSPATH' ) || exit;

require_once FS_LMS_PATH . 'templates/admin/components/UI/ui_renderers.php';
require_once FS_LMS_PATH . 'templates/admin/components/UI/row_actions.php';

$rows = [];
foreach ( $rooms ?? array() as $room ) {
	$row_id = (int) $room->id;
	$rows[] = [
		'room' => $room, 'row_id' => $row_id, 'row_name' => $room->name,
		'row_subjects' => implode( ',', $room->allowedSubjects ),
		'groups' => $rooms_groups[ $row_id ] ?? [],
	];
}
render_fs_table( [
	'class' => 'widefat fixed striped fs-table fs-table--boilerplate',
	'label' => 'Кабинеты',
	'empty' => 'Вы ещё не создали ни одного кабинета.',
	'body_id' => 'fs-rooms-list',
	'rows' => $rows,
	'sort' => [ 'key' => 'name', 'direction' => 'ascending' ],
	'row_id' => static fn( array $row ): string => 'room-row-' . $row['row_id'],
	'columns' => [
		'name' => [
			'label' => 'Название кабинета', 'header_class' => 'column-title', 'width' => 'tw-30', 'cell_class' => 'column-title', 'sort_key' => 'name',
			'render' => static function ( array $row ): void {
				$row_id = $row['row_id'];
				$row_name = $row['row_name'];
				$room = $row['room'];
				$row_subjects = $row['row_subjects'];
				?>
				<strong>
					<a class="row-title js-edit-room"
						href="#"
						data-id="<?php echo $row_id; ?>"
						data-name="<?php echo esc_attr( $row_name ); ?>"
						data-seats="<?php echo (int) $room->seats; ?>"
						data-subjects="<?php echo esc_attr( $row_subjects ); ?>">
						<?php echo esc_html( $room->name ); ?>
					</a>
				</strong>
				<?php
			},
		],
		'seats' => [
			'label' => 'Мест', 'header_class' => 'column-title',
			'render' => static function ( array $row ): void {
				$room = $row['room'];
				?>
				<?php echo $room->seats > 0 ? (int) $room->seats : '—'; ?>
				<?php
			},
		],
		'groups' => [
			'label' => 'Группы', 'header_class' => 'column-title column-primary',
			'render' => static function ( array $row ): void {
				$groups = $row['groups'];
				?>
				<?php if ( empty( $groups ) ) : ?>
					<span class="fs-dashicon fs-dashicon--muted">—</span>
				<?php else : ?>
					<?php foreach ( $groups as $i => $grp ) : ?>
						<span class="fs-tip" tabindex="0" data-tooltip="<?php echo esc_attr( '' !== $grp['schedule'] ? $grp['schedule'] : 'Расписание не задано' ); ?>"><?php echo esc_html( $grp['name'] ); ?></span><?php echo $i < count( $groups ) - 1 ? ', ' : ''; ?>
					<?php endforeach; ?>
				<?php endif; ?>
				<?php
			},
		],
		'actions' => [
			'label' => 'Действия', 'header_class' => 'column-title column-primary', 'width' => 'tw-7', 'cell_class' => 'column-actions',
			'render' => static function ( array $row ): void {
				$row_id = $row['row_id'];
				$row_name = $row['row_name'];
				$room = $row['room'];
				$row_subjects = $row['row_subjects'];
				render_fs_row_actions( array(
					array(
						'label' => __( 'Изменить', 'fs-lms' ),
						'class' => 'js-edit-room',
						'data-id' => $row_id,
						'data-name' => $row_name,
						'data-seats' => (int) $room->seats,
						'data-subjects' => $row_subjects,
					),
					array(
						'label' => __( 'Удалить', 'fs-lms' ),
						'class' => 'js-delete-room fs-text-danger',
						'data-id' => $row_id,
						'data-name' => $row_name,
					),
				) );
			},
		],
	],
	'footer' => static fn() => render_fs_add_button( 'js-add-room', 'Добавить кабинет' ),
] );
