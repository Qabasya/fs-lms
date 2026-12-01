<?php
/**
 * Условие задачи в плеере.
 *
 * @var array  $cond_task  Бандл задачи с template и condition_html.
 * @var string $cond_class Класс обёртки одиночного условия.
 *
 * @package FS LMS
 */

declare( strict_types=1 );

use Inc\Enums\Subject\TaskTemplate;
use Inc\Shared\SafeHtml;

defined( 'ABSPATH' ) || exit;

$cond_html = $cond_task['condition_html'] ?? '';
if ( is_array( $cond_html ) ) {
	$cond_html = array_filter( $cond_html, static fn( string $part ): bool => '' !== $part );
}

if ( '' === $cond_html || array() === $cond_html ) {
	return;
}
?>
<div class="<?php echo esc_attr( $cond_class ); ?>">
	<?php if ( is_array( $cond_html ) ) : ?>
		<?php foreach ( $cond_html as $cond_key => $cond_part ) : ?>
			<div class="fs-task-subpart">
				<h3 class="fs-task-subpart__label">
					<?php
					echo esc_html(
						TaskTemplate::Triple->value === ( $cond_task['template'] ?? '' )
							? __( 'Задание №', 'fs-lms' ) . $cond_key
							/* translators: %s: номер условия */
							: sprintf( __( 'Условие %s', 'fs-lms' ), $cond_key )
					);
					?>
				</h3>
				<div class="fs-task-subpart__body"><?php echo SafeHtml::post( $cond_part ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- SafeHtml пропускает только разрешённую разметку. ?></div>
			</div>
		<?php endforeach; ?>
	<?php else : ?>
		<?php echo SafeHtml::post( $cond_html ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- SafeHtml пропускает только разрешённую разметку. ?>
	<?php endif; ?>
</div>
