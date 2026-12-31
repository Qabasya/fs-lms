/**
 * Оболочка плеера (D18): тост, data-toast заглушки топбара. UI-слой без AJAX.
 */
import { showSlotToast } from '../common/components/toast.js';
import { BACK_STORAGE_KEY, profileReturnUrl, profileReferrer } from './nav-link.js';

/**
 * Всплывающее уведомление плеера.
 *
 * @param {string}           msg  Текст
 * @param {'ok'|'error'}     kind Ошибка — красный крестик вместо галочки и дольше на экране:
 *                                с неё снимают скриншот с кодом и номером инцидента.
 * @param {?string}          icon  Необязательная SVG-иконка из общего набора.
 */
export function toast( msg, kind = 'ok', icon = null ) {
	showSlotToast( document.getElementById( 'fsToast' ), msg, {
		type: kind,
		duration: kind === 'error' ? 9000 : 2200,
		icon,
	} );
}

export function initShell() {
	if ( ! document.getElementById( 'fsPlayerApp' ) ) { return; }

	// Серверные прогресс-бары: ширина приходит числом в data-width (0–100).
	// Ширину задаёт CSS через var(--progress) — JS только выставляет переменную.
	document.querySelectorAll( '[data-width]' ).forEach( ( el ) => {
		el.style.setProperty( '--progress', `${ parseInt( el.dataset.width, 10 ) || 0 }%` );
	} );

	document.querySelectorAll( '[data-toast]' ).forEach( ( el ) => {
		el.addEventListener( 'click', () => toast( el.dataset.toast ) );
	} );

	initHeadroom();
	initBack();
}

/**
 * Кнопка «Назад» (`.s-back`): возвращает на экран кабинета, с которого открыли урок, в том же состоянии
 * (группа, месяц, вкладка живут в адресе кабинета — см. profile/nav-state.js). Экран запоминается на
 * вкладку и сохраняется при переходе между уроками. Используем обычную ссылку, чтобы и Ctrl/Cmd+клик
 * открывал адрес кабинета, а переход по истории не возвращал пользователя на страницу входа.
 */
function initBack() {
	const link = document.querySelector( '.s-back' );
	if ( ! link ) { return; }

	const profileUrl = link.dataset.profile || '';
	let stored = '';
	try {
		stored = window.sessionStorage.getItem( BACK_STORAGE_KEY ) || '';
	} catch ( e ) { /* хранилище закрыто — достаточно referrer */ }

	const referrer = document.referrer;
	link.href = profileReturnUrl( { referrer, profileUrl, stored, fallback: link.href } );
	document.querySelectorAll( '.wb-back, [data-player-back]' ).forEach( ( back ) => {
		back.href = link.href;
	} );
	if ( profileReferrer( referrer, profileUrl ) ) {
		try { window.sessionStorage.setItem( BACK_STORAGE_KEY, link.href ); } catch ( e ) { /* хранилище закрыто */ }
	}
}

/** Сдвиг прокрутки, после которого шапка реагирует на направление, px. */
const HEADROOM_DELTA = 8;

/**
 * Шапка плеера — как у сайта (Tasks.md З4): липкая, но прячется при прокрутке
 * вниз и возвращается при прокрутке вверх, так что «К курсу» всегда в одном
 * жесте. Класс на #fsPlayerApp двигает и шапку, и липкий воркбар работы
 * (он встаёт на место шапки, пока та спрятана) — стили в _shell.scss/_step-work.scss.
 */
function initHeadroom() {
	const app    = document.getElementById( 'fsPlayerApp' );
	const header = app?.querySelector( '.s-top' );
	if ( ! header ) { return; }

	let last    = window.scrollY;
	let pending = false;

	const update = () => {
		pending = false;
		const y = window.scrollY;
		if ( Math.abs( y - last ) < HEADROOM_DELTA ) { return; }
		// Пока шапка в собственной высоте от верха — не прячем: прятать ещё нечего.
		app.classList.toggle( 'top-hidden', y > last && y > header.offsetHeight );
		last = y;
	};

	window.addEventListener( 'scroll', () => {
		if ( ! pending ) {
			pending = true;
			window.requestAnimationFrame( update );
		}
	}, { passive: true } );
}
