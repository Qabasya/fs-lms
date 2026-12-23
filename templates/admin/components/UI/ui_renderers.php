<?php
function render_fs_toggle( $name, $value = false, $args = array() ) {
	$template_data = array(
		'name'  => $name,
		'value' => $value,
		'args'  => $args,
	);

	include __DIR__ . '/toggle.php';
}

function render_fs_badge( $text, $color = 'gray', $class = '' ) {
	$template_data = compact( 'text', 'color', 'class' );

	include __DIR__ . '/badge.php';
}

/** Cabinet status chip, using the same semantic tones as the JS renderer. */
function render_fs_status_chip( string $text, string $tone = 'none' ): void {
	$tone = in_array( $tone, array( 'ok', 'no', 'saved', 'wait', 'none' ), true ) ? $tone : 'none';
	printf( '<span class="stc stc-%s">%s</span>', esc_attr( $tone ), esc_html( $text ) );
}

/**
 * Render a card primitive.
 *
 * @param array{
 *   modifier?: string,
 *   title?:    string,
 *   desc?:     string,
 *   actions?:  string,
 *   body?:     string|callable,
 *   footer?:   string|callable,
 *   class?:    string,
 * } $args
 */
function render_fs_card( array $args = [] ): void {
	$a = array_merge(
		[
			'modifier' => '',
			'title'    => '',
			'desc'     => '',
			'actions'  => '',
			'body'     => '',
			'footer'   => '',
			'class'    => '',
		],
		$args
	);

	$classes = 'fs-card';
	if ( $a['modifier'] ) {
		$classes .= ' fs-card' . $a['modifier'];
	}
	if ( $a['class'] ) {
		$classes .= ' ' . $a['class'];
	}
	?>
	<div class="<?php echo esc_attr( $classes ); ?>">
		<?php if ( $a['title'] || $a['actions'] ) : ?>
			<div class="fs-card__header">
				<div>
					<?php if ( $a['title'] ) : ?>
						<h3 class="fs-card__title"><?php echo esc_html( $a['title'] ); ?></h3>
					<?php endif; ?>
					<?php if ( $a['desc'] ) : ?>
						<p class="fs-card__desc"><?php echo esc_html( $a['desc'] ); ?></p>
					<?php endif; ?>
				</div>
				<?php if ( $a['actions'] ) : ?>
					<div class="fs-card__actions"><?php echo $a['actions']; // phpcs:ignore WordPress.Security.EscapeOutput ?></div>
				<?php endif; ?>
			</div>
		<?php endif; ?>
		<div class="fs-card__body">
			<?php
			if ( is_callable( $a['body'] ) ) {
				( $a['body'] )();
			} else {
				echo $a['body']; // phpcs:ignore WordPress.Security.EscapeOutput
			}
			?>
		</div>
		<?php if ( $a['footer'] ) : ?>
			<div class="fs-card__footer">
				<?php
				if ( is_callable( $a['footer'] ) ) {
					( $a['footer'] )();
				} else {
					echo $a['footer']; // phpcs:ignore WordPress.Security.EscapeOutput
				}
				?>
			</div>
		<?php endif; ?>
	</div>
	<?php
}

/**
 * Render a page header primitive.
 *
 * @param array{
 *   title?:   string,
 *   desc?:    string,
 *   actions?: string|callable,
 * } $args
 */
function render_fs_page_header( array $args = [] ): void {
	$a = array_merge(
		[
			'title'   => '',
			'desc'    => '',
			'actions' => '',
		],
		$args
	);
	?>
	<div class="fs-page-header">
		<div class="fs-page-header__content">
			<?php if ( $a['title'] ) : ?>
				<h2 class="fs-page-header__title"><?php echo esc_html( $a['title'] ); ?></h2>
			<?php endif; ?>
			<?php if ( $a['desc'] ) : ?>
				<p class="fs-page-header__desc"><?php echo esc_html( $a['desc'] ); ?></p>
			<?php endif; ?>
		</div>
		<?php if ( $a['actions'] ) : ?>
			<div class="fs-page-header__actions">
				<?php
				if ( is_callable( $a['actions'] ) ) {
					( $a['actions'] )();
				} else {
					echo $a['actions']; // phpcs:ignore WordPress.Security.EscapeOutput
				}
				?>
			</div>
		<?php endif; ?>
	</div>
	<?php
}

/** Render only explicitly supported control attributes. No inline styles or events. */
function render_fs_control_attributes( array $args ): void {
	foreach ( [ 'id', 'name', 'class', 'form', 'placeholder', 'min', 'max', 'step', 'maxlength', 'value', 'type' ] as $key ) {
		if ( isset( $args[ $key ] ) && '' !== (string) $args[ $key ] ) {
			printf( ' %s="%s"', $key, esc_attr( (string) $args[ $key ] ) );
		}
	}
	foreach ( [ 'required', 'disabled', 'multiple', 'readonly' ] as $key ) {
		if ( ! empty( $args[ $key ] ) ) {
			echo ' ' . $key;
		}
	}
	foreach ( $args['attributes'] ?? [] as $key => $value ) {
		if ( ! preg_match( '/^(?:data|aria)-[a-z][a-z0-9_-]*$/D', (string) $key ) || ! is_scalar( $value ) ) {
			continue;
		}
		printf( ' %s="%s"', $key, esc_attr( is_bool( $value ) ? ( $value ? 'true' : 'false' ) : (string) $value ) );
	}
}

/**
 * Field layout with a trusted control callback. The modal variant retains legacy
 * geometry until modal consumers migrate. Help and error are plain text.
 */
function render_fs_field( array $args, callable $control ): void {
	$id = (string) $args['id'];
	$modal = ( $args['variant'] ?? '' ) === 'modal';
	$help = (string) ( $args['help'] ?? '' );
	$error = (string) ( $args['error'] ?? '' );
	$attributes = $args['attributes'] ?? [];
	$described = [ $attributes['aria-describedby'] ?? '' ];
	if ( '' !== $help ) {
		$described[] = $id . '-help';
	}
	if ( '' !== $error ) {
		$described[] = $id . '-error';
		$attributes['aria-invalid'] = 'true';
	}
	$described = trim( implode( ' ', $described ) );
	if ( '' !== $described ) {
		$attributes['aria-describedby'] = $described;
	}
	$args['attributes'] = $attributes;
	?>
	<div class="<?php echo $modal ? 'fs-form-group' : 'fs-field'; ?>">
		<label for="<?php echo esc_attr( $id ); ?>"<?php if ( ! $modal ) : ?> class="fs-field__label"<?php endif; ?>><?php echo esc_html( $args['label'] ); ?></label>
		<?php if ( ! $modal ) : ?><div class="fs-field__control"><?php endif; ?>
		<?php $control( $args ); ?>
		<?php if ( ! $modal ) : ?></div><?php endif; ?>
		<?php if ( '' !== $help ) : ?>
			<p class="<?php echo $modal ? 'description' : 'fs-field__desc'; ?>" id="<?php echo esc_attr( $id . '-help' ); ?>"><?php echo esc_html( $help ); ?></p>
		<?php endif; ?>
		<?php if ( '' !== $error ) : ?>
			<p class="fs-field__error is-visible" id="<?php echo esc_attr( $id . '-error' ); ?>" role="alert"><?php echo esc_html( $error ); ?></p>
		<?php endif; ?>
	</div>
	<?php
}

/** Native input with a common field wrapper. No arbitrary HTML attributes. */
function render_fs_input_field( array $args ): void {
	render_fs_field( $args, static function ( array $control ): void {
		$control['type'] = $control['type'] ?? 'text';
		echo '<input';
		render_fs_control_attributes( $control );
		echo '>';
	} );
}

/**
 * Native select. Existing filter calls with name/options/selected/all_label
 * continue to render a bare select. A label opts into the field wrapper (id required).
 * For a multiple select pass selected as an array; name including [] is caller-owned.
 */
function render_fs_select( array $args ): void {
	$render = static function ( array $a ): void {
		$values = array_map( 'strval', (array) ( $a['selected'] ?? '' ) );
		$empty_label = (string) ( $a['all_label'] ?? $a['placeholder'] ?? '' );
		unset( $a['placeholder'] ); // A native select has an empty option, not a placeholder attribute.
		echo '<select';
		render_fs_control_attributes( $a );
		echo '>';
		if ( '' !== $empty_label ) {
			printf( '<option value=""%s>%s</option>', in_array( '', $values, true ) ? ' selected="selected"' : '', esc_html( $empty_label ) );
		}
		foreach ( $a['options'] ?? [] as $value => $label ) {
			if ( '' === (string) $value && '' !== $empty_label ) {
				continue;
			}
			printf(
				'<option value="%s"%s>%s</option>',
				esc_attr( (string) $value ),
				in_array( (string) $value, $values, true ) ? ' selected="selected"' : '',
				esc_html( (string) $label )
			);
		}
		echo '</select>';
	};
	if ( isset( $args['label'] ) ) {
		render_fs_field( $args, $render );
	} else {
		$render( $args );
	}
}

/**
 * Common server-rendered table. Columns are declared once for both header and body.
 * `render` callbacks echo trusted markup; cells without a callback are escaped text.
 * Filter out inaccessible columns before passing them here (no hidden private data).
 * Native WP_List_Table grids keep their own renderer.
 */
function render_fs_table( array $args ): void {
	$columns = $args['columns'];
	if ( [] === $columns ) {
		return;
	}
	$rows = $args['rows'] ?? [];
	$sort = $args['sort'] ?? [];
	?>
	<div class="fs-table-scroll" tabindex="0" role="region" aria-label="<?php echo esc_attr( $args['label'] ?? 'Таблица' ); ?>">
	<table class="<?php echo esc_attr( $args['class'] ?? 'widefat fixed striped fs-table' ); ?>">
		<thead><tr>
			<?php foreach ( $columns as $column ) :
				$sort_key = $column['sort_key'] ?? '';
				$sort_url = $column['sort_url'] ?? '';
				$direction = $sort['direction'] ?? '';
				$is_sorted = '' !== $sort_key && $sort_key === ( $sort['key'] ?? '' ) && in_array( $direction, [ 'ascending', 'descending' ], true );
				?>
				<th scope="col" class="<?php echo esc_attr( trim( ( $column['header_class'] ?? '' ) . ' ' . ( $column['width'] ?? '' ) ) ); ?>"<?php if ( $is_sorted ) : ?> aria-sort="<?php echo esc_attr( $direction ); ?>"<?php endif; ?>>
					<?php if ( '' !== $sort_url ) : ?>
						<a href="<?php echo esc_url( $sort_url ); ?>"><?php echo esc_html( $column['label'] ); ?></a>
					<?php else : ?>
						<?php echo esc_html( $column['label'] ); ?>
					<?php endif; ?>
				</th>
			<?php endforeach; ?>
		</tr></thead>
		<tbody<?php if ( ! empty( $args['body_id'] ) ) : ?> id="<?php echo esc_attr( $args['body_id'] ); ?>"<?php endif; ?>>
			<?php foreach ( $rows as $row ) : ?>
				<tr<?php if ( isset( $args['row_id'] ) ) : ?> id="<?php echo esc_attr( (string) ( $args['row_id'] )( $row ) ); ?>"<?php endif; ?>>
					<?php foreach ( $columns as $key => $column ) : ?>
						<td<?php if ( ! empty( $column['cell_class'] ) ) : ?> class="<?php echo esc_attr( $column['cell_class'] ); ?>"<?php endif; ?>>
							<?php if ( isset( $column['render'] ) ) : ?>
								<?php ( $column['render'] )( $row ); ?>
							<?php else : ?>
								<?php echo esc_html( (string) ( $row[ $key ] ?? '' ) ); ?>
							<?php endif; ?>
						</td>
					<?php endforeach; ?>
				</tr>
			<?php endforeach; ?>
			<?php if ( [] === $rows ) : ?>
				<tr class="no-items"><td colspan="<?php echo count( $columns ); ?>"><?php echo esc_html( $args['empty'] ?? 'Нет записей.' ); ?></td></tr>
			<?php endif; ?>
		</tbody>
		<?php if ( isset( $args['footer'] ) ) : ?>
			<tfoot><tr class="fs-add-row-tr"><td colspan="<?php echo count( $columns ); ?>">
				<?php ( $args['footer'] )(); ?>
			</td></tr></tfoot>
		<?php endif; ?>
	</table>
	</div>
	<?php
}

/** Icon-only add action used by table footers. */
function render_fs_add_button( string $class, string $label ): void {
	?>
	<button type="button" class="button-link scss-add-item <?php echo esc_attr( $class ); ?>" title="<?php echo esc_attr( $label ); ?>" aria-label="<?php echo esc_attr( $label ); ?>">
		<span class="dashicons dashicons-plus" aria-hidden="true"></span>
	</button>
	<?php
}

/**
 * Render native WP pagination (paginate_links()) in the standard tablenav wrapper —
 * тот же паттерн, что уже используют вкладки страницы «Журналы» (logs-tabs): first/
 * prev/next/last-page, сжатие диапазона номеров, поле ввода страницы при большом
 * числе страниц — вместо самодельного постраничного списка кнопок.
 *
 * @param int    $current    Текущая страница (с единицы).
 * @param int    $totalPages Всего страниц.
 * @param string $base       URL с плейсхолдером `%#%` на месте номера страницы
 *                           (см. {@see paginate_links()}); обычно
 *                           `add_query_arg( 'paged', '%#%' )`.
 */
function render_fs_pagination( int $current, int $totalPages, string $base ): void {
	if ( $totalPages <= 1 ) {
		return;
	}
	?>
	<div class="tablenav bottom">
		<div class="tablenav-pages">
			<?php
			echo paginate_links( array(
				'base'      => $base,
				'format'    => '',
				'current'   => $current,
				'total'     => $totalPages,
				'prev_text' => '&laquo;',
				'next_text' => '&raquo;',
			) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			?>
		</div>
	</div>
	<?php
}

/**
 * Render an empty-state primitive.
 *
 * @param array{
 *   icon?:   string,
 *   title?:  string,
 *   desc?:   string,
 *   action?: string|callable,
 * } $args
 */
function render_fs_empty( array $args = [] ): void {
	$a = array_merge(
		[
			'icon'   => 'dashicons-database',
			'title'  => '',
			'desc'   => '',
			'action' => '',
		],
		$args
	);
	?>
	<div class="fs-empty">
		<?php if ( $a['icon'] ) : ?>
			<span class="fs-empty__icon dashicons <?php echo esc_attr( $a['icon'] ); ?>"></span>
		<?php endif; ?>
		<?php if ( $a['title'] ) : ?>
			<p class="fs-empty__title"><?php echo esc_html( $a['title'] ); ?></p>
		<?php endif; ?>
		<?php if ( $a['desc'] ) : ?>
			<p class="fs-empty__desc"><?php echo esc_html( $a['desc'] ); ?></p>
		<?php endif; ?>
		<?php if ( $a['action'] ) : ?>
			<div class="fs-empty__action">
				<?php
				if ( is_callable( $a['action'] ) ) {
					( $a['action'] )();
				} else {
					echo $a['action']; // phpcs:ignore WordPress.Security.EscapeOutput
				}
				?>
			</div>
		<?php endif; ?>
	</div>
	<?php
}
