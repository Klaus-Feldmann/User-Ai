import test from 'node:test';
import assert from 'node:assert/strict';
import { verifyPageWrite } from '../src/order-changes.mjs';
import { verifySwsSet } from '../src/sws-wikitext.mjs';

const original = '== UAI-Rückleseprüfung ==\n{{#sws-set:Verwendungszweck=UAI-Rückleseprüfung 0.3.12|show|nolink}}';
const normalized = original;
const saved = { pageId: 12, revisionId: 50 };
const args = { title: 'Testseite sws-set', baseRevisionId: 49, source: original.replaceAll('\n', '\r\n') + '\t \r\n' };
function readRevision(source, pageId = 12, revisionId = 50) {
	return async (tool, input) => {
		assert.equal(tool, 'get-revision');
		assert.deepEqual(input, { revisionId: 50 });
		return { pageId, revision: { revisionId, source } };
	};
}

test('accepts MediaWiki newline and trailing whitespace normalization', async () => {
	assert.deepEqual(await verifyPageWrite(readRevision(normalized), saved, args), saved);
	assert.deepEqual(await verifyPageWrite(readRevision(args.source), saved, args), saved);
});

test('rejects revisions or text outside the saved edit and normal form', async () => {
	for (const read of [
		readRevision(normalized, 13), readRevision(normalized, 49),
		readRevision(normalized.replace('0.3.12', '0.3.13')),
		readRevision(' ' + normalized), readRevision(normalized.replace('==\n', '== \n')),
		readRevision(normalized + '\u00a0'),
	]) {
		await assert.rejects(verifyPageWrite(read, saved, args), /weicht ab/);
	}
});

test('can verify a no-change edit at the approved revision', async () => {
	const result = await verifyPageWrite(readRevision(normalized), { pageId: 12, noChange: true },
		{ ...args, baseRevisionId: 50 });
	assert.deepEqual(result, saved);
});

test('normalized page verification permits index verification of the confirmed revision', async () => {
	const { pageId, revisionId } = await verifyPageWrite(readRevision(normalized), saved, args);
	const check = { pairs: [{ name: 'Verwendungszweck', value: 'UAI-Rückleseprüfung 0.3.12' }] };
	const index = {
		indexStatus: 'current', revisionId,
		rows: [{ name: 'Verwendungszweck', value: 'UAI-Rückleseprüfung 0.3.12' }],
	};
	const result = await verifySwsSet(async (tool, input) => {
		assert.equal(tool, 'sws-read-classifications');
		assert.deepEqual(input, { pageId });
		return index;
	}, check, pageId, args.title, revisionId);
	assert.equal(result.status, 'bestaetigt');
});
