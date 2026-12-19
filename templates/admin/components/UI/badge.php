<?php
/**
 * @var array $template_data Приходит из функции render_fs_badge
 */
$text  = $template_data['text'] ?? '';
$color = $template_data['color'] ?? 'gray';
$class = $template_data['class'] ?? '';
$color = in_array( $color, [ 'green', 'blue', 'gray', 'yellow', 'red', 'purple' ], true ) ? $color : 'gray';
$classes = trim( 'fs-badge is-' . $color . ' ' . $class );
?>

<span class="<?php echo esc_attr( $classes ); ?>">
    <?php echo esc_html($text); ?>
</span>