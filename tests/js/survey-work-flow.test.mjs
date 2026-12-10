import assert from 'node:assert/strict';
import { test } from 'node:test';
import { FakeElement } from './helpers/fake-dom.mjs';
import { surveyRoundKey } from '../../src/js/player/work-retry.js';

class Element extends FakeElement {
	matches( selector ) {
		const data = selector.match( /^(\.[\w-]+)?\[data-([\w-]+)\]$/ );
		if ( data ) {
			const key = data[2].replace( /-([a-z])/g, ( _, c ) => c.toUpperCase() );
			return ( ! data[1] || super.matches( data[1] ) ) && this.dataset[key] !== undefined;
		}
		return super.matches( selector );
	}
	querySelector( selector ) {
		const found = super.querySelector( selector );
		if ( found ) return found;
		// HTML is not parsed by the fake DOM; create only buttons the renderer actually emitted.
		if ( ['[data-work-retry]', '[data-m-go]', '[data-m-back]'].includes( selector )
			&& this.innerHTML.includes( selector.slice(1,-1) ) ) {
			const button = new Element('button');
			button.dataset[selector.slice(6,-1).replace(/-([a-z])/g, (_,c) => c.toUpperCase())] = '';
			this.appendChild(button);
			return button;
		}
		return null;
	}
	before( node ) {
		if (!this.parent) return;
		this.parent.children.splice(this.parent.children.indexOf(this),0,node);
		node.parent = this.parent;
	}
}
const el = ( tag = 'div', cls = '', data = {} ) => {
	const node = new Element(tag);
	node.className = cls;
	Object.assign(node.dataset, data);
	return node;
};
const storage = new Map();
globalThis.localStorage = {
	getItem: key => storage.get(key) ?? null,
	setItem: (key, value) => storage.set(key,value),
	removeItem: key => storage.delete(key),
};
globalThis.window = { fs_lms_player_vars: { ajax_url: '/ajax', actions: {submitBatchWork:'submit'}, nonces: {submitBatchWork:'nonce'} }, location: {href:'https://example.test/lesson',search:''} };
let app, panel;
const body = el('body');
globalThis.document = {
	body, createElement: tag => el(tag), getElementById: id => id === 'fsPlayerApp' ? app : null,
	querySelectorAll: selector => selector === '#fsStepRoot .pstep' ? [panel] : [],
	querySelector: () => null, addEventListener() {},
};
const { initCore } = await import('../../src/js/player/core.js');
const { initStepWork } = await import('../../src/js/player/step-work.js');

const data = { type: 'choice', multiple: true, options: [{id:'a',text:'A'}, {id:'b',text:'B'}, {id:'c',text:'C'}] };
const submission = {submitted_at:'2026-12-10 12:00:00', status:'graded', score:1,max_score:2, verdicts:{1:{verdict:'incorrect',score:0,maxScore:1},2:{verdict:'correct',score:1,maxScore:1}}};
const priorResults = {1:{answer:'["a","b","c"]',score:0,status:'submitted'},2:{answer:'["a"]',score:1,status:'submitted'}};

function mount( state, preview = false ) {
	app = el('div','',{groupLessonId:'10', preview:preview?'1':'0'});
	panel = el('div','pstep',{stepType:'work',workType:'survey',gate:'available'});
	const root = el('div','work-root',{workId:'20',state:JSON.stringify({draft_owner:30, attempts_used:0,max_attempts:3,...state})});
	panel.appendChild(root);
	const progress = el('div','',{workProgressRoot:''});
	const results = el('div','',{workResultsRoot:''});
	const finish = el('button','',{workFinish:''});
	const progressText = el('span','',{workProgTxt:''});
	root.appendChild(progress);
	root.appendChild(results);
	progress.appendChild(finish);
	progress.appendChild(progressText);
	const cards = ['1','2'].map(id => {
		const card = el('div','a-task',{taskId:id,auto:'1',maxScore:'1',title:'Task '+id});
		card.appendChild(el('span','',{taskChip:''}));
		card.appendChild(el('div','fs-task-widget',{widget:JSON.stringify(data)}));
		progress.appendChild(card);
		return card;
	});
	initCore();
	initStepWork();
	return { progress, results, finish, progressText, cards };
}

function choose(card, ids) {
	const inputs = card.querySelectorAll('input');
	inputs.forEach(input => { if(!input.disabled) input.checked=ids.includes(input.value); });
	card.querySelector('.opt-list').emit('change');
}
const selected = card => card.querySelectorAll('input:checked').map(input => input.value);
const confirm = async (fixture) => {
	fixture.finish.emit('click');
	body.querySelector('.cp-dim').querySelector('[data-m-go]').emit('click');
	await new Promise(resolve=>setImmediate(resolve));
};

test('same-window retry clears failed answers, preserves locked answer, keeps draft on failure and reload', async t => {
	t.mock.timers.enable({apis:['setTimeout']});
	const first = mount({});
	choose(first.cards[0], ['a','b','c']);
	choose(first.cards[1], ['a']);
	let sent;
	globalThis.fetch = async (_,options) => {
		sent = JSON.parse(options.body.get('answers'));
		return {text:async()=>JSON.stringify({success:true,data:{...submission,per_task:submission.verdicts,task_results:priorResults,attempts_used:1,max_attempts:3,locked_task_ids:[2]}})};
	};
	await confirm(first);
	assert.deepEqual(sent, {1:['a','b','c'],2:['a']});
	assert.equal(first.results.hidden,false);
	first.results.querySelector('[data-work-retry]').emit('click');
	assert.equal(first.progress.hidden,false);
	assert.deepEqual(selected(first.cards[0]),[]);
	assert.deepEqual(selected(first.cards[1]),['a']);
	assert.ok(first.cards[1].querySelectorAll('input').every(input=>input.disabled));
	assert.match(first.progressText.textContent,/1 из 2/);
	choose(first.cards[0], ['b']);
	globalThis.fetch = async () => ({text:async()=>JSON.stringify({success:false,data:{message:'error'}})});
	await confirm(first);
	assert.deepEqual(selected(first.cards[0]),['b']);
	assert.equal(first.progress.hidden,false);

	const storedKey = surveyRoundKey({owner:30,groupLessonId:10,workId:20,attemptsUsed:1,submittedAt:submission.submitted_at});
	assert.deepEqual(JSON.parse(storage.get(storedKey)).answers,{1:['b']});
	const resumed = mount({attempts_used:1,submission,task_results:priorResults,locked_task_ids:[2]});
	assert.equal(resumed.progress.hidden,false);
	assert.deepEqual(selected(resumed.cards[0]),['b']);
	assert.deepEqual(selected(resumed.cards[1]),['a']);
	choose(resumed.cards[0], ['a','b']);
	assert.deepEqual(selected(resumed.cards[0]),['a','b']);
	globalThis.fetch = async () => { throw new Error('Network unavailable'); };
	await confirm(resumed);
	assert.deepEqual(selected(resumed.cards[0]),['a','b']);
	globalThis.fetch = async (_,options) => {
		sent = JSON.parse(options.body.get('answers'));
		return {text:async()=>JSON.stringify({success:true,data:{...submission,submitted_at:'2026-12-10 12:01:00',score:2,per_task:{1:{verdict:'correct',score:1,maxScore:1},2:{verdict:'correct',score:1,maxScore:1}},task_results:{1:{answer:'["a","b"]',score:1,status:'submitted'},2:priorResults[2]},attempts_used:2,max_attempts:3,locked_task_ids:[1,2]}})};
	};
	await confirm(resumed);
	assert.deepEqual(sent, {1:['a','b'],2:['a']});
	assert.equal(resumed.results.hidden,false);
	assert.equal(resumed.results.querySelector('[data-work-retry]'),null);
	assert.equal(storage.has(storedKey),false);
});


test('teacher preview uses a clean in-memory round without writing localStorage', async () => {
	storage.clear();
	window.fs_lms_player_vars.actions.previewCheckWork = 'preview';
	window.fs_lms_player_vars.nonces.previewSolve = 'preview-nonce';
	const fixture = mount({},true);
	choose(fixture.cards[0], ['a','b','c']);
	globalThis.fetch = async (_,options) => {
		assert.equal(options.body.get('action'),'preview');
		return {text:async()=>JSON.stringify({success:true,data:{...submission,per_task:submission.verdicts,task_results:priorResults}})};
	};
	await confirm(fixture);
	fixture.results.querySelector('[data-work-retry]').emit('click');
	assert.deepEqual(selected(fixture.cards[0]),[]);
	assert.equal(storage.size,0);
});
