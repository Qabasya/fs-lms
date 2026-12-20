import '../../_types.js';
import { AlertModal } from '../../modals/alert-modal.js';
import { ConfirmModal } from '../../modals/confirm-modal.js';

const $ = jQuery;

export const ConfigSettings = {

	init() {
		if ( ! $( '#tab-config, #tab-exams, .js-copy-key' ).length ) {
			return;
		}
		this.bindEvents();
		this.bindExamProfiles();
	},

	bindExamProfiles() {
		document.querySelectorAll('[data-exam-target]').forEach(select => {
			const panel = document.getElementById(select.dataset.examTarget);
			const form = select.form;
			const structure = form.querySelector('[data-exam-structure]');
			const dropdown = select.closest('.fs-exam-select');
			const link = dropdown.parentElement.querySelector('[data-exam-open]');
			const selected = dropdown.querySelector('[data-exam-selected]');
			const options = dropdown.querySelectorAll('[data-exam-option]');
			options.forEach(option => option.addEventListener('click', () => {
				select.value = option.dataset.examOption;
				select.dispatchEvent(new Event('change'));
			}));
			let initial = select.value;
			const date = document.getElementById('fs-config-exam-date-' + form.elements.key.value);
			const update = () => {
				const type = select.value;
				const editable = ['ege', 'oge'].includes(type);
				panel.hidden = !type && !initial;
				link.hidden = panel.hidden;
				structure.hidden = structure.disabled = !editable;
				if (date) { date.closest('.fs-field').hidden = !type && !date.value; }
				form.querySelector('[data-fixed-format]').textContent = editable ? '' :
					(type ? 'Структуру, время и шкалу задаёт компьютерная станция информатики.' : 'После сохранения останутся только контрольные.');
				const weights = Array.from(form.querySelectorAll('[data-weight]'));
				const max = weights.reduce((sum, field) => sum + Number(field.value), 0);
				const scale = form.elements.exam_scale.value.trim().split(/[\s,;]+/).filter(Boolean);
				const label = select.selectedOptions[0].textContent;
				selected.textContent = label;
				options.forEach(option => option.setAttribute('aria-pressed', String(option.dataset.examOption === type)));
				panel.querySelector('[data-exam-summary]').textContent = editable ?
					label + ' · ' + form.elements.exam_year.value + ' · ' + weights.length + ' заданий · ' + max + ' балл.' : label;
				form.querySelector('[data-scale-hint]').textContent = (type === 'oge' ? 'Отметки от 2 до 5' : 'Тестовые баллы от 0 до 100') +
					' через пробел для 0–' + max + ' первичных баллов. Введено ' + scale.length + ' из ' + (max + 1) + '.';
			};
			const open = () => {
				panel.open = true;
				panel.scrollIntoView({block: 'start'});
			};
			link.addEventListener('click', event => { event.preventDefault(); open(); });
			select.addEventListener('change', () => { update(); if (!panel.hidden) { open(); } });
			form.addEventListener('input', update);
			form.addEventListener('submit', event => {
				event.preventDefault();
				const status = form.querySelector('[role="status"]');
				const button = form.querySelector('[type="submit"]');
				button.disabled = true;
				status.textContent = 'Сохранение…';
				const payload = Object.fromEntries(new FormData(form));
				payload.action = fs_lms_vars.ajax_actions.saveSubjectExam;
				$.post(fs_lms_vars.ajaxurl, payload).done(res => {
					if (res.success) { initial = payload.exam_type; }
					status.textContent = res.success ? 'Сохранено' : (res.data?.message || res.data || 'Ошибка сохранения');
				}).fail(() => { status.textContent = 'Не удалось сохранить формат'; })
					.always(() => { button.disabled = false; });
			});
			update();
		});
	},
	bindEvents() {
		// Кнопка «Сохранить» есть в каждой карточке формы; сохраняется вся форма, статус показывается у нажатой кнопки.
		$( '#fs-config-form' ).on( 'submit', ( e ) => {
			e.preventDefault();
			const submitter = e.originalEvent && e.originalEvent.submitter;
			this.saveConfig( $( submitter ).closest( '.fs-card' ) );
		} );

		$( document ).on( 'click', '.js-generate-key', ( e ) => {
			const type = $( e.currentTarget ).data( 'type' );
			this.generateKey( type );
		} );

		$( document ).on( 'click', '.js-copy-key', ( e ) => {
			const targetId = $( e.currentTarget ).data( 'target' );
			this.copyToClipboard( targetId, e.currentTarget );
		} );
	},

	/** Поля секции «Экзамены для гостей»: присутствуют в форме только при активном WooCommerce (имена — `exam_*`, `center_*`). */
	examFields( $form ) {
		const fields = {};
		$form.find( '[data-exam-field]' ).each( ( _, el ) => {
			fields[ el.name ] = $( el ).val();
		} );
		return fields;
	},

	saveConfig( $card ) {
		const $form   = $( '#fs-config-form' );
		const $scope  = $card && $card.length ? $card : $form;
		const $status = $scope.find( '.js-config-status' ).first();
		const $btn    = $form.find( '.js-config-save' );
		if ( ! $btn.length ) {
			return;
		}

		$form.find( '.js-config-status' ).text( '' ).removeClass( 'fs-config-status--ok fs-config-status--err' );
		$btn.prop( 'disabled', true );

		const payload = {
			action: fs_lms_vars.ajax_actions.saveConfig,
			security: fs_lms_vars.nonces.config,
			...this.examFields( $form ),
		};
		[ 'test_env', 'consultation_url' ].forEach( ( name ) => {
			const $field = $form.find( '[name="' + name + '"]' );
			if ( $field.length && ! $field.is( ':disabled' ) ) {
				payload[ name ] = $field.is( ':checkbox' ) ? ( $field.is( ':checked' ) ? 1 : 0 ) : $field.val();
			}
		} );
		const $otp = $form.find( '[name="otp_bypass_code"]:enabled' );
		const $clearOtp = $form.find( '[name="clear_otp_bypass_code"]' );
		const otpDraft = $otp.val();
		const clearOtp = $clearOtp.is( ':checked' );
		if ( $otp.length && ( clearOtp || otpDraft.trim() ) ) {
			payload.otp_bypass_code = clearOtp ? '' : otpDraft.trim();
		}
		$.post( fs_lms_vars.ajaxurl, payload )
			.done( ( res ) => {
				if ( res.success ) {
					if ( Object.hasOwn( payload, 'otp_bypass_code' ) ) {
						$otp.attr( 'placeholder', clearOtp ? 'Код не задан' : 'Код задан' );
						if ( otpDraft === $otp.val() && clearOtp === $clearOtp.is( ':checked' ) ) {
							$otp.val( '' );
							$clearOtp.prop( 'checked', false );
						}
					}
					$status.text( 'Сохранено.' ).addClass( 'fs-config-status--ok' );
				} else {
					$status.text( res.data || 'Ошибка.' ).addClass( 'fs-config-status--err' );
				}
			} )
			.fail( () => {
				$status.text( 'Ошибка сети.' ).addClass( 'fs-config-status--err' );
			} )
			.always( () => {
				$btn.prop( 'disabled', false );
			} );
	},

	generateKey( type ) {
		const isEncKey   = type === 'enc_key';
		const outputId   = isEncKey ? 'fs-enc-key-output' : 'fs-hash-salt-output';
		const valueId    = isEncKey ? 'fs-enc-key-value' : 'fs-hash-salt-value';

		const doRequest = ( confirm = false ) => {
			$.post( fs_lms_vars.ajaxurl, {
				action:   fs_lms_vars.ajax_actions.generateKey,
				security: fs_lms_vars.nonces.config,
				type:     type,
				confirm:  confirm ? 1 : 0,
			} )
				.done( ( res ) => {
					if ( res.success ) {
						$( '#' + valueId ).val( res.data.define );
						$( '#' + outputId ).removeAttr( 'hidden' );
					} else {
						const msg = res.data || 'Ошибка генерации.';
						// Предупреждение о перегенерации — предлагаем подтверждение
						if ( msg.includes( 'зашифрованные данные' ) ) {
							ConfirmModal.show( {
								title:     'Внимание',
								message:   msg,
								confirmText: 'Всё равно сгенерировать',
								onConfirm: () => doRequest( true ),
							} );
						} else {
							AlertModal.show( { title: 'Ошибка', message: msg } );
						}
					}
				} )
				.fail( () => {
					AlertModal.show( { title: 'Ошибка', message: 'Ошибка сети.' } );
				} );
		};

		doRequest();
	},

	copyToClipboard( targetId, btn ) {
		const $textarea = $( '#' + targetId );
		if ( ! $textarea.length ) {
			return;
		}

		navigator.clipboard.writeText( $textarea.val() ).then( () => {
			const $btn = $( btn );
			const orig = $btn.text();
			$btn.text( 'Скопировано!' );
			setTimeout( () => $btn.text( orig ), 2000 );
		} );
	},
};
