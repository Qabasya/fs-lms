<?php
/**
 * Секция настроек модуля SmartCaptcha в табе «Конфигурация».
 * Рендерится через generic-хук ядра `fs_lms_config_sections` (ядро о модуле не знает).
 *
 * @var \Inc\Modules\SmartCaptcha\Config\SmartCaptchaConfig $config
 *
 * @package Inc\Modules\SmartCaptcha
 */

declare( strict_types=1 );

defined( 'ABSPATH' ) || exit;

require_once FS_LMS_PATH . 'templates/admin/components/UI/ui_renderers.php';

$can_edit   = current_user_can( \Inc\Enums\Access\Capability::Admin->value );
$site_key   = $config->siteKey();
$site_const = $config->siteKeyFromConstant();
$srv_const  = $config->serverKeyFromConstant();
$has_server_key = '' !== $config->serverKey();
?>

<form id="fs-smart-captcha-form" class="fs-config-form">
	<div class="fs-card fs-card--flat">

		<div class="fs-card__header">
			<h2 class="fs-card__title">Настройка Yandex SmartCaptcha</h2>
			<div class="fs-card__actions">
				<a href="#" class="fs-config-help-link js-open-help-modal" data-provider="smartcaptcha">
					Как подключить? <span class="dashicons dashicons-external"></span>
				</a>
			</div>
		</div>

		<div class="fs-card__body">
			<p class="fs-card__desc">
				Защита формы заявки (<code>/lms/apply</code>) и формы входа (<code>/sign-in/</code>) от ботов. Оба ключа создаются в консоли
				Yandex Cloud → SmartCaptcha. Можно задать константами <code>FS_LMS_CAPTCHA_SITE_KEY</code> /
				<code>FS_LMS_CAPTCHA_SERVER_KEY</code> в <code>wp-config.php</code> (тогда поля только для чтения).
			</p>

			<div class="fs-field">
				<label for="fs-captcha-site" class="fs-field__label">
					SmartCaptcha — клиентский ключ
					<?php if ( $site_const ) : ?>
						<?php render_fs_badge( 'wp-config', 'blue' ); ?>
					<?php endif; ?>
				</label>
				<div class="fs-field__control">
					<input
						type="text"
						id="fs-captcha-site"
						name="captcha_site_key"
						class="regular-text"
						value="<?php echo esc_attr( $site_key ); ?>"
						<?php disabled( ! $can_edit || $site_const ); ?>
					/>
				</div>
				<p class="fs-field__desc">Публичный ключ виджета Yandex SmartCaptcha на формах <code>/lms/apply</code> и <code>/sign-in/</code>.</p>
			</div>

			<div class="fs-field">
				<label for="fs-captcha-server" class="fs-field__label">
					SmartCaptcha — серверный ключ
					<?php if ( $srv_const ) : ?>
						<?php render_fs_badge( 'wp-config', 'blue' ); ?>
					<?php endif; ?>
				</label>
				<div class="fs-field__control">
					<input
						type="password"
						id="fs-captcha-server"
						name="captcha_server_key"
						class="regular-text"
						autocomplete="new-password"
						placeholder="<?php echo $has_server_key ? 'Ключ задан' : 'Ключ не задан'; ?>"
						<?php disabled( ! $can_edit || $srv_const ); ?>
					/>
				</div>
				<?php if ( $can_edit && ! $srv_const ) : ?>
					<label><input type="checkbox" id="fs-captcha-server-clear"> Удалить серверный ключ</label>
				<?php endif; ?>
				<p class="fs-field__desc">Секретный ключ для серверной проверки токена.</p>
			</div>

		</div>

		<?php if ( $can_edit && ( ! $site_const || ! $srv_const ) ) : ?>
			<div class="fs-card__footer">
				<button type="submit" id="fs-smart-captcha-save" class="button button-primary">Сохранить</button>
				<span class="fs-config-status" id="fs-smart-captcha-status"></span>
			</div>
		<?php endif; ?>

	</div>
</form>
