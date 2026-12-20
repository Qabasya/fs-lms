<?php

declare( strict_types=1 );

defined( 'ABSPATH' ) || exit;
?>

<div id="tab-rooms" class="tab-pane active fs-admin-ui">
	<div class="fs-page-header">
		<div class="fs-page-header__content">
			<h2 class="fs-page-header__title">Кабинеты</h2>
		</div>
	</div>

	<?php settings_errors(); ?>

	<div id="fs-room-directory-notice" aria-live="polite"></div>
	<div id="fs-room-directory">
		<?php require __DIR__ . '/rooms-table.php'; ?>
	</div>
</div>
