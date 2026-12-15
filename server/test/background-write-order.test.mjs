import assert from 'node:assert/strict';
import { mkdtemp, rm } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { setTimeout as sleep } from 'node:timers/promises';
import test from 'node:test';
import { createSessionServer } from '../src/server.mjs';
import { readOrderSnapshot } from '../src/template-order.mjs';

const schema = { type: 'object', additionalProperties: true };

async function fixture(t, pageCount) {
	const directory = await mkdtemp(join(tmpdir(), 'uai-background-write-'));
	const edits = [];
	const readbacks = [];
	const reviews = new Map();
	const entered = Promise.withResolvers();
	const release = Promise.withResolvers();
	const progress = {
		name: 'uai-save-progress', annotations: { readOnlyHint: false }, inputSchema: schema,
		allocate: async () => ({ number: 1, user: 'Sophos' }),
		invoke: async () => {},
		clearReport: async () => true,
		review: {
			create: async (id, task, phase, reviewText) => {
				const row = { status: 'pending', approvalUrl: 'https://wiki.example/' + id, expiresAt: Math.floor(Date.now() / 1000) + 60,
					phase, reviewText };
				reviews.set(id, row);
				return row;
			},
			status: async id => reviews.get(id),
		},
	};
	const tool = (name, readOnlyHint, invoke) => ({ name, annotations: { readOnlyHint }, inputSchema: schema, invoke });
	const definitions = [progress,
		tool('get-page', true, async ({ title }) => ({ title })),
		tool('create-page', false, async ({ title, source }) => {
			const pageId = edits.length + 1;
			edits.push({ pageId, title, source });
			if (pageId === 1) {
				entered.resolve();
				await release.promise;
			}
			return { pageId, revisionId: 100 + pageId };
		}),
		tool('get-revision', true, async ({ revisionId }) => {
			readbacks.push(revisionId);
			const { pageId, source } = edits[revisionId - 101];
			return { pageId, revision: { revisionId, source } };
		}),
	];
	const server = createSessionServer({ wiki: 'wiki.example', orderDirectory: directory, allowPageWrites: true,
		verifyConnection: async () => true, reconnect: async () => ({ status: 'active', definitions }) });
	t.after(async () => {
		release.resolve();
		await server.close();
		await rm(directory, { recursive: true, force: true });
	});
	let nextId = 0;
	const pending = new Map();
	const transport = { async start() {}, async close() { this.onclose?.(); }, async send(message) {
		pending.get(message.id)?.(message);
		pending.delete(message.id);
	} };
	await server.connect(transport);
	const request = (method, params) => new Promise(resolve => {
		const id = ++nextId;
		pending.set(id, resolve);
		transport.onmessage({ jsonrpc: '2.0', id, method, params });
	});
	assert.ok((await request('initialize', { protocolVersion: '2025-03-26', capabilities: {},
		clientInfo: { name: 'test', version: '1' } })).result);
	transport.onmessage({ jsonrpc: '2.0', method: 'notifications/initialized' });
	const call = async (name, args) => {
		const reply = await request('tools/call', { name, arguments: args });
		assert.ok(reply.result, JSON.stringify(reply));
		return reply.result;
	};
	const { tools } = (await request('tools/list', {})).result;
	assert.equal(tools.find(t => t.name === 'uai-auftragsstatus').annotations.readOnlyHint, true);
	assert.equal(tools.find(t => t.name === 'uai-schreibauftrag-starten').annotations.readOnlyHint, false);
	const draft = (await call('auftrag', { entwurf: 'Testseiten anlegen.' })).structuredContent;
	const reference = { id: draft.id };
	const draftReview = reviews.get(draft.approvalUrl.split('/').at(-1));
	draftReview.status = 'approved';
	assert.equal((await call('uai-auftragsstatus', reference)).structuredContent.entscheidung, 'approved');
	assert.equal((await readOrderSnapshot(directory, draft.id)).status, 'ausstehend');
	assert.equal((await call('uai-call', { auftragsId: draft.id, tool: 'get-page', arguments: { title: 'Test' } })).isError, undefined);
	const proposal = (await call('auftrag', { ...reference, aenderungen: Array.from({ length: pageCount }, (_, index) => ({
		werkzeug: 'create-page', argumente: { title: 'Test ' + index, source: 'Inhalt ' + index, comment: 'Test' },
	})) })).structuredContent;
	const fields = reviews.get(proposal.approvalUrl.split('/').at(-1));
	const cancelLatest = () => transport.onmessage({ jsonrpc: '2.0', method: 'notifications/cancelled',
		params: { requestId: nextId, reason: 'Warteabfrage beendet' } });
	return { call, reference, start: { auftragsId: draft.id }, fields, reviews, edits, readbacks, entered, release, cancelLatest };
}

test('one approved start runs all writes and publishes a report while status remains readable', { timeout: 5000 }, async t => {
	const { call, reference, start, fields, reviews, edits, readbacks, entered, release, cancelLatest } = await fixture(t, 17);
	assert.equal((await call('uai-schreibauftrag-starten', start)).isError, true);
	assert.equal(edits.length, 0);
	fields.status = 'approved';
	assert.equal((await call('uai-auftragsstatus', reference)).structuredContent.naechsterSchritt.aktion, 'speichern');
	const launched = (await call('uai-schreibauftrag-starten', start)).structuredContent;
	assert.equal(launched.schreibauftrag.status, 'läuft');
	await entered.promise;
	const working = (await call('uai-auftragsstatus', reference)).structuredContent;
	assert.equal(working.naechsterSchritt.aktion, 'schreibauftrag_beobachten');
	assert.equal(working.schreibvorgänge.zuPrüfen, 1);
	assert.equal((await call('uai-schreibauftrag-starten', start)).structuredContent.schreibauftrag.status, 'läuft');
	const cancelledStatus = call('uai-auftragsstatus', { ...reference, waitSeconds: 25 });
	void cancelledStatus.catch(() => {});
	await sleep(20);
	cancelLatest();
	release.resolve();
	const finished = (await call('uai-auftragsstatus', { ...reference, waitSeconds: 2 })).structuredContent;
	assert.equal(finished.schreibauftrag.status, 'fertig');
	assert.equal(finished.schreibvorgänge.ausgeführt, 17);
	assert.equal(finished.schreibvorgänge.zuPrüfen, 0);
	assert.equal(readbacks.length, 17);
	assert.equal(edits.length, 17);
	assert.equal(reviews.size, 3);
	assert.match(reviews.get(finished.abschlussberichtUrl.split('/').at(-1)).reviewText, /Rücklesen bestätigt/u);
	assert.equal((await call('uai-schreibauftrag-starten', start)).structuredContent.schreibauftrag.status, 'fertig');
	assert.equal(edits.length, 17);
});

test('stopping in the Wiki lets the current write finish and prevents the next write', { timeout: 5000 }, async t => {
	const { call, reference, start, fields, edits, readbacks, entered, release } = await fixture(t, 2);
	fields.status = 'approved';
	assert.equal((await call('uai-schreibauftrag-starten', start)).structuredContent.schreibauftrag.status, 'läuft');
	await entered.promise;
	fields.status = 'stopped';
	release.resolve();
	const stopped = (await call('uai-auftragsstatus', { ...reference, waitSeconds: 2 })).structuredContent;
	assert.equal(stopped.schreibauftrag.status, 'unterbrochen');
	assert.equal(stopped.status, 'gestoppt');
	assert.equal(edits.length, 1);
	assert.equal(readbacks.length, 1);
	assert.equal(stopped.abschlussberichtUrl, undefined);
});
