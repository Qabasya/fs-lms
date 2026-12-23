<?php
/** Compact Manage JOIN controls. The code itself never appears in row HTML. */
use Inc\Enums\Ui\Icon;

$joinType = $app->joinFormType->value;
$joinLabels = array( 'contract' => 'Договор', 'offer' => 'Оферта' );
$joinLive = $app->joinIssued && null !== $timeLeft( $app->joinCodeExpiresAt );
$menuId = 'fs-row-menu-' . wp_generate_uuid4();
?>
<div class="fs-join" data-join-cell data-join-issued="<?php echo (int) $app->joinIssued; ?>" data-join-live="<?php echo (int) $joinLive; ?>" data-join-type="<?php echo esc_attr( $joinType ); ?>">
	<div class="fs-row-actions fs-row-actions--icons">
		<span class="stc stc-saved" data-join-badge><?php echo esc_html( $joinLabels[ $joinType ] ); ?></span>
		<?php render_fs_row_command( array( 'label' => 'Копировать ссылку', 'data-join-action' => 'copy' ), Icon::ActionCopy ); ?>
		<?php render_fs_row_command( array( 'label' => 'Продлить ссылку', 'data-join-action' => 'renew' ), Icon::ActionRefresh ); ?>
		<button type="button" class="fs-row-actions__more" data-join-menu popovertarget="<?php echo esc_attr( $menuId ); ?>" aria-label="<?php echo $app->joinIssued ? 'Дополнительные действия' : 'Создать ссылку'; ?>" data-tooltip="<?php echo $app->joinIssued ? 'Дополнительные действия' : 'Создать ссылку'; ?>" data-tooltip-placement="anchor">
			<span data-join-more><?php echo Icon::ActionMore->svg( 19 ); ?></span>
			<span data-join-create><?php echo Icon::ActionLink->svg( 19 ); ?> Создать ссылку</span>
		</button>
		<div id="<?php echo esc_attr( $menuId ); ?>" class="fs-row-menu" popover>
			<?php foreach ( $joinLabels as $type => $label ) : ?>
				<?php render_fs_row_command( array( 'label' => $label, 'data-join-action' => 'create', 'data-join-target' => $type ) ); ?>
				<?php render_fs_row_command( array( 'label' => 'Заменить на ' . $label, 'data-join-action' => 'switch', 'data-join-target' => $type ) ); ?>
			<?php endforeach; ?>
			<?php render_fs_row_command( array( 'label' => $app->parentPersonId ? 'Сменить родителя' : 'Назначить родителя', 'class' => 'js-select-existing-parent', 'data-application-id' => (string) $app->id ) ); ?>
			<?php if ( $app->parentPersonId ) : ?>
				<?php render_fs_row_command( array( 'label' => 'Снять назначение', 'class' => 'js-remove-parent-assignment fs-text-danger', 'data-application-id' => (string) $app->id ) ); ?>
			<?php endif; ?>
		</div>
	</div>
	<small data-join-term class="fs-join-term <?php echo esc_attr( $termTone( $app->joinCodeExpiresAt, HOUR_IN_SECONDS * 8, DAY_IN_SECONDS ) ); ?>"><?php echo esc_html( $joinLive ? 'До ' . get_date_from_gmt( $app->joinCodeExpiresAt, 'd.m.Y, H:i' ) : 'Срок истёк' ); ?></small>
	<small class="fs-join-feedback" data-join-feedback role="status"></small>
</div>
