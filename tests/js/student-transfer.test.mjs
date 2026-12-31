import assert from 'node:assert/strict';
import test from 'node:test';

test( 'transfer form restricts target choices and submits the selected enrollment', async () => {
    const listeners = {};
    const personName = {};
    const message = {};
    const confirm = {};
    const source = {
        focus() {},
        replaceChildren( ...options ) { this.value = String( options[0].value ); },
        addEventListener( event, fn ) { listeners[event] = fn; },
    };
    const target = { options: [
        { value: '' },
        { value: '1', dataset: { subject: 'prog' } },
        { value: '2', dataset: { subject: 'prog' } },
        { value: '3', dataset: { subject: 'math' } },
        { value: '4', dataset: { subject: 'prog', shared: '1' } },
        { value: '5', dataset: { subject: 'prog', shared: '1' } },
    ] };
    const form = {
        elements: { record_id: source, group_id: target },
        querySelector: () => confirm,
        addEventListener( event, fn ) { listeners[event] = fn; },
    };
    const dialog = {
        querySelector: selector => ( {
            form, '.js-student-name': personName, '[role="alert"]': message,
            '.js-cancel': { addEventListener() {} },
        } )[selector],
        addEventListener() {},
        showModal() { this.open = true; },
    };
    globalThis.window = { innerWidth: 1024 };
    globalThis.document = { getElementById: () => dialog, documentElement: { clientWidth: 1024, style: { setProperty() {} } } };
    globalThis.Option = class { constructor( text, value ) { this.value = value; } };
    globalThis.jQuery = el => ( {
        addClass( name ) { if ( el === dialog && name === 'active' ) dialog.open = true; },
        removeClass() {},
        on( event, selector, fn ) { if ( el === document && event === 'click' ) listeners[event] = fn; },
        prop() {},
    } );
    globalThis.fs_lms_vars = { nonces: { expulsion: 'nonce' }, ajax_actions: { transferStudent: 'transfer_student' } };
    let payload;
    globalThis.jQuery.post = async ( url, data ) => {
        payload = data;
        return { success: false, data: 'Запись уже закрыта' };
    };
    const { StudentTransferManager } = await import( '../../src/js/admin/managers/enrollment/student-transfer-manager.js' );
    StudentTransferManager.init();
    listeners.click.call( { closest: () => null, dataset: {
        person: '5', name: 'Ученик', records: JSON.stringify( [
            { id: 11, group: 1, subject: 'prog', name: 'ПРОГ-2' },
            { id: 12, group: 3, subject: 'math', name: 'МАТ-1' },
            { id: 13, group: 4, subject: 'prog', name: 'Общий курс', shared: true },
        ] ),
    } } );
    assert.equal( dialog.open, true );
    assert.deepEqual( target.options.slice( 1 ).map( o => o.disabled ), [ true, false, true, true, true ] );
    source.value = '13';
    listeners.change();
    assert.deepEqual( target.options.slice( 1 ).map( o => o.disabled ), [ true, true, true, true, false ] );
    source.value = '12';
    listeners.change();
    assert.equal( confirm.disabled, true );
    source.value = '11';
    listeners.change();
    target.value = '2';
    await listeners.submit( { preventDefault() {} } );
    assert.deepEqual( payload, { action: 'transfer_student', security: 'nonce', person_id: '5', record_id: '11', group_id: '2' } );
    assert.equal( message.textContent, 'Запись уже закрыта' );
} );
