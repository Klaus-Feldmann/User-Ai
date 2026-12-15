import assert from 'node:assert/strict';
import { mkdtemp, rm } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { test } from 'node:test';

import { createSessionServer, orderStatus } from '../src/server.mjs';

test('An approved order survives a new MCP session at both approval boundaries', { timeout: 5000 }, async t => {
	const orderDirectory = await mkdtemp(join(tmpdir(), 'uai-order-continuation-'));
	t.after(() => rm(orderDirectory, { recursive: true, force: true }));
	const notices = [];
	const reviews = new Map();
	const reads = [];
	const writes = [];
	const progress = {
		allocate: async () => ({ number: 1, user: 'Sophos' }),
		invoke: async args => { notices.push(args); },
		review: {
			create: async (id, _name, phase) => {
				const review = { phase, status: 'pending', approvalUrl: '/review/' + id, expiresAt: 1 };
				reviews.set(id, review);
				return review;
			},
			status: async id => reviews.get(id),
			stop: async id => { reviews.get(id).status = 'stopped'; },
		},
	};
	const definition = (name, tool, readOnlyHint, inputSchema = { type: 'object', properties: {} }) => ({
		name, description: name, provider: 'test', ...tool, inputSchema, annotations: { readOnlyHint },
	});
	const definitions = [
		definition('uai-save-progress', progress, false),
		definition('get-agent-context', { invoke: async () => { reads.push(true); return {}; } }, true),
		definition('get-page', { invoke: async ({ title }) => ({ title }) }, true),
		definition('get-revision', { invoke: async ({ revisionId }) => ({
			pageId: 1, revision: { revisionId, source: writes[0].source },
		}) }, true),
		definition('create-page', { invoke: async args => { writes.push(args); return { pageId: 1, revisionId: 10 }; } }, false, {
			type: 'object', properties: { title: { type: 'string' }, source: { type: 'string' }, comment: { type: 'string' } },
		}),
	];

	async function session() {
		const server = createSessionServer({
			wiki: 'wiki.test', orderDirectory, allowPageWrites: true,
			verifyConnection: async () => true,
			reconnect: async () => ({ status: 'active', definitions }),
		});
		const requests = new Map();
		const transport = {
			start: async () => {},
			send: async message => requests.get(message.id)?.(message),
			close: async () => {},
		};
		await server.connect(transport);
		t.after(() => server.close());
		let serial = 0;
		const rpc = async (method, params) => {
			const id = ++serial;
			const response = await new Promise(resolve => {
				requests.set(id, resolve);
				transport.onmessage({ jsonrpc: '2.0', id, method, params });
			});
			requests.delete(id);
			assert.equal(response.error, undefined);
			return response.result;
		};
		await rpc('initialize', {
			protocolVersion: '2025-11-25', capabilities: {}, clientInfo: { name: 'test', version: '1' },
		});
		transport.onmessage({ jsonrpc: '2.0', method: 'notifications/initialized' });
		return (name, args) => rpc('tools/call', { name, arguments: args });
	}

	const initial = await session();
	const draft = await initial('auftrag', { entwurf: 'Eine Testseite erstellen.' });
	assert.ok(draft.structuredContent, JSON.stringify(draft));
	const { id } = draft.structuredContent;
	assert.equal(draft.structuredContent.phase, 'draft');
	assert.equal(notices.at(-1).status, 'draft');
	assert.equal(notices.at(-1).reporttoken, draft.structuredContent.approvalUrl.split('/').at(-1));
	[...reviews.values()].at(-1).status = 'approved';

	const research = await session();
	const approved = (await research('auftrag', { id, waitSeconds: 1 })).structuredContent;
	assert.equal(approved.freigegebenePhase, 'draft');
	assert.equal(approved.naechsterSchritt.aktion, 'recherche_beginnen');
	assert.equal(approved.arbeitsphaseBegonnen, false);
	assert.equal(reads.length, 0);
	assert.equal(notices.at(-1).status, 'approved');
	assert.ok((await research('uai-save-progress', { task: 'Test', status: 'running', summary: 'Früh.' })).isError);

	await research('uai-call', { tool: 'get-agent-context' });
	assert.equal(reads.length, 1);
	assert.equal(notices.at(-1).status, 'approved');
	await research('uai-call', { tool: 'get-agent-context', auftragsId: id });
	assert.equal(reads.length, 2);
	assert.equal(notices.at(-1).status, 'running');
	const fortsetzung = { cursor: 'test-cursor', titel: ['Test'], vorbereitet: [{ title: 'Test', source: 'Text' }] };
	const checkpoint = await research('uai-save-progress', { task: 'Test', status: 'running', summary: 'Eine Seite geprüft.', fortsetzung });
	assert.equal(checkpoint.isError, undefined);
	assert.equal(notices.at(-1).fortsetzung, undefined);

	const review = await session();
	const resumed = (await review('auftrag', { id })).structuredContent;
	assert.equal(resumed.naechsterSchritt.aktion, 'recherche_fortsetzen');
	assert.equal(resumed.naechsterSchritt.zwischenstand.daten, undefined);
	assert.deepEqual(resumed.naechsterSchritt.zwischenstand.listen,
		[{ name: 'titel', anzahl: 1 }, { name: 'vorbereitet', anzahl: 1 }]);
	assert.equal((await review('uai-arbeitsstand', { auftragsId: id, feld: 'cursor' })).structuredContent.wert, 'test-cursor');
	assert.deepEqual((await review('uai-arbeitsstand', { auftragsId: id, feld: 'titel' })).structuredContent.eintraege, ['Test']);
	const packet = { task: 'Test', status: 'running', summary: 'Liste ergänzt.',
		paket: { liste: 'titel', offset: 1, eintraege: ['Zweite Seite', 'Dritte Seite'] } };
	assert.equal((await review('uai-save-progress', packet)).isError, undefined);
	assert.equal((await review('uai-save-progress', packet)).isError, undefined);
	const page = (await review('uai-arbeitsstand', { auftragsId: id, feld: 'titel', offset: 1, limit: 1 })).structuredContent;
	assert.deepEqual(page, { liste: 'titel', anzahl: 3, offset: 1, eintraege: ['Zweite Seite'], naechsterOffset: 2 });

	const args = { title: 'Test', source: 'Text', comment: 'Test' };
	const writeReview = await review('auftrag', { id, aenderungen: [{ werkzeug: 'create-page', argumente: args }] });
	assert.ok(writeReview.structuredContent, JSON.stringify(writeReview));
	assert.equal(writeReview.structuredContent.phase, 'fields');
	assert.equal(notices.at(-1).reporttoken, writeReview.structuredContent.approvalUrl.split('/').at(-1));
	[...reviews.values()].at(-1).status = 'approved';

	const save = await session();
	const approvedWrite = (await save('auftrag', { id })).structuredContent;
	assert.equal(approvedWrite.freigegebenePhase, 'fields');
	assert.equal(approvedWrite.naechsterSchritt.aktion, 'speichern');
	assert.equal(approvedWrite.naechsterSchritt.argumente, undefined);
	assert.equal(approvedWrite.arbeitsphaseBegonnen, false);
	assert.equal(writes.length, 0);
	const updated = await save('uai-schreibpaket', { auftragsId: id, limit: 1 });
	assert.equal(updated.isError, undefined, JSON.stringify(updated));
	assert.equal(updated.structuredContent.schreibvorgänge.ausgeführt, 1);
	assert.equal(writes.length, 1);
	assert.equal((await save('auftrag', { id })).structuredContent.naechsterSchritt.aktion, 'ergebnis_pruefen');
	assert.ok((await save('create-page', { ...args, auftragsId: id })).isError);
	const stopped = (await save('auftrag', { id, aktion: 'anhalten' })).structuredContent;
	assert.equal(stopped.status, 'gestoppt');
	assert.equal(stopped.naechsterSchritt, undefined);
	assert.equal((await save('auftrag', { id })).structuredContent.naechsterSchritt, undefined);
});

test('An unconfirmed write is surfaced for checking and is never offered for repetition', () => {
	const order = orderStatus({
		status: 'freigegeben', paketfreigabeId: 'legacy',
		aenderungsfreigabe: [
			{ werkzeug: 'create-page', argumente: { title: 'Ungewiss' }, ausfuehrung: 'begonnen' },
			{ werkzeug: 'create-page', argumente: { title: 'Danach' } },
		],
	});
	assert.equal(order.freigegebenePhase, 'fields');
	assert.equal(order.naechsterSchritt.aktion, 'schreibstand_pruefen');
	assert.equal(order.schreibvorgänge.zuPrüfen, 1);
});
