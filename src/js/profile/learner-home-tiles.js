/**
 * Каталог и раскладка плиток ученика/родителя.
 * У ученика по умолчанию ДЗ, рейтинг и ближайший экзамен (без него — «Осталось выполнить»).
 * Родителю остаются дедлайны выбранного ребёнка.
 * Явный выбор layout.tiles сохраняет набор и порядок пользователя; null использует defaults.
 * Серия без пропусков и последний результат остаются дополнительными плитками пилота.
 */

import { pluralRu } from '../common/plural.js';

/** Не больше плиток в ряду главной. */
export const MAX_TILES = 6;
const NBSP = '\u00A0';

/** Склеивает последнее слово с предыдущим неразрывным пробелом: «Информатика ЕГЭ» при нехватке места переносится целиком. */
function glueLastWord( text ) {
    return String( text ).replace( /\s+(\S+)$/, `${ NBSP }$1` );
}

/** «32 дня» / «1 день» / «5 дней» дальше недели, «22 ч» в последние 7 суток. */
export function examCountdownValue( item ) {
    return item.urgent ? `${ item.hours } ч` : `${ item.days } ${ pluralRu( item.days, 'день', 'дня', 'дней' ) }`;
}

/**
 * Все плитки, которые у пользователя есть чем наполнить (в каноническом порядке), с id: `deadlines`, `exam:{предмет}`,
 * `streak`, `to_fix`, `last_result`, `ranking:{предмет}`. Родителю «До экзамена» недоступно.
 *
 * @param {{deadlines: Array, attendance: {percent: number|null}, exam_countdown?: Array, highlights?: object|null}} d Ответ кабинета
 * @param {{parent: boolean}} who
 * @returns {Array<{id: string, label: string, value: string, tone: string, ico: string, href?: string, urgent?: boolean, note?: string}>}
 */
export function tileCatalog( d, { parent } ) {
    const last = ( d.deadlines || [] ).filter( ( x ) => x.player_url )
        .reduce( ( best, x ) => ( !best || String( x.due_at ) > String( best.due_at ) ? x : best ), null );
    const tiles = parent ? [ { id: 'deadlines', label: 'Дедлайнов', value: String( d.deadlines.length ), tone: 'warning', ico: 'alert', href: last?.player_url } ] : [];

    if ( !parent ) {
        const hw = d.homework || {};
        const status = hw.status || 'empty';
        const total = Number(hw.total) || 0;
        const completed = Math.min(total, Math.max(0, Number(hw.completed) || 0));
        const progressLabel = status === 'active' && total > 0 ? `Выполнено: ${completed}/${total}` : '';
        const messages = {
            empty: 'Домашнее задание пока не задано', completed: 'Выполнено!',
            pending: 'Домашнее задание на проверке', exhausted: 'Попытки закончились',
        };
        tiles.unshift( {
            id: 'homework', label: 'Домашнее задание', value: status === 'active' ? hw.topic : messages[ status ],
            tone: status === 'completed' ? 'success' : 'info', ico: status === 'completed' ? 'check' : 'book',
            href: status === 'active' ? hw.player_url : '',
            note: progressLabel,
            progress: status === 'completed' ? { value: 100, label: 'Выполнено!', complete: true }
                : progressLabel
                    ? { value: 100 * completed / total, label: progressLabel }
                    : null,
        } );
    }

    ( parent ? [] : ( d.exam_countdown || [] ) ).forEach( ( item ) => tiles.push( {
        id: `exam:${ item.subject_key }`,
        label: `До экзамена · ${ glueLastWord( item.subject ) }`,
        value: examCountdownValue( item ),
        tone: item.urgent ? 'danger' : 'info',
        ico: 'cal',
        urgent: item.urgent,
    } ) );


    const h = d.highlights;
    if ( h ) {
        tiles.push( { id: 'streak', label: 'Серия без пропусков', value: String( h.streak ), tone: 'success', ico: 'check', note: 'занятий подряд' } );

    }
    if ( !parent || h ) {
        const remaining = Number((parent ? d.to_fix : d.remaining_work_tasks) ?? d.to_fix ?? h?.to_fix ?? 0);
        const done = remaining === 0;
        tiles.push( { id: 'to_fix', label: parent ? 'Осталось исправить' : 'Осталось выполнить', value: done ? 'Все задания выполнены' : String(remaining), tone: done ? 'success' : 'warning', ico: done ? 'check' : 'alert', note: done ? '' : parent ? 'заданий в сданных работах' : 'заданий в ДЗ и практике' } );
    }
    if ( h && h.last_result ) {
        tiles.push( { id: 'last_result', label: 'Последний результат', value: h.last_result.value, tone: 'violet', ico: 'check', note: h.last_result.note } );
    }

    ( d.rankings || [] ).forEach( item => tiles.push( {
        id: `ranking:${ item.subject_key }`, label: `Рейтинг · ${ glueLastWord( item.subject ) }`,
        value: item.rank == null ? 'Место не определено' : `${ item.rank } место`, tone: 'warning', ico: 'star',
        href: parent ? '' : `?screen=student-ranking&student-ranking_s=${ encodeURIComponent( item.subject_key ) }`,
        note: `${ item.score } ${ pluralRu( item.score, 'балл', 'балла', 'баллов' ) }${ item.score_unknown ? ' (неполный результат)' : '' } · ${ item.period }`,
    } ) );

    return tiles;
}

/**
 * Родителю остаётся прежний набор. Ученику — ДЗ, рейтинг и экзамен либо исправления.
 */
export function defaultTileIds( d, who ) {
    if ( who.parent ) return [ 'deadlines' ];
    const subjects = d.home_subjects || [];
    const exams = [ ...new Set( subjects.filter( s => s.exam ).map( s => s.key ) ) ];
    const catalog = tileCatalog( d, who );
    const available = new Set( catalog.map( t => t.id ) );
    const countdown = exams.map( key => `exam:${ key }` ).find( id => available.has( id ) );
    const ranking = subjects.map( s => `ranking:${ s.key }` ).find( id => available.has( id ) )
        || catalog.find( tile => tile.id.startsWith( 'ranking:' ) )?.id;
    return [ 'homework', ranking, countdown || 'to_fix' ].filter( id => id && available.has( id ) );
}

/**
 * Плитки главной в порядке показа. `layout.tiles` — выбор пользователя (недоступные сейчас плитки пропускаются);
 * `null`/нет раскладки — набор по умолчанию; пустой список — плиток нет.
 *
 * @param {object} d
 * @param {{parent: boolean}} who
 * @param {{tiles?: string[]|null}|null} [layout]
 */
export function pinnedHomeworkTiles(ids) {
    return ['homework', ...ids.filter(id => id !== 'homework' && id !== 'deadlines')].slice(0, MAX_TILES);
}

export function homeTileModels( d, who, layout = null ) {
    const catalog = tileCatalog( d, who );
    const chosen  = Array.isArray( layout?.tiles ) ? layout.tiles : defaultTileIds( d, who );

    return (who.parent ? chosen : pinnedHomeworkTiles(chosen)).map( ( id ) => catalog.find( ( t ) => t.id === id ) ).filter( Boolean ).slice( 0, MAX_TILES );
}

/** Плитки, которые можно добавить в «+»: доступные и ещё не стоящие в наборе. */
export function addableTiles( d, who, selectedIds ) {
    return tileCatalog( d, who ).filter( ( t ) => !selectedIds.includes( t.id ) );
}

/** Добавляет плитку в конец набора: без повторов и не больше {@link MAX_TILES}. */
export function addTile( ids, id ) {
    return ids.includes( id ) || ids.length >= MAX_TILES ? [ ...ids ] : [ ...ids, id ];
}

export function removeTile( ids, id ) {
    return ids.filter( ( x ) => x !== id );
}

/**
 * Перенос элемента списка на место другого (перетаскивание в режиме «Кастомизация»): остальные сдвигаются.
 * Работает и для секций, и для плиток. Неизвестные id список не меняют.
 */
export function moveSection( list, fromId, toId ) {
    const from = list.indexOf( fromId );
    const to   = list.indexOf( toId );
    if ( from < 0 || to < 0 || from === to ) { return [ ...list ]; }

    const next = [ ...list ];
    next.splice( to, 0, next.splice( from, 1 )[ 0 ] );

    return next;
}

/** Сдвиг элемента на одно место (стрелки «выше / ниже» на телефоне); на краях и для неизвестного id список не меняется. */
export function shiftItem( list, id, delta ) {
    const from = list.indexOf( id );
    const to   = from + delta;
    if ( from < 0 || to < 0 || to >= list.length ) { return [ ...list ]; }

    const next = [ ...list ];
    next.splice( to, 0, next.splice( from, 1 )[ 0 ] );

    return next;
}

/** Замена на свободную плитку без изменения позиции и количества. */
export function replaceTile( ids, oldId, newId ) {
    return !ids.includes( oldId ) || ids.includes( newId ) ? [ ...ids ] : ids.map( id => id === oldId ? newId : id );
}
