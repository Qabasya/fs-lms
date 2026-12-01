import assert from 'node:assert/strict';
import { test } from 'node:test';

import { hasUnsolved, retryAvailable, workEntryMode } from '../../src/js/player/work-retry.js';

const v = ( verdict ) => ( { verdict } );

test( 'нерешённое — неверный ответ или ответа нет; верное и ждущее ручной проверки — нет', () => {
	assert.equal( hasUnsolved( { 1: v( 'correct' ), 2: v( 'correct' ) }, [ '1', '2' ] ), false );
	assert.equal( hasUnsolved( { 1: v( 'correct' ), 2: v( 'incorrect' ) }, [ '1', '2' ] ), true );
	assert.equal( hasUnsolved( { 1: v( 'correct' ), 2: v( 'pending' ) }, [ '1', '2' ] ), false );
	assert.equal( hasUnsolved( { 1: v( 'correct' ) }, [ '1', '2' ] ), true, 'задание без вердикта — ответа не дано' );
} );

test( 'незавершённая работа на следующем уроке сразу открывается для решения', () => {
	const taskIds = Array.from( { length: 9 }, ( _, index ) => String( index + 1 ) );
	const submission = { verdicts: Object.fromEntries( taskIds.slice( 0, 4 ).map( ( id ) => [ id, v( 'correct' ) ] ) ) };
	const state = { resume: true, submission, left: 1, allLocked: false, taskIds };

	assert.equal( workEntryMode( state ), 'resume' );
	assert.equal( workEntryMode( { ...state, resume: false } ), 'results' );
	assert.equal( workEntryMode( { ...state, left: 0 } ), 'results' );
	assert.equal( workEntryMode( { ...state, allLocked: true } ), 'results' );
	assert.equal( workEntryMode( { ...state, submission: { verdicts: Object.fromEntries( taskIds.map( ( id ) => [ id, v( 'correct' ) ] ) ) } } ), 'results' );
	assert.equal( workEntryMode( { ...state, submission: null } ), 'solve' );
} );

test( 'кнопка «Исправить и сдать заново» есть, пока есть что исправлять, остались попытки', () => {
	const base = { left: Infinity, allLocked: false, pastDue: false, verdicts: { 1: v( 'incorrect' ) }, taskIds: [ '1' ] };

	assert.equal( retryAvailable( base ), true );
	assert.equal( retryAvailable( { ...base, left: 2 } ), true );
} );

test( 'кнопки нет: всё решено верно, попытки закончились, ответы на проверке, всё уже засчитано', () => {
	const base = { left: 3, allLocked: false, pastDue: false, verdicts: { 1: v( 'incorrect' ) }, taskIds: [ '1' ] };

	assert.equal( retryAvailable( { ...base, verdicts: { 1: v( 'correct' ) } } ), false );
	assert.equal( retryAvailable( { ...base, left: 0 } ), false );
	assert.equal( retryAvailable( { ...base, verdicts: { 1: v( 'pending' ) } } ), false );
	assert.equal( retryAvailable( { ...base, allLocked: true } ), false );
} );

 test( 'истёкший дедлайн не блокирует исправление, но лимит попыток и зачёт сохраняются', () => {
    const base = { left: 2, allLocked: false, pastDue: true, verdicts: { 1: v('incorrect') }, taskIds: ['1'] };
    assert.equal(retryAvailable(base), true);
    assert.equal(retryAvailable({...base, left: 0}), false);
    assert.equal(retryAvailable({...base, allLocked: true}), false);
    assert.equal(retryAvailable({...base, verdicts: {1: v('pending')}}), false);
    assert.equal(retryAvailable({...base, verdicts: {1: v('correct')}}), false);
} );
