<?php
/**
 * Личный кабинет (профиль) — полноэкранный SPA.
 *
 * Статичный каркас: бренд, топбар, оверлеи. Сайдбар (#profNav, #profUser) и
 * сцену (#profStage) наполняет JS по конфигу `window.fsProfile` (роль → витрина).
 * Доступ и режим (read-only) приходят с сервера через ProfileViewResolver.
 *
 * @package FS LMS
 */

use Inc\Enums\Ui\Icon;

if ( ! is_user_logged_in() ) {
	wp_safe_redirect( home_url( '/sign-in/' ) );
	exit;
}

// Логотип из настроек оформления (ProfileController → set_query_var); '' — дефолтный знак.
$fs_brand_logo_url = (string) get_query_var( 'fs_lms_brand_logo_url', '' );
?>
<!DOCTYPE html>
<html <?php language_attributes(); ?>>
<head>
	<meta charset="<?php bloginfo( 'charset' ); ?>">
	<meta name="viewport" content="width=device-width, initial-scale=1">
	<title>Личный кабинет</title>
	<?php wp_head(); ?>
</head>
<body <?php body_class( 'fs-profile-page' ); ?>>

<div class="prof-app">

	<aside class="prof-sidebar" id="profSidebar">
		<div class="prof-brand">
			<div class="prof-brand-mark">
				<?php if ( '' !== $fs_brand_logo_url ) : ?>
					<img class="prof-brand-logo" src="<?php echo esc_url( $fs_brand_logo_url ); ?>" alt="">
				<?php else : ?>
					<?php echo Icon::BrandMark->svg(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
				<?php endif; ?>
			</div>
			<template data-profile-brand-default><?php echo Icon::BrandMark->svg(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></template>
			<div>
				<div class="prof-brand-name"><span>Шаг в будущее</span></div>
				<div class="prof-brand-sub">Личный кабинет</div>
			</div>
			<button type="button" class="prof-collapse" id="profCollapse" title="Свернуть меню">
				<?php echo Icon::SidebarCollapse->svg(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
			</button>
		</div>

		<!-- Навигация + группы наполняет JS из window.fsProfile -->
		<div class="prof-side-scroll" id="profNav"></div>

		<!-- Блок пользователя наполняет JS -->
		<div class="prof-side-user" id="profUser"></div>
	</aside>

	<div class="prof-main">
		<header class="prof-topbar">
			<button type="button" class="prof-mtoggle" id="profMenuOn" title="Развернуть меню" aria-controls="profSidebar" aria-expanded="false">
				<?php echo Icon::SidebarExpand->svg(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
			</button>
			<div class="prof-tb-titles">
				<div class="prof-tb-title" id="profTbTitle">Главная</div>
			</div>
			<span class="prof-tb-spacer"></span>
			<?php // Плашка «Временный доступ» (trial-banner.js): стоит слева от баннера «Идёт сейчас», плашки не мешают друг другу. ?>
			<div class="prof-tb-trial" id="profTrial" hidden title="<?php echo esc_attr__( 'Для полного доступа родитель должен заполнить персональные данные в отправленной форме', 'fs-lms' ); ?>">
				<?php echo Icon::Clock->svg( 16 ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
				<span class="prof-tb-trial-text"><?php esc_html_e( 'Временный доступ', 'fs-lms' ); ?></span>
			</div>
			<?php // Баннер занятия ученика или открытой преподавателем группы (live-banner.js). ?>
			<button type="button" class="prof-tb-live" id="profLive" hidden>
				<span class="prof-tb-live-dot" aria-hidden="true"></span>
				<span class="prof-tb-live-status"><?php esc_html_e( 'Идёт занятие', 'fs-lms' ); ?> ·</span>
				<span class="prof-tb-live-text" id="profLiveText"><?php esc_html_e( 'Идёт сейчас', 'fs-lms' ); ?></span>
			</button>
			<span class="prof-tb-spacer"></span>
			<button class="prof-icon-ghost" id="profBell" aria-haspopup="true" title="Уведомления">
				<?php echo Icon::Bell->svg(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
				<span class="prof-bell-badge" id="profBellBadge" hidden></span>
			</button>
			<a class="prof-icon-ghost prof-home-btn" href="<?php echo esc_url( home_url( '/' ) ); ?>" title="Вернуться на главную">
				<?php echo Icon::Home->svg(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
			</a>
		</header>

		<!-- Экраны создаёт JS из window.fsProfile.screens -->
		<div class="prof-stage" id="profStage"></div>
		<noscript><p>Для работы личного кабинета включите JavaScript.</p></noscript>
	</div>
</div>

<!-- Shared overlays -->
<div class="prof-ctx-backdrop" id="profCtxBackdrop"></div>
<div class="prof-ctx-menu" id="profCtxMenu"></div>
<div class="prof-grade-pop" id="profGradePop"></div>
<!-- Поповер уведомлений (свой контейнер — не переиспользует prof-ctx-menu) -->
<div class="prof-notif-pop" id="profNotifPop" hidden></div>
<!-- Закреплённые важные уведомления: плашка сверху по центру, пока действие не выполнено -->
<div class="prof-pin" id="profPin" role="alert" hidden></div>
<div class="prof-toast" id="profToast">
	<?php echo Icon::Check->svg(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
	<span>Готово</span>
</div>

<?php wp_footer(); ?>
</body>
</html>
