import assert from 'node:assert/strict';
import { test } from 'node:test';
import { FakeElement, installFakeDocument } from './helpers/fake-dom.mjs';
import { restoreWorkAnswer } from '../../src/js/player/work-retry.js';

installFakeDocument();
const { initTaskWidget } = await import( '../../src/js/frontend/components/task-widget.js' );
function mount( data, options = {} ) {
	const card = new FakeElement();
	card.dataset.taskId = '10';
	const container = new FakeElement();
	container.className = 'fs-task-widget';
	container.dataset.widget = JSON.stringify( data );
	card.appendChild( container );
	return { card, container, api: initTaskWidget( card, { freshSurvey: true, ...options } ) };
}
const choice = { type: 'choice', multiple: true, options: [ { id: 'a', text: 'A' }, { id: 'b', text: 'B' }, { id: 'c', text: 'C' } ] };
test( 'все checkbox после неверной сдачи сброшены и доступны для нового выбора', () => {
	const first = mount( choice );
	first.api.setAnswer( ['a', 'b', 'c'] );
	first.api.applyVerdict( false );
	first.api.revealResult( ['a', 'b'] );
	assert.equal( first.container.querySelectorAll('input:checked').length, 3 );
	const second = mount( choice );
	const previous = restoreWorkAnswer( { survey: true, submitted: JSON.parse( first.api.collectAnswer() ) } );
	if ( previous !== undefined ) second.api.setAnswer( previous );
	assert.equal( second.api.hasAnswer(), false );
	assert.equal( second.container.byClass('no').length, 0 );
	assert.equal( second.container.byClass('dis').length, 0 );
	assert.equal( second.container.byClass('tail').length, 0 );
	const inputs = second.container.querySelectorAll('input');
	inputs.forEach( input => assert.equal( input.disabled, false ) );
	inputs[0].checked = true;
	second.container.byClass('opt-list')[0].emit('change');
	assert.deepEqual( JSON.parse(second.api.collectAnswer()), ['a'] );
	assert.equal(second.container.byClass('sel').length, 1);
	inputs[0].checked = false;
	inputs[1].checked = true;
	second.container.byClass('opt-list')[0].emit('change');
	assert.deepEqual( JSON.parse(second.api.collectAnswer()), ['b'] );
	assert.equal(second.container.byClass('sel').length, 1);
} );

test( 'одиночный выбор начинается пустым, засчитанный ответ восстанавливается и блокируется', () => {
	const data = { ...choice, multiple: false };
	const fresh = mount( data );
	assert.equal(fresh.api.hasAnswer(), false);
	const locked = mount( data, { freshSurvey: false } );
	locked.api.setAnswer( restoreWorkAnswer( { survey: true, locked: true, submitted: ['a'] } ) );
	locked.api.lock();
	assert.deepEqual(JSON.parse(locked.api.collectAnswer()), ['a']);
	assert.ok(locked.container.querySelectorAll('input').every( input => input.disabled ));
} );

test( 'сортировка перемешивается, не показывает готовый эталон и сохраняет выбранный порядок', () => {
	const data = { type: 'ordering', items: [{ id: 2, text:'B' }, { id: 0, text:'A' }, { id: 1, text:'A' }] };
	const first = mount( data, { random: () => 0 } );
	const displayed = first.container.byClass('fs-widget-ordering-item').map( li => li.dataset.text );
	assert.notDeepEqual(displayed, ['A','A','B']);
	assert.equal(first.api.hasAnswer(), false);
	assert.deepEqual(JSON.parse(first.api.collectAnswer()), []);
	const second = mount( data, { surveyLayout: first.api.surveyLayout, random: () => .99 } );
	assert.deepEqual(second.api.surveyLayout, first.api.surveyLayout);
	second.api.setAnswer(['A','B','A']);
	assert.equal(second.api.hasAnswer(), true);
	assert.deepEqual(JSON.parse(second.api.collectAnswer()), ['A','B','A']);
	const fresh = mount(data, { random: () => .99 });
	assert.equal(fresh.api.hasAnswer(), false);
	assert.deepEqual(JSON.parse(fresh.api.collectAnswer()), []);
} );

test( 'сопоставление перемешивает только правую часть и сохраняет повторяющиеся варианты', () => {
	const data = { type: 'matching', lefts: [{text:'1'}, {text:'2'}, {text:'3'}], rights: ['a','a','b'] };
	const first = mount(data, { random: () => 0 });
	assert.deepEqual(first.api.surveyLayout, ['a','b','a']);
	assert.deepEqual(first.container.byClass('fs-widget-matching-left').map( el => el.textContent ), ['1','2','3']);
	const selects = first.container.querySelectorAll('select');
	assert.ok(selects.every(select => select.value === ''));
	assert.deepEqual(selects[0].options.map(option => option.value), ['', 'a','b','a']);
	first.api.setAnswer([{left:'1', right:'a'}, {left:'2', right:'a'}]);
	assert.ok(selects[2].options.filter(option => option.value === 'a').every(option => option.disabled));
	selects[0].value = 'b';
	selects[0].emit('change');
	assert.ok(selects[2].options.some(option => option.value === 'a' && !option.disabled));
	const second = mount(data, { surveyLayout: first.api.surveyLayout });
	assert.equal(second.api.hasAnswer(), false);
	assert.deepEqual(second.api.surveyLayout, first.api.surveyLayout);
} );

test( 'в заполненном сопоставлении можно сбросить любую пару и поменять ответы местами', () => {
	const data = { type: 'matching', lefts: [{text:'1'}, {text:'2'}], rights: ['a','b'] };
	const { container, api } = mount(data, { freshSurvey: false });
	const [first, second] = container.querySelectorAll('select');
	api.setAnswer([{left:'1', right:'a'}, {left:'2', right:'b'}]);

	const reset = first.options.find(option => option.value === '');
	assert.equal(reset.disabled, false);
	assert.equal(reset.textContent, '— сбросить выбор —');
	assert.ok(first.options.find(option => option.value === 'b').disabled);

	let changes = 0;
	api.onChange(() => changes++);
	first.value = reset.value;
	first.emit('change');
	assert.equal(reset.textContent, '— выбрать —');
	assert.equal(second.options.find(option => option.value === 'a').disabled, false);
	second.value = 'a';
	second.emit('change');
	assert.equal(first.options.find(option => option.value === 'b').disabled, false);
	first.value = 'b';
	first.emit('change');
	assert.deepEqual(JSON.parse(api.collectAnswer()), [{left:'1', right:'b'}, {left:'2', right:'a'}]);

	first.value = '';
	first.emit('change');
	second.value = '';
	second.emit('change');
	assert.equal(api.hasAnswer(), false);
	assert.equal(changes, 5);
	assert.ok([first, second].every(select => select.options.every(option => !option.disabled && !option.hidden)));

	api.setAnswer([{left:'1', right:'b'}, {left:'2', right:'a'}]);
	api.lock();
	assert.ok([first, second].every(select => select.disabled));
} );

test( 'текст, пропуски и плитки пересоздаются пустыми', () => {
	const configs = [
		[{ type:'text_answer' }, 'старый ответ'],
		[{ type:'fill', segments:[{type:'gap',index:0}] }, {0:'a'}],
		[{ type:'fill', answer_mode:'tiles', segments:[{type:'gap',index:0}], tiles:['a','b'] }, {0:'a'}],
		[{ type:'drag_fill', segments:[{type:'slot',index:0}], tiles:['a','b'] }, {0:'a'}],
	];
	configs.forEach(([data, answer]) => {
		const first = mount(data);
		first.api.setAnswer(answer);
		assert.equal(first.api.hasAnswer(), true);
		const fresh = mount(data);
		assert.equal(fresh.api.hasAnswer(), false);
	});
} );
