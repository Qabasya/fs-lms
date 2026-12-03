<?php
/**
 * @var string                               $subject              Ключ предмета
 * @var string                               $term                 Слаг типа задания
 * @var \Inc\DTO\Task\TaskTypeBoilerplateDTO[]     $boilerplates         Список boilerplate
 * @var string                               $display_name         Отображаемое имя типа задания
 * @var string                               $subject_display_name Отображаемое имя предмета
 * @var string                               $back_url             PageRoutes кнопки «Назад»
 */

use Inc\Enums\Wp\Nonce;
require_once FS_LMS_PATH . 'templates/admin/components/UI/row_actions.php';
?>

<div class="wrap boilerplate-manager-wrapper">
	<?php wp_nonce_field( Nonce::SaveBoilerplate->value, 'security' ); ?>

	<h1 class="wp-heading-inline">Типовые условия</h1>
	<p class="description"><?php echo esc_html( $display_name ); ?> / <?php echo esc_html( $subject_display_name ); ?></p>
	<hr class="wp-header-end">

	<table class="wp-list-table widefat fixed striped fs-table js-boilerplate-table">
		<thead>
		<tr>
			<th class="  tw-60">Название шаблона</th>
			<th class="column-actions tw-7" >Действия</th>
		</tr>
		</thead>

		<tbody id="the-list">
		<?php if ( empty( $boilerplates ) ) : ?>
			<tr class="no-items">
				<td colspan="2">Для этого задания еще не создано типовых условий.</td>
			</tr>
		<?php else : ?>
			<?php foreach ( $boilerplates as $bp ) : ?>
				<tr data-uid="<?php echo esc_attr( $bp->uid ); ?>">
					<td class="column-title">
						<strong>
							<a href="<?php echo esc_url( admin_url( "admin.php?page=fs_boilerplate_manager&subject=$subject&term=$term&action=edit&uid={$bp->uid}" ) ); ?>">
								<?php echo esc_html( $bp->title ); ?>
							</a>
						</strong>
					</td>
					<td class="column-actions">
						<?php
						render_fs_row_actions( array(
							array(
								'label' => __( 'Изменить', 'fs-lms' ),
								'href' => admin_url( "admin.php?page=fs_boilerplate_manager&subject=$subject&term=$term&action=edit&uid={$bp->uid}" ),
							),
							array(
								'label' => __( 'Удалить', 'fs-lms' ),
								'class' => 'delete-boilerplate-link fs-text-danger',
								'data-uid' => $bp->uid,
							),
						) );
						?>
					</td>
				</tr>
			<?php endforeach; ?>
		<?php endif; ?>
		</tbody>

		<tfoot>
		<tr class="fs-add-row-tr">
			<td colspan="2">
				<a href="<?php echo esc_url( admin_url( "admin.php?page=fs_boilerplate_manager&subject=$subject&term=$term&action=new" ) ); ?>"
					class="button-link scss-add-item js-add-boilerplate"
					title="Добавить новое условие">
					<span class="dashicons dashicons-plus"></span>
				</a>
			</td>
		</tr>
		</tfoot>



	</table>

	<p class="fs-mt-xl">
		<a href="<?php echo esc_url( $back_url ); ?>" class="button">
			&larr; Назад в Менеджер шаблонов
		</a>
	</p>
</div>

<?php
// Подключение модального окна (путь относительно папки templates/)
$modal_path = rtrim( plugin_dir_path( __FILE__ ), '/' ) . '/components/modals/confirm-modal.php';
if ( file_exists( $modal_path ) ) {
    include $modal_path;
}
?>