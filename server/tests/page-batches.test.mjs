import { test } from 'node:test';
import assert from 'node:assert/strict';
import { fromJsonSchema } from '@modelcontextprotocol/server';
import { wikiPageWriteTools } from '../src/wiki-tools.mjs';
import { maxPageBatch, pageBatchPreparationSchema, overlappingMoves } from '../src/page-batches.mjs';
import { prepareChanges, checkOrderLimits, maxOrderWrites } from '../src/order-changes.mjs';
import { updateCheckpoint, checkpointPage } from '../src/order-checkpoint.mjs';
import { preparationIssues, orderStatus } from '../src/server.mjs';
import { PageIssue } from '../src/page-issues.mjs';

const tools = wikiPageWriteTools(undefined, undefined, undefined, true);
const schema = name => tools.find(t => t.name === name).inputSchema;
const titles = n => Array.from({ length: n }, (_, i) => 'Kategorie:•Test' + i);
const moves = n => titles(n).map((from, i) => ({ from, to: 'Einordnung:Test' + i, leaveRedirect: false }));
const args = (name, n) => name === 'move-pages' ? { moves: moves(n), reason: 'Prüfung' } : { titles: titles(n), reason: 'Prüfung' };
const read = async (tool, { title }) => {
	assert.equal(tool, 'get-page');
	return { title };
};
const validate = async (name, input, { prepareBatch } = {}) => {
	const base = schema(name);
	const actual = prepareBatch ? pageBatchPreparationSchema(name, base, input, maxOrderWrites) : base;
	const validated = await fromJsonSchema(actual)['~standard'].validate(input);
	if (validated.issues) throw new PageIssue('Ungültige Argumente für Schreibwerkzeug: ' + name);
	if (actual !== base && name === 'move-pages' && overlappingMoves(validated.value.moves))
		throw new PageIssue('Überlappende Verschiebungen.');
	return validated.value;
};

test('page management limits are 100, documented; file operations remain 25', async () => {
	assert.equal(maxPageBatch, 100);
	for (const [name, key] of [['delete-pages', 'titles'], ['move-pages', 'moves'], ['undelete-pages', 'titles']]) {
		assert.equal(schema(name).properties[key].maxItems, 100);
		assert.match(tools.find(t => t.name === name).description, /Maximum 100/);
		await validate(name, args(name, 100));
		await assert.rejects(validate(name, args(name, 101)), /Ungültige Argumente/);
	}
	for (const name of ['upload-files', 'download-files']) assert.equal(schema(name).properties.files.maxItems, 25);
});

test('auftrag 139 regression: ten 100-title delete proposals, all 1,000 counted', async () => {
	const list = titles(1000);
	const changes = Array.from({ length: 10 }, (_, i) => ({
		werkzeug: 'delete-pages', argumente: { titles: list.slice(i * 100, i * 100 + 100), reason: 'Test' },
	}));
	const plans = await prepareChanges(read, validate, changes);
	assert.equal(plans.length, 10);
	assert.deepEqual(checkOrderLimits([], plans), { pages: 1000, writes: 1000 });
	assert.deepEqual(plans.flatMap(p => p.argumente.titles), list);
});

test('oversized page proposals split in order before joint review without changing the writes', async () => {
	for (const [name, key] of [['delete-pages', 'titles'], ['move-pages', 'moves'], ['undelete-pages', 'titles']]) {
		const input = args(name, 201);
		const plans = await prepareChanges(read, validate, [{ werkzeug: name, argumente: input }]);
		assert.deepEqual(plans.map(p => p.writeCount), [100, 100, 1]);
		assert.deepEqual(plans.flatMap(p => p.argumente[key]), input[key]);
		assert.ok(plans.every(p => p.argumente.reason === input.reason));
		assert.deepEqual(checkOrderLimits([], plans), { pages: name === 'move-pages' ? 402 : 201, writes: 201 });
		for (const p of plans) await validate(name, p.argumente);
	}
	const plans = await prepareChanges(read, validate, [{ werkzeug: 'move-pages', argumente: args('move-pages', 501) }]);
	assert.throws(() => checkOrderLimits([], plans), /1\.000 unterschiedliche Seiten/);
});

test('oversized lists are fully validated before splitting: duplicates, malformed titles, overlap and 1001 rejected', async () => {
	const duplicate = args('delete-pages', 201);
	duplicate.titles[200] = duplicate.titles[0];
	const malformed = args('delete-pages', 201);
	malformed.titles[200] = 'a|b';
	const overlap = args('move-pages', 201);
	overlap.moves[200].to = overlap.moves[0].from;
	for (const [name, input] of [['delete-pages', duplicate], ['delete-pages', malformed], ['move-pages', overlap], ['delete-pages', args('delete-pages', 1001)]]) {
		const issues = [];
		const plans = await prepareChanges(async () => { throw new Error('Unexpected read'); }, validate,
			[{ werkzeug: name, argumente: input }], issue => issues.push(issue));
		assert.equal(plans.length, 0);
		assert.equal(issues.length, 1);
	}
});

test('checkpoint cursor and list append are atomic, idempotent and preserve other lists', () => {
	const packet = (offset, eintraege) => ({ liste: 'Treffer', offset, eintraege });
	const first = updateCheckpoint({ Anderes: ['x'] }, { nextCursor: 'a' }, packet(0, titles(50)));
	const next = updateCheckpoint(first, { nextCursor: 'b' }, packet(50, titles(100).slice(50)));
	assert.deepEqual(next.Treffer, titles(100));
	assert.deepEqual(next.Anderes, ['x']);
	assert.equal(next.nextCursor, 'b');
	assert.deepEqual(updateCheckpoint(next, { nextCursor: 'b' }, packet(50, titles(100).slice(50))), next);
	assert.throws(() => updateCheckpoint(next, { nextCursor: 'c' }, packet(101, ['y'])), /hinter dem Ende/);
	assert.throws(() => updateCheckpoint(next, { nextCursor: 'c' }, packet(50, ['y'])), /weicht/);
	assert.throws(() => updateCheckpoint(next, { Treffer: [] }, packet(0, ['y'])), /nicht gleichzeitig ersetzen/);
	assert.deepEqual(checkpointPage({ daten: next }, 'nextCursor', 0, 50), { feld: 'nextCursor', wert: 'b' });
	assert.deepEqual(updateCheckpoint(next, { reset: true }), { reset: true });
});

test('preparation rejection details visible on status; capped sample with total', () => {
	const issues = Array.from({ length: 12 }, (_, i) => ({ titel: 'Vorschlag ' + i,
		schritt: 'Vorbereitung · delete-pages', grund: 'Ungültige Argumente: titles' }));
	const record = { id: 'test', name: 'Test', status: 'freigegeben', abbrueche: [...issues, { titel: 'X', schritt: 'Löschung', grund: 'Y' }] };
	const details = preparationIssues(record);
	assert.equal(details.vorbereitungsabbrueche, 12);
	assert.deepEqual(details.vorbereitungsfehler, issues.slice(0, 10));
	assert.deepEqual(orderStatus(record).vorbereitungsfehler, issues.slice(0, 10));
});
