<?php

declare( strict_types=1 );

/** The first available command is primary. Additional commands stay inside the row. */
function render_fs_row_actions( array $commands ): void {
	$commands = array_values( array_filter( $commands ) );
	if ( ! $commands ) {
		return;
	}

	echo '<div class="fs-row-actions">';
	render_fs_row_command( array_shift( $commands ) );
	if ( $commands ) {
		$id = 'fs-row-menu-' . wp_generate_uuid4();
		printf(
			'<button type="button" class="fs-row-actions__more" popovertarget="%s" aria-label="%s">…</button><div id="%s" class="fs-row-menu" popover>',
			esc_attr( $id ), esc_attr__( 'Дополнительные действия', 'fs-lms' ), esc_attr( $id )
		);
		foreach ( $commands as $command ) {
			render_fs_row_command( $command );
		}
		echo '</div>';
	}
	echo '</div>';
}

/** Command attributes are shared by links and buttons. Only navigation accepts an href. */
function render_fs_row_command( array $command ): void {
	$link = isset( $command['href'] );
	echo $link ? '<a href="' . esc_url( $command['href'] ) . '"' : '<button type="button"';
	foreach ( $command as $key => $value ) {
		if ( in_array( $key, array( 'class', 'title', 'target' ), true ) || preg_match( '/^data-[a-z0-9-]+$/D', $key ) ) {
			printf( ' %s="%s"', $key, esc_attr( (string) $value ) );
		}
	}
	echo '>' . esc_html( $command['label'] ) . ( $link ? '</a>' : '</button>' );
}
