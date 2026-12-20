<?php

declare( strict_types=1 );

/**
 * @var string $active_tab
 * @var array $tabs
 * @var array|null $selected_tab
 * @var array $tab_data
 */

defined( 'ABSPATH' ) || exit;
?>

<div class="wrap">
	<div class="fs-page-header">
		<div class="fs-page-header__content">
			<h1 class="fs-page-header__title">Настройки плагина</h1>
		</div>
		<p class="fs-page-header__desc">Здесь можно изменить основные настройки плагина.</p>
	</div>

	<hr class="wp-header-end">

	<nav class="nav-tab-wrapper" aria-label="Разделы настроек">
		<?php foreach ( $tabs as $tab_id => $tab ) : ?>
			<a href="<?php echo esc_url( $tab['url'] ); ?>" class="nav-tab<?php echo $active_tab === $tab_id ? ' nav-tab-active' : ''; ?>"<?php if ( $active_tab === $tab_id ) : ?> aria-current="page"<?php endif; ?>>
				<?php echo esc_html( $tab['title'] ); ?>
			</a>
		<?php endforeach; ?>
	</nav>

	<div class="tab-content">
		<?php if ( null === $selected_tab ) : ?>
			<div class="notice notice-error"><p>Раздел настроек недоступен.</p></div>
		<?php else : ?>
			<?php
			extract( $tab_data, EXTR_SKIP ); // phpcs:ignore WordPress.PHP.DontExtract.extract_extract
			require $selected_tab['path'];
			?>
		<?php endif; ?>
	</div>
</div>

<?php
$modals = array(
	'tab-1'     => 'subject-modal.php',
	'tab-3'     => 'enrollment/academic-period-modal.php',
	'tab-5'     => 'enrollment/consent-definition-modal.php',
	'tab-rooms' => 'enrollment/room-modal.php',
);
if ( null !== $selected_tab && isset( $modals[ $active_tab ] ) ) {
	require __DIR__ . '/components/modals/' . $modals[ $active_tab ];
}
