import assert from 'node:assert/strict';
import test from 'node:test';
import { bindHybridAnswers } from '../../src/js/assessment/hybrid-answers.js';

function element( extra = {} ) {
    const listeners = {};
    const classes = new Set();
    return {
        textContent: '',
        classList: { toggle: ( name, enabled ) => enabled ? classes.add( name ) : classes.delete( name ), contains: ( name ) => classes.has( name ) },
        addEventListener: ( name, fn ) => { listeners[ name ] = fn; },
        fire: ( name ) => listeners[ name ]?.(),
        ...extra,
    };
}

function task( id, initial = '' ) {
    const input = element( { value: initial, readOnly: initial !== '', focus() {} } );
    const status = element();
    const chip = element();
    const card = { dataset: { taskId: id }, querySelector: ( selector ) => ( { '.fs-attempt-answer': input, '.fs-save-status': status, '[data-hybrid-chip]': chip } )[ selector ] };
    const button = element( { closest: () => card } );
    return { input, button, chip, status };
}

test( 'hybrid answers lock only after confirmed save, restore and update progress', async () => {
    const first = task( '1' );
    const second = task( '2', '0' );
    const calls = [];
    const progress = [];
    const state = bindHybridAnswers( { querySelectorAll: () => [ first.button, second.button ] }, async ( id, value ) => { calls.push( [ id, value ] ); return true; }, ( ...args ) => progress.push( args ) );
    assert.deepEqual( progress.at( -1 ), [ 1, 2 ] );
    assert.equal( second.button.textContent, 'Изменить ответ' );
    first.input.value = 'ABCD';
    first.input.fire( 'input' );
    assert.equal( state.canSubmit(), false );
    assert.equal( calls.length, 0 );
    await first.button.fire( 'click' );
    assert.deepEqual( calls, [ [ '1', 'ABCD' ] ] );
    assert.equal( first.input.readOnly, true );
    assert.equal( first.button.classList.contains( 'b-pri' ), false );
    assert.deepEqual( progress.at( -1 ), [ 2, 2 ] );
    await first.button.fire( 'click' );
    assert.equal( first.input.readOnly, false );
    first.input.value = '';
    first.input.fire( 'input' );
    await first.button.fire( 'click' );
    assert.deepEqual( calls.at( -1 ), [ '1', '' ] );
    assert.deepEqual( progress.at( -1 ), [ 1, 2 ] );
    assert.equal( state.canSubmit(), true );
} );

test( 'failed or in-flight save does not count or allow submission', async () => {
    const first = task( '1' );
    let resolve;
    let count = 0;
    const state = bindHybridAnswers( { querySelectorAll: () => [ first.button ] }, () => new Promise( ( done ) => { resolve = done; } ), ( saved ) => { count = saved; } );
    first.input.value = '5';
    first.input.fire( 'input' );
    const pending = first.button.fire( 'click' );
    assert.equal( first.input.readOnly, true );
    assert.equal( first.button.textContent, 'Сохранить ответ' );
    assert.equal( first.status.textContent, '' );
    assert.equal( state.canSubmit(), false );
    resolve( false );
    await pending;
    assert.equal( count, 0 );
    assert.equal( first.input.readOnly, false );
    assert.equal( first.button.disabled, false );
    assert.equal( state.canSubmit(), false );
} );
