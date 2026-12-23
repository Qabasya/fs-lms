<?php

declare( strict_types=1 );

use Inc\Enums\Ui\Icon;

/** Explicit icon layout for table actions. The original split button remains the default. */
function render_fs_row_actions( array $commands, bool $icons = false ): void {
	$commands = array_values( array_filter( $commands ) );
	if ( ! $commands ) {
		return;
	}

	echo $icons ? '<div class="fs-row-actions fs-row-actions--icons">' : '<div class="fs-row-actions">';
	$secondary = array();
	$destructive = array();
	$has_primary = false;
	if ( $icons ) {
		foreach ( $commands as $command ) {
			$icon = $command['icon'] ?? null;
			if ( ! $destructive && in_array( $icon, array( Icon::ActionDelete, Icon::ActionExpel ), true ) ) {
				$destructive[] = $command;
			} elseif ( ! $has_primary && in_array( $icon, array( Icon::ActionView, Icon::ActionEdit, Icon::ActionEnroll, Icon::ActionTransfer ), true ) ) {
				render_fs_row_command( $command, $icon );
				$has_primary = true;
			} else {
				$secondary[] = $command;
			}
		}
	} else {
		render_fs_row_command( array_shift( $commands ) );
		$secondary = $commands;
	}

	if ( $secondary ) {
		$id = 'fs-row-menu-' . wp_generate_uuid4();
		$label = __( 'Дополнительные действия', 'fs-lms' );
		printf(
			'<button type="button" class="fs-row-actions__more" popovertarget="%s" aria-label="%s"%s>%s</button><div id="%s" class="fs-row-menu" popover>',
			esc_attr( $id ), esc_attr( $label ),
			$icons ? ' data-tooltip="' . esc_attr( $label ) . '" data-tooltip-placement="anchor"' : '',
			( $icons ? Icon::ActionMore : Icon::ChevronDown )->svg( $icons ? 19 : 16 ), esc_attr( $id )
		);
		foreach ( $secondary as $command ) {
			render_fs_row_command( $command );
		}
		echo '</div>';
	}
	foreach ( $destructive as $command ) {
		render_fs_row_command( $command, $command['icon'] );
	}
	echo '</div>';
}

/** Command attributes are shared by links and buttons. Only navigation accepts an href. */
function render_fs_row_command( array $command, ?Icon $icon = null ): void {
	$link = isset( $command['href'] );
	if ( null !== $icon ) {
		$command['class'] = trim( ( $command['class'] ?? '' ) . ' fs-row-actions__icon' );
		if ( in_array( $icon, array( Icon::ActionDelete, Icon::ActionExpel ), true ) && ! in_array( 'fs-text-danger', explode( ' ', $command['class'] ), true ) ) {
			$command['class'] .= ' fs-text-danger';
		}
		unset( $command['title'] );
		$command['aria-label'] = $command['label'];
		$command['data-tooltip'] = $command['label'];
		$command['data-tooltip-placement'] = 'anchor';
	}
	echo $link ? '<a href="' . esc_url( $command['href'] ) . '"' : '<button type="button"';
	foreach ( $command as $key => $value ) {
		if ( in_array( $key, array( 'class', 'title', 'target', 'aria-label' ), true ) || preg_match( '/^data-[a-z0-9-]+$/D', $key ) ) {
			printf( ' %s="%s"', $key, esc_attr( (string) $value ) );
		}
	}
	echo '>' . ( null !== $icon ? $icon->svg( 19 ) : esc_html( $command['label'] ) ) . ( $link ? '</a>' : '</button>' );
}
