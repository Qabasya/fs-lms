/**
 * Admin-JS модуля SmartCaptcha (self-contained, вне core-бандла и вне ESLint src/js).
 * Сохранение ключей секции «Настройка Yandex SmartCaptcha» в табе «Конфигурация».
 *
 * Глобал fsLmsSmartCaptcha = { ajaxurl, action, nonce } — локализуется в SmartCaptchaSettingsController.
 */
( function ( $ ) {
	'use strict';

	$( function () {
		var $form = $( '#fs-smart-captcha-form' );
		if ( ! $form.length || typeof window.fsLmsSmartCaptcha === 'undefined' ) {
			return;
		}

		$form.on( 'submit', function ( e ) {
			e.preventDefault();

			var $btn    = $( '#fs-smart-captcha-save' );
			var $status = $( '#fs-smart-captcha-status' );
			var $site   = $( '#fs-captcha-site:enabled' );
			var $server = $( '#fs-captcha-server:enabled' );
			var $clear  = $( '#fs-captcha-server-clear' );
			var draft   = $server.val() || '';
			var clear   = $clear.is( ':checked' );
			var payload = { action: window.fsLmsSmartCaptcha.action, security: window.fsLmsSmartCaptcha.nonce };
			if ( $site.length ) {
				payload.captcha_site_key = $site.val();
			}
			if ( $server.length && ( clear || draft.trim() ) ) {
				payload.captcha_server_key = clear ? '' : draft.trim();
			}

			$btn.prop( 'disabled', true );
			$status.text( '' ).removeClass( 'fs-config-status--ok fs-config-status--err' );

			$.post( window.fsLmsSmartCaptcha.ajaxurl, payload ).done( function ( res ) {
				if ( res.success ) {
					if ( 'captcha_server_key' in payload ) {
						$server.attr( 'placeholder', clear ? 'Ключ не задан' : 'Ключ задан' );
						if ( draft === $server.val() && clear === $clear.is( ':checked' ) ) {
							$server.val( '' );
							$clear.prop( 'checked', false );
						}
					}
					$status.text( 'Сохранено.' ).addClass( 'fs-config-status--ok' );
				} else {
					$status.text( ( res.data && res.data.message ) || res.data || 'Ошибка.' ).addClass( 'fs-config-status--err' );
				}
			} ).fail( function () {
				$status.text( 'Ошибка сети.' ).addClass( 'fs-config-status--err' );
			} ).always( function () {
				$btn.prop( 'disabled', false );
			} );
		} );
	} );
}( jQuery ) );
