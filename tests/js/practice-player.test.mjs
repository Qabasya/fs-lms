import assert from 'node:assert/strict';
import { test } from 'node:test';
import { FakeElement } from './helpers/fake-dom.mjs';
const vars = { ajax_url:'/ajax', actions:{preparePractice:'prepare',submitPracticeTask:'submit',savePracticeCode:'saveCode'}, nonces:{submitBatchWork:'nonce'} };
globalThis.window = { fs_lms_player_vars: vars, location:{search:''} };
const { practiceTaskState, previewPracticeProgress, storedPracticeAnswer, mountPractice } = await import('../../src/js/player/step-practice.js');

test('practice verdict locks accepted and pending tasks but permits incorrect and returned answers', () => {
    assert.equal(practiceTaskState({verdict:'correct',score:2}).label, 'Верно');
    assert.equal(practiceTaskState({verdict:'correct'}).locked, true);
    assert.equal(practiceTaskState({verdict:'incorrect'}).locked, false);
    assert.equal(practiceTaskState({verdict:'pending'}).label, 'На проверке');
    assert.equal(practiceTaskState({verdict:'pending'}).locked, true);
    assert.equal(practiceTaskState({verdict:'returned'}).locked, false);
    assert.equal(practiceTaskState({verdict:'incorrect', accepted:true, score:1}).label, 'Проверено');
});

test('pending answers unblock the next step but do not finish practice', () => {
    const verdicts = {1:{verdict:'correct',score:2,maxScore:2},2:{verdict:'pending',score:0,maxScore:3}};
    const pending = previewPracticeProgress(verdicts);
    assert.equal(pending.step_status, 'awaiting_review');
    assert.equal(pending.completed, 1);
    assert.equal(pending.remaining, 0);
    const finished = previewPracticeProgress({...verdicts,2:{verdict:'incorrect',accepted:true,score:1,maxScore:3}});
    assert.equal(finished.step_status, 'completed');
    assert.equal(finished.score, 3);
    assert.equal(finished.max_score, 5);
});

test('stored numeric text is restored verbatim; structured code is decoded', () => {
    for (const raw of ['42','001','true','null','"text"']) assert.equal(storedPracticeAnswer(raw), raw);
    assert.equal(storedPracticeAnswer('[1]',{type:'text_answer'}),'[1]');
    assert.deepEqual(storedPracticeAnswer('{"text":"42","code":"print(42)"}'), {text:'42',code:'print(42)'});
});


test('mounted practice submits one task, restores numeric text and updates progress without a finish button', async () => {
    class Element extends FakeElement {
        matches(selector) {
            const m = selector.match(/^(\.[\w-]+)?\[data-([\w-]+)\]$/);
            if (m) {
                const key = m[2].replace(/-([a-z])/g, (_,c) => c.toUpperCase());
                return (!m[1] || super.matches(m[1])) && this.dataset[key] !== undefined;
            }
            return super.matches(selector);
        }
    }
    const el = (tag, cls = '', dataset = {}) => {
        const node = new Element(tag);
        node.className = cls;
        Object.assign(node.dataset, dataset);
        return node;
    };
    globalThis.document = {createElement: tag => el(tag),getElementById: () => null};
    const storage = new Map();
    globalThis.localStorage = {getItem: key => storage.get(key),setItem: (key,v) => storage.set(key,v)};
    const panel = el('div');
    const root = el('div','',{workId:'20'});
    const progress = el('span','',{workProgTxt:''});
    const bar = el('span','',{workProgBar:''});
    bar.style.setProperty = () => {};
    root.appendChild(progress);
    root.appendChild(bar);
    root.appendChild(el('p','',{practiceStatus:''}));
    root.appendChild(el('button','',{practiceReload:''}));
    const card = el('div','a-task',{taskId:'41',auto:'1',maxScore:'2'});
    card.appendChild(el('div','fs-task-widget',{widget:JSON.stringify({type:'text_answer',with_code:true})}));
    const button = el('button','',{practiceSubmit:''});
    const badge = el('span','',{practiceBadge:''});
    const actions = el('div','practice-task-actions');
    actions.appendChild(button);
    const header = el('div','th');
    const points = el('span','',{taskPoints:''});
    header.appendChild(badge);
    header.appendChild(points);
    card.appendChild(header);
    card.appendChild(actions);
    card.appendChild(el('p','',{practiceNote:''}));
    root.appendChild(card);
    const requests = [];
    const snapshots = [
        {per_task:{41:{verdict:'unanswered',score:0,maxScore:2}},task_results:{},completed:0,pending:0,remaining:1,total:1,score:0,max_score:2,step_status:'available'},
        {per_task:{41:{verdict:'incorrect',score:0,maxScore:2}},task_results:{41:{answer:'{"text":"41","code":"print(41)"}'}},completed:0,pending:0,remaining:1,total:1,score:0,max_score:2,step_status:'available'},
        {per_task:{41:{verdict:'correct',score:2,maxScore:2}},task_results:{41:{answer:'{"text":"42","code":"print(41)"}',code_revision:'r1'}},completed:1,pending:0,remaining:0,total:1,score:2,max_score:2,step_status:'completed'},
        {answer:'{"text":"42","code":"print(42)"}',code_revision:'r2'},
    ];
    globalThis.fetch = async (_, {body}) => {
        requests.push(Object.fromEntries(body));
        return {text:async()=>JSON.stringify({success:true,data:snapshots.shift()})};
    };
    const unlocked = [];
    const core = {panels:[panel],groupLessonId:5,setStatus:(_,s)=>panel.dataset.status=s,unlockNext:i=>unlocked.push(i)};
    mountPractice(panel,root,core,{draft_owner:99},vars);
    const tick = () => new Promise(resolve => setImmediate(resolve));
    await tick();
    const input = card.querySelector('textarea');
    const answerRow = card.querySelector('.practice-answer-row');
    const note = card.querySelector('[data-practice-note]');
    assert.deepEqual(answerRow.children, [input, actions, note]);
    assert.deepEqual(card.querySelector('.fs-task-widget').children.slice(0,2), [answerRow, card.querySelector('.practice-code-heading')]);
    assert.equal(actions.children[0], button);
    input.value = '41';
    input.emit('input');
    const initialCode = card.querySelector('.fs-widget-code');
    initialCode.value = 'print(41)';
    initialCode.emit('input');
    assert.equal(card.querySelector('.practice-code-save').hidden,true);
    assert.equal(button.disabled,false);
    button.emit('click');
    await tick();
    assert.equal(badge.textContent,'Неверно');
    assert.equal(input.attributes['aria-invalid'],'true');
    assert.equal(card.querySelector('[data-practice-note]').classList.contains('is-error'),true);
    assert.deepEqual(header.children, [badge, points]);
    assert.equal(badge.hidden,false);
    assert.equal(button.disabled,false);
    assert.equal(input.disabled,false);
    input.value = '42';
    input.emit('input');
    assert.equal(input.attributes['aria-invalid'],undefined);
    assert.equal(card.querySelector('[data-practice-note]').classList.contains('is-error'),false);
    button.emit('click');
    await tick();
    assert.equal(badge.textContent,'Верно');
    assert.equal(input.attributes['aria-invalid'],undefined);
    assert.equal(card.querySelector('[data-practice-note]').classList.contains('is-success'),true);
    assert.equal(input.value,'42');
    assert.equal(input.disabled,true);
    assert.equal(button.hidden,false);
    assert.equal(button.disabled,true);
    assert.match(progress.textContent,/Выполнено: 1\/1/);
    assert.deepEqual(unlocked,[0]);
    assert.deepEqual(requests.map(r=>r.action),['prepare','submit','submit']);
    assert.deepEqual(JSON.parse(requests[1].answer), {text:'41',code:'print(41)'});
    assert.equal(requests[2].answer,'{"text":"42","code":"print(41)"}');
    assert.equal(requests[2].task_id,'41');
    assert.equal(requests[2].answers,undefined);
    const code = card.querySelector('.fs-widget-code');
    const save = card.querySelector('.practice-code-save');
    assert.equal(save.hidden,true);
    assert.equal(save.disabled,true);
    assert.equal(code.disabled,false);
    code.value = 'print(42)';
    code.emit('input');
    assert.equal(save.hidden,false);
    assert.equal(save.disabled,false);
    save.emit('click');
    await tick();
    assert.equal(save.hidden,true);
    assert.equal(save.disabled,true);
    assert.equal(input.disabled,true);
    assert.equal(code.disabled,false);
    assert.equal(code.value,'print(42)');
    assert.deepEqual(requests[3],{action:'saveCode',security:'nonce',group_lesson_id:'5',work_id:'20',task_id:'41',code:'"print(42)"',revision:'r1'});
    assert.match(progress.textContent,/Выполнено: 1\/1/);
    assert.deepEqual(unlocked,[0]);
    assert.equal(root.querySelector('[data-work-finish]'),null);
});

test('returned file can be replaced; submitted card displays server attachment and does not retain local file', async () => {
    class Element extends FakeElement {
        matches(selector) {
            const m = selector.match(/^(\.[\w-]+)?\[data-([\w-]+)\]$/);
            if (m) {
                const key = m[2].replace(/-([a-z])/g, (_,c) => c.toUpperCase());
                return (!m[1] || super.matches(m[1])) && this.dataset[key] !== undefined;
            }
            return super.matches(selector);
        }
        append(...nodes) {
            for (const node of nodes) {
                if (typeof node === 'string') {
                    const text = new Element('span');
                    text.textContent = node;
                    this.appendChild(text);
                } else {
                    this.appendChild(node);
                }
            }
        }
    }
    const el = (tag, cls = '', dataset = {}) => {
        const node = new Element(tag);
        node.className = cls;
        Object.assign(node.dataset, dataset);
        return node;
    };
    globalThis.document = {createElement: tag => el(tag),getElementById: () => null};
    globalThis.localStorage = {getItem: () => null,setItem: () => {}};
    const panel = el('div');
    const root = el('div','',{workId:'20'});
    const bar = el('span','',{workProgBar:''});
    bar.style.setProperty = () => {};
    root.append(el('span','',{workProgTxt:''}), bar, el('p','',{practiceStatus:''}), el('button','',{practiceReload:''}));
    const card = el('div','a-task',{taskId:'41',auto:'0',maxScore:'3'});
    card.append(el('div','fs-task-widget',{widget:JSON.stringify({type:'file_only'})}));
    const button = el('button','',{practiceSubmit:''});
    const badge = el('span','',{practiceBadge:''});
    const header = el('div','th');
    header.append(badge,el('span','',{taskPoints:''}));
    card.append(header,button,el('p','',{practiceNote:''}));
    root.append(card);
    const old = {name:'old.pdf',url:'https://example.test/old.pdf',mime:'application/pdf'};
    const saved = {name:'replacement.pdf',url:'https://example.test/replacement.pdf',mime:'application/pdf'};
    const snapshots = [
        {per_task:{41:{verdict:'returned',score:0,maxScore:3}},task_results:{41:{answer:'',files:[old]}},completed:0,pending:0,remaining:1,total:1,score:0,max_score:3,step_status:'available'},
        {per_task:{41:{verdict:'pending',score:0,maxScore:3}},task_results:{41:{answer:'',files:[saved]}},completed:0,pending:1,remaining:0,total:1,score:0,max_score:3,step_status:'awaiting_review'},
    ];
    const requests = [];
    globalThis.fetch = async (_, {body}) => {
        requests.push(Object.fromEntries(body));
        return {text:async()=>JSON.stringify({success:true,data:snapshots.shift()})};
    };
    const core = {panels:[panel],groupLessonId:5,setStatus:(_,s)=>panel.dataset.status=s,unlockNext:()=>{}};
    mountPractice(panel,root,core,{draft_owner:99},vars);
    const tick = () => new Promise(resolve => setImmediate(resolve));
    await tick();
    assert.equal(card.querySelector('.fs-widget-file-link').href, old.url);
    assert.equal(button.disabled,false, 'existing file may be resent');
    const input = card.querySelector('input');
    const file = new File(['replacement'], 'replacement.pdf', {type:'application/pdf'});
    input.files = [file];
    input.emit('change');
    assert.match(card.querySelector('.fs-widget-file-link').href,/^blob:/);
    button.emit('click');
    await tick();
    assert.equal(requests[1].answer_file_41.name, 'replacement.pdf');
    assert.equal(requests[1].manual, '1');
    assert.equal(badge.textContent, 'На проверке');
    assert.equal(button.hidden,false);
    assert.equal(button.disabled,true);
    assert.equal(card.querySelector('.fs-widget-file-link').href,saved.url);
    assert.notEqual(card.querySelector('input'),input);
    assert.equal(card.querySelector('input').disabled,true);
    assert.equal(panel.dataset.status,'awaiting_review');
});
