import { test } from 'node:test';
import assert from 'node:assert/strict';
import { checkOrderLimits, maxOrderPages, maxOrderWrites, prepareChanges } from '../src/order-changes.mjs';

const moves = n => Array.from({ length: n }, (_, i) => ({
	werkzeug: 'move-pages', argumente: { moves: [{ from: `Kategorie:•Test${i}`, to: `Einordnung:Test${i}`, leaveRedirect: true }], reason: 'Prüfung' }
}));
const read = async (tool, { title }) => {
	assert.equal(tool, 'get-page');
	if (title.startsWith('Einordnung:')) throw Object.assign(new Error('missing'), { status: 404 });
	return { title };
};
const validate = async (tool, args) => { assert.equal(tool, 'move-pages'); return args; };

test('500 moves count as 1,000 affected titles and 500 writes', async () => {
	const plans = await prepareChanges(read, validate, moves(500));
	assert.equal(maxOrderPages, 1000);
	assert.deepEqual(checkOrderLimits([], plans), { pages: 1000, writes: 500 });
	assert.deepEqual(checkOrderLimits(plans.slice(0, 250), plans.slice(250)), { pages: 1000, writes: 500 });
});
test('501 moves exceed the affected-title limit even though the write limit is not reached', async () => {
	const plans = await prepareChanges(read, validate, moves(501));
	assert.throws(() => checkOrderLimits([], plans), /höchstens 1\.000 unterschiedliche Seiten/);
});
test('1,000 write operations remain allowed, 1,001 do not', () => {
	assert.equal(maxOrderWrites, 1000);
	const plan = { pageTitles: ['Test'], writeCount: 1 };
	assert.deepEqual(checkOrderLimits([], Array(1000).fill(plan)), { pages: 1, writes: 1000 });
	assert.throws(() => checkOrderLimits([], Array(1001).fill(plan)), /höchstens 1\.000 Schreibvorgänge/);
});
