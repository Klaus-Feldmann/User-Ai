import assert from 'node:assert/strict';
import { mkdtemp, rm } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import test from 'node:test';
import { createSessionServer } from '../src/server.mjs';
import { verifySchemaWrite } from '../src/order-changes.mjs';
import { wikiTools } from '../src/wiki-tools.mjs';

const title = 'Schema:S12';
const original = { id: 'S12', propertyDefinitions: { FK1: { type: 'text' }, FK2: { type: 'text' } } };
const change = { title, baseRevisionId: 12, comment: 'Klassenzuordnung',
	propertyDefinitions: { FK1: { type: 'select', options: [{ id: 'o-test', label: 'Weiterleitung' }] } } };
const expected = { ...original, propertyDefinitions: { ...original.propertyDefinitions, ...change.propertyDefinitions } };

test('a schema field update requires approval and verifies the revision saved through MediaWiki', async t => {
	const directory = await mkdtemp(join(tmpdir(), 'uai-schema-order-'));
	t.after(() => rm(directory, { recursive: true, force: true }));
	const revisions = new Map([[12, { revid: 12, parentid: 11,
		slots: { main: { contentmodel: 'SWSSchema', content: JSON.stringify(original) } } }]]);
	const edits = [];
	const action = async args => {
		if (args.action === 'edit') {
			edits.push(args);
			assert.equal(args.pageid, 6);
			assert.equal(args.baserevid, 12);
			assert.equal(args.nocreate, 1);
			assert.equal(args.contentmodel, 'SWSSchema');
			assert.equal(args.assertuser, 'Sophos');
			assert.deepEqual(JSON.parse(args.text), expected);
			revisions.set(13, { revid: 13, parentid: 12,
				slots: { main: { contentmodel: 'SWSSchema', content: JSON.stringify(expected, null, 2) } } });
			return { edit: { result: 'Success', title, pageid: 6, newrevid: 13 } };
		}
		if (args.meta === 'userinfo') return { query: { userinfo: { id: 7, name: 'Sophos' } } };
		if (args.meta === 'tokens') return { query: { tokens: { csrftoken: 'valid' } } };
		const lastrevid = Math.max(...revisions.keys());
		return { query: { pages: [{ title, pageid: 6, lastrevid, contentmodel: 'SWSSchema',
			revisions: [revisions.get(args.revids ?? lastrevid)] }] } };
	};
	const reviews = new Map();
	let statusBarrier;
	const progress = {
		name: 'uai-save-progress', annotations: { readOnlyHint: false }, inputSchema: { type: 'object' },
		allocate: async () => ({ number: 1, user: 'Sophos' }),
		invoke: async () => {},
		clearReport: async () => true,
		review: {
			create: async (id, task, phase, reviewText) => {
				const result = { status: 'pending', approvalUrl: 'https://wiki.example/' + id,
					expiresAt: Math.floor(Date.now() / 1000) + 60, reviewText };
				reviews.set(id, result);
				return result;
			},
			status: async id => {
				if (statusBarrier) {
					const barrier = statusBarrier;
					statusBarrier = undefined;
					barrier.entered.resolve();
					await barrier.release.promise;
				}
				return reviews.get(id);
			},
		},
	};
	const server = createSessionServer({
		wiki: 'wiki.example', orderDirectory: directory, allowPageWrites: true, verifyConnection: async () => true,
		reconnect: async () => ({ status: 'active', definitions: [...wikiTools(action, { allowPageWrites: true, actorId: 7 }), progress] }),
	});
	const pending = new Map();
	const transport = {
		async start() {},
		async close() { this.onclose?.(); },
		async send(message) {
			pending.get(message.id)?.(message);
			pending.delete(message.id);
		},
	};
	await server.connect(transport);
	t.after(() => server.close());
	let id = 0;
	const request = (method, params) => new Promise(resolve => {
		const nextId = ++id;
		pending.set(nextId, resolve);
		transport.onmessage({ jsonrpc: '2.0', id: nextId, method, params });
	});
	assert.ok((await request('initialize', { protocolVersion: '2025-03-26', capabilities: {},
		clientInfo: { name: 'test', version: '1' } })).result);
	transport.onmessage({ jsonrpc: '2.0', method: 'notifications/initialized' });
	const call = async (name, args) => {
		const reply = await request('tools/call', { name, arguments: args });
		assert.ok(reply.result, JSON.stringify(reply));
		return reply.result;
	};

	const draft = (await call('auftrag', { entwurf: 'Schema:S12 ändern.' })).structuredContent;
	reviews.get(draft.approvalUrl.split('/').at(-1)).status = 'approved';
	const reference = { id: draft.id };
	await call('auftrag', reference);
	const proposal = (await call('auftrag', { ...reference, aenderungen: [
		{ werkzeug: 'sws-update-schema', argumente: change },
	] })).structuredContent;
	const review = reviews.get(proposal.approvalUrl.split('/').at(-1));
	assert.match(review.reviewText, /Ausgangsrevision.*12/u);
	assert.match(review.reviewText, /Weiterleitung/u);
	const writeOrder = { auftragsId: draft.id };
	assert.equal((await call('uai-schreibpaket', writeOrder)).isError, true);
	assert.equal(edits.length, 0);
	review.status = 'approved';
	await call('auftrag', reference);
	const barrier = { entered: Promise.withResolvers(), release: Promise.withResolvers() };
	statusBarrier = barrier;
	const cancelledId = id + 1;
	const cancelled = call('uai-schreibpaket', writeOrder);
	await barrier.entered.promise;
	transport.onmessage({ jsonrpc: '2.0', method: 'notifications/cancelled',
		params: { requestId: cancelledId, reason: 'Connection closed' } });
	barrier.release.resolve();
	// MCP may suppress the response for an already cancelled request. Wait for the account lock to be released.
	void cancelled.catch(() => {});
	let status;
	for (let attempt = 0; attempt < 30; attempt++) {
		status = await call('auftrag', reference);
		if (!status.isError) break;
		await new Promise(resolve => setTimeout(resolve, 10));
	}
	assert.equal(edits.length, 0);
	assert.equal(status.structuredContent?.naechsterSchritt?.aktion, 'speichern');
	const result = await call('uai-schreibpaket', writeOrder);
	assert.equal(result.structuredContent?.naechsterSchritt, 'ergebnis_pruefen', JSON.stringify(result));
	assert.equal(edits.length, 1);
	const report = (await call('auftrag', { ...reference, aktion: 'abschliessen', bericht: 'Bearbeitet.' })).structuredContent;
	assert.match(reviews.get(report.approvalUrl.split('/').at(-1)).reviewText, /Rücklesen bestätigt[\s\S]*Revision 13/u);
});

test('schema readback rejects unrelated field changes and a different parent revision', async () => {
	const plan = { schemaPageId: 6, argumente: change };
	const saved = { pageId: 6, revisionId: 13 };
	const base = { revisionId: 12, contentModel: 'SWSSchema', source: JSON.stringify(original) };
	const current = { revisionId: 13, parentId: 12, contentModel: 'SWSSchema', source: JSON.stringify(expected) };
	const reader = revision => async (_, { revisionId }) => ({ pageId: 6, revision: revisionId === 12 ? base : revision });
	await assert.rejects(verifySchemaWrite(reader({ ...current, parentId: 99 }), saved, plan), /Ausgangsrevision/u);
	const altered = { ...expected, propertyDefinitions: { ...expected.propertyDefinitions, FK2: { type: 'url' } } };
	await assert.rejects(verifySchemaWrite(reader({ ...current, source: JSON.stringify(altered) }), saved, plan), /weichen/u);
});
