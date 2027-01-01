/**
 * Рейка шагов урока (Tasks.md З4): квадраты-номера вместо ленты шагов и кнопок
 * «Назад/Далее». Клик — переход к шагу (закрытый гейт — тост), наведение или
 * фокус — общая подсказка с типом и названием шага.
 *
 * На телефоне рейка — горизонтальная полоса над контентом; наведения там нет,
 * поэтому тип и название текущего шага пишутся строкой под полосой.
 */
import { getCore, onRefresh } from './core.js';
import { esc, ICO, typeIco, typeMeta } from './icons.js';
import { toast } from './shell.js';

export function initRail() {
	const rail = document.getElementById( 'fsRail' );
	const core = getCore();
	if ( ! rail || ! core ) { return; }
	const cur = document.getElementById( 'fsRailCur' );

	const render = () => {
		// Перерисовка не должна выбивать фокус клавиатуры с квадрата.
		const focused = rail.contains( document.activeElement ) ? document.activeElement.dataset.goto : null;
		rail.innerHTML = core.panels.map( ( p, i ) => stepHtml( p, i, i === core.activeIndex(), stepNumber( core, i ) ) ).join( '' );
		const active = core.panels[ core.activeIndex() ];
		if ( cur && active ) {
			const num = stepNumber( core, core.activeIndex() );
			cur.textContent = `${ num ? num + '. ' : '' }${ typeMeta( active.dataset.stepType, active.dataset.workType ).label } · ${ active.dataset.title || '' }`;
		}
		keepVisible( rail, rail.querySelector( '.rs-step.cur' ) );
		if ( null !== focused ) { rail.querySelector( `[data-goto="${ focused }"]` )?.focus(); }
	};

	rail.addEventListener( 'click', ( e ) => {
		const btn = e.target.closest( '[data-goto]' );
		if ( ! btn ) { return; }
		const i = parseInt( btn.dataset.goto, 10 );
		if ( 'locked' === core.panels[ i ].dataset.gate ) {
			toast( 'Шаг откроется, когда будет решено предыдущее задание' );
			return;
		}
		core.show( i );
	} );

	render();
	onRefresh( render );
}

/** Номер шага для подписей (`aria-label`, строка текущего шага); в квадрате рейки его нет — там глиф типа. У виртуального шага («Трансляция»/«Запись») номера нет. */
function stepNumber( core, i ) {
	if ( '1' === core.panels[ i ].dataset.virtual ) { return 0; }
	return i + 1 - core.panels.slice( 0, i ).filter( ( p ) => '1' === p.dataset.virtual ).length;
}

function stepHtml( panel, i, isCurrent, num ) {
	const type   = panel.dataset.stepType;
	const work   = panel.dataset.workType;
	const done   = [ 'completed', 'failed' ].includes( panel.dataset.status );
	const locked = 'locked' === panel.dataset.gate;
	const cls    = [ 'rs-step', isCurrent ? 'cur' : '', done ? 'done' : '', locked ? 'lk' : '' ].filter( Boolean ).join( ' ' );
	const label  = `${ num ? 'Шаг ' + num : 'Занятие' }: ${ typeMeta( type, work ).label }${ panel.dataset.title ? ` — ${ panel.dataset.title }` : '' }`;

	return `<button type="button" class="${ cls }" data-step-type="${ esc( type ) }"${ work ? ` data-work-type="${ esc( work ) }"` : '' } data-goto="${ i }"` +
		` aria-label="${ esc( label ) }" data-tooltip-placement="anchor" data-tooltip="${ esc( label + ( locked ? ' · Откроется после решения предыдущего задания' : '' ) ) }"${ isCurrent ? ' aria-current="step"' : '' }>` +
		`<span class="rs-n">${ typeIco( type, 'currentColor', 20, work ) }</span>` +
		( done ? `<span class="rs-tick">${ ICO.check( 10 ) }</span>` : '' ) +
		( locked && ! isCurrent ? `<span class="rs-lock">${ ICO.lock( 10 ) }</span>` : '' ) +
		'</button>';
}

/**
 * Текущий квадрат — в видимой части рейки (прокрутка самой рейки, не страницы:
 * scrollIntoView дёрнул бы и окно). Рейка — position: relative, поэтому
 * offsetTop/offsetLeft квадрата считаются от неё.
 */
function keepVisible( rail, el ) {
	if ( ! el ) { return; }
	if ( rail.scrollHeight > rail.clientHeight ) {
		const top = el.offsetTop;
		if ( top < rail.scrollTop || top + el.offsetHeight > rail.scrollTop + rail.clientHeight ) {
			rail.scrollTop = top - ( ( rail.clientHeight - el.offsetHeight ) / 2 );
		}
	}
	if ( rail.scrollWidth > rail.clientWidth ) {
		const left = el.offsetLeft;
		if ( left < rail.scrollLeft || left + el.offsetWidth > rail.scrollLeft + rail.clientWidth ) {
			rail.scrollLeft = left - ( ( rail.clientWidth - el.offsetWidth ) / 2 );
		}
	}
}
