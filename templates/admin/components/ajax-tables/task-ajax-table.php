<?php
/**
 * @var array[]                    $rows       Массив строк: title, edit_link, terms[slug => string]
 * @var \Inc\DTO\Subject\TaxonomyDataDTO[] $taxonomies Видимые таксономии (без "Номер задания")
 */
require_once FS_LMS_PATH . 'templates/admin/components/UI/row_actions.php';
?>
<table class="wp-list-table widefat fixed striped fs-table fs-table--task js-task-manager-table">
    <thead>
    <tr>
        <th class="tw-10">Номер</th>
        <th class="tw-10">Название задания</th>
        <?php foreach ( $taxonomies as $tax ) : ?>
            <th scope="col" class="sortable"><?php echo esc_html( $tax->name ); ?></th>
        <?php endforeach; ?>
        <th class="column-actions tw-7">Действия</th>
    </tr>
    </thead>
    <tbody>
    <?php if ( ! empty( $rows ) ) : ?>
        <?php foreach ( $rows as $row ) : ?>
            <tr>
                <td>
                    <span class="fs-badge badge-gray"><?php echo esc_html( $row['number'] ); ?></span>
                </td>
                <td class="column-title">
                    <strong><?php echo esc_html( $row['title'] ); ?></strong>
                </td>
                <?php foreach ( $taxonomies as $tax ) :
                    $val = $row['terms'][ $tax->slug ] ?? '';
                    ?>
                    <td><?php echo $val !== '' ? esc_html( $val ) : '—'; ?></td>
                <?php endforeach; ?>
                <td class="column-actions">
					<?php
					render_fs_row_actions( array(
						array(
							'label' => __( 'Редактировать', 'fs-lms' ),
							'href' => $row['edit_link'],
							'target' => '_blank',
						),
					) );
					?>
                </td>
            </tr>
        <?php endforeach; ?>
    <?php else : ?>
        <tr>
            <td colspan="<?php echo count( $taxonomies ) + 3; ?>">Заданий данного типа не найдено</td>
        </tr>
    <?php endif; ?>
    </tbody>
</table>
