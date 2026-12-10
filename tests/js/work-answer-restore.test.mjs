import assert from 'node:assert/strict';
import { test } from 'node:test';
import { restoreWorkAnswer, surveyRoundKey, readSurveyRound } from '../../src/js/player/work-retry.js';

test( 'код черновика сохраняется после верной проверки и обновления страницы', () => {
	assert.deepEqual( restoreWorkAnswer( { check: { status: 'correct', answer: '257' }, draft: { text: '257', code: 'print(257)' } } ), { text: '257', code: 'print(257)' } );
	assert.deepEqual( restoreWorkAnswer( { check: { status: 'correct', answer: { text: '257', code: 'старый код' } }, draft: { text: '257', code: 'новый код' } } ), { text: '257', code: 'новый код' } );
} );

test( 'другой ответ в черновике не подменяет проверенный', () => {
	assert.equal( restoreWorkAnswer( { check: { status: 'correct', answer: '257' }, draft: { text: '258', code: 'print(258)' } } ), '257' );
} );

test( 'для незасчитанных заданий остаётся черновик, иначе используется последняя сдача', () => {
	assert.equal( restoreWorkAnswer( { check: { status: 'wrong', answer: '1' }, draft: '2', submitted: '3' } ), '2' );
	assert.equal( restoreWorkAnswer( { submitted: '3' } ), '3' );
} );

test( 'зачтённый ответ из прошлой сдачи остаётся в поле даже при наличии черновика', () => {
	assert.equal( restoreWorkAnswer( { locked: true, submitted: '257', draft: '258', check: { status: 'correct', answer: '259' } } ), '257' );
} );


test( 'опрос не подставляет предыдущую сдачу или проверку, но сохраняет текущий черновик и зачёт', () => {
	const previous = { survey: true, submitted: [ '1', '2', '3' ], check: { status: 'correct', answer: [ '1' ] } };
	assert.equal( restoreWorkAnswer( previous ), undefined );
	assert.deepEqual( restoreWorkAnswer( { ...previous, draft: [ '2' ] } ), [ '2' ] );
	assert.deepEqual( restoreWorkAnswer( { ...previous, draft: [] } ), [] );
	assert.deepEqual( restoreWorkAnswer( { ...previous, locked: true, draft: [ '2' ] } ), previous.submitted );
} );

test( 'ключ черновика опроса изолирован по ученику, работе, уроку и номеру/дате сдачи', () => {
	const round = { owner: 10, groupLessonId: 20, workId: 30, attemptsUsed: 1, submittedAt: '2026-12-10 00:00:00' };
	const key = surveyRoundKey( round );
	for ( const [ field, value ] of Object.entries( { owner: 11, groupLessonId: 21, workId: 31, attemptsUsed: 2, submittedAt: '2026-12-10 00:01:00' } ) ) {
		assert.notEqual( surveyRoundKey( { ...round, [field]: value } ), key );
	}
	assert.equal( surveyRoundKey( { ...round } ), key );
	assert.deepEqual( readSurveyRound( { 1: [ 'old' ] } ), { active: false, answers: {}, layouts: {} } );
	assert.deepEqual( readSurveyRound( { active: true, answers: { 1: [] }, layouts: { 2: [ 1, 0 ] } } ), { active: true, answers: { 1: [] }, layouts: { 2: [ 1, 0 ] } } );
} );
