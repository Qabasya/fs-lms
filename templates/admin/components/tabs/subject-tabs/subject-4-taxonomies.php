<?php

declare( strict_types=1 );

use Inc\Enums\Subject\TaxonomyDisplayType;

defined( 'ABSPATH' ) || exit;

/**
 * @var \Inc\DTO\Subject\SubjectViewDTO $dto
 */

require_once FS_LMS_PATH . 'templates/admin/components/UI/ui_renderers.php';
require_once FS_LMS_PATH . 'templates/admin/components/UI/row_actions.php';
?>

<div class="taxonomy-manager-wrapper">
	<h1 class="wp-heading-inline">Таксономии предмета</h1>
	<p class="description">Здесь задаются таксономии для выбранного предмета.
		<br>Для добавления новой таксономии нажмите на символ «+» внизу таблицы.
		<br>Обязательные таксономии используются для фильтрации на странице отображения задания
		<br>Таксономия с флагом «В статьях» доступна и статьям предмета; вместе с обязательностью она блокирует публикацию статьи без выбранного термина
	</p>

	<table class="wp-list-table widefat fixed striped fs-table fs-table--taxonomy js-taxonomy-table">
		<thead>
		<tr>
			<th class="column-primary tw-20">Название</th>
			<?php // Колонка «Слаг» временно скрыта — вместе с ячейкой ниже. ?>
			<?php /* <th class="column-slug tw-15">Слаг</th> */ ?>
			<th class="">Тип отображения</th>
			<th class="tw-10">Обязательна</th>
			<th class="tw-10">В статьях</th>
			<th class="tw-7">Действия</th>
		</tr>
		</thead>

		<tbody id="the-list">
		<?php foreach ( $dto->taxonomies as $tax ) : ?>
			<?php
			$is_protected = ( $tax->slug === $dto->protected_tax );
			$display_type = $tax->display_type ?? 'select';
			$display_text = TaxonomyDisplayType::tryFrom( $display_type )?->label() ?? $display_type;
			$has_no_terms = $tax->is_required && ( (int) wp_count_terms( array( 'taxonomy' => $tax->slug, 'hide_empty' => false ) ) === 0 );
			?>
			<tr data-slug="<?php echo esc_attr( $tax->slug ); ?>"
				data-name="<?php echo esc_attr( $tax->name ); ?>"
				data-display="<?php echo esc_attr( $display_type ); ?>"
				data-required="<?php echo esc_attr( $tax->is_required ? '1' : '0' ); ?>"
				data-articles="<?php echo esc_attr( $tax->use_in_articles ? '1' : '0' ); ?>">

				<td class="column-title">
					<strong><?php echo esc_html( $tax->name ); ?></strong>
					<?php if ( $is_protected ) : ?>
						<span class="dashicons dashicons-lock fs-dashicon fs-dashicon--muted" title="Системная таксономия"></span>
					<?php endif; ?>
					<?php if ( $has_no_terms ) : ?>
						<span class="dashicons dashicons-warning fs-dashicon fs-dashicon--danger" title="Нет термов — задания нельзя публиковать"></span>
					<?php endif; ?>
				</td>

				<?php /* Скрыто вместе с колонкой «Слаг» в шапке:
				<td class="column-slug">
					<?php render_fs_badge( $tax->slug, 'blue' ); ?>
				</td>
				*/ ?>

				<td>
					<?php render_fs_badge( $display_text, 'gray' ); ?>
				</td>

				<td>
					<?php
					render_fs_toggle(
						"is_required_status_{$tax->slug}",
						$tax->is_required,
						array(
							'readonly' => true, // Только отображение
							'id'       => 'view_tax_' . $tax->slug,
						)
					);
					?>
				</td>

				<td>
					<?php
					render_fs_toggle(
						"use_in_articles_status_{$tax->slug}",
						$tax->use_in_articles,
						array(
							'readonly' => true, // Только отображение
							'id'       => 'view_tax_articles_' . $tax->slug,
						)
					);
					?>
				</td>

				<td class="column-actions">
					<?php
					render_fs_row_actions( array(
						array(
							'label' => __( 'Настроить', 'fs-lms' ),
							'href' => admin_url( "edit-tags.php?taxonomy={$tax->slug}" ),
						),
						! $is_protected ? array(
							'label' => __( 'Изменить', 'fs-lms' ),
							'class' => 'js-edit-tax',
						) : null,
						! $is_protected ? array(
							'label' => __( 'Удалить', 'fs-lms' ),
							'class' => 'js-delete-tax fs-text-danger',
						) : null,
					) );
					?>
				</td>
			</tr>
		<?php endforeach; ?>
		</tbody>

		<tfoot>
		<tr class="fs-add-row-tr">
			<td colspan="5">
				<button type="button" class="button-link scss-add-item js-add-taxonomy" title="Добавить таксономию">
					<span class="dashicons dashicons-plus"></span>
				</button>
			</td>
		</tr>
		</tfoot>
	</table>
</div>