import assert from 'node:assert/strict';
import { mkdtemp, rm } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import test from 'node:test';
import { createSessionServer } from '../src/server.mjs';

async function session(t, orderDirectory, progress) {
	const pending = new Map();
	const transport = {
		async start() {},
		async close() { this.onclose?.(); },
		async send(message) {
			pending.get(message.id)?.(message);
		},
	};
	const server = createSessionServer({
		wiki: 'wiki.example', orderDirectory, verifyConnection: async () => true,
		reconnect: async () => ({ status: 'active', definitions: [progress] }),
	});
	await server.connect(transport);
	t.after(() => server.close());
	let id = 0;
	const request = (method, params) => new Promise(resolve => {
		const nextId = ++id;
		pending.set(nextId, message => {
			pending.delete(nextId);
			resolve(message);
		});
		transport.onmessage({ jsonrpc: '2.0', id: nextId, method, params });
	});
	const initialization = await request('initialize', {
		protocolVersion: '2025-03-26', capabilities: {}, clientInfo: { name: 'test', version: '1' },
	});
	assert.ok(initialization.result);
	transport.onmessage({ jsonrpc: '2.0', method: 'notifications/initialized' });
	return async args => {
		const reply = await request('tools/call', { name: 'auftrag', arguments: args });
		assert.equal(reply.result?.isError, undefined, JSON.stringify(reply));
		return reply.result?.structuredContent;
	};
}

test('independent chats share the current order through review, completion, and stopping', async t => {
	const directory = await mkdtemp(join(tmpdir(), 'uai-current-order-'));
	t.after(() => rm(directory, { recursive: true, force: true }));
	let allocations = 0;
	const reviews = new Map();
	const progressUpdates = [];
	const progress = {
		name: 'uai-save-progress', annotations: { readOnlyHint: false }, inputSchema: { type: 'object' },
		allocate: async () => ({ number: ++allocations, user: 'Sophos' }),
		invoke: async data => progressUpdates.push(data),
		clearReport: async () => true,
		review: {
			create: async (id, task, phase) => {
				const result = { status: 'pending', approvalUrl: 'https://wiki.example/' + id,
					expiresAt: phase === 'report' ? null : Math.floor(Date.now() / 1000) + 60 };
				reviews.set(id, result);
				return result;
			},
			status: async id => reviews.get(id),
			stop: async id => { reviews.get(id).status = 'stopped'; },
		},
	};
	const first = await session(t, directory, progress);
	const original = await first({ entwurf: 'Erster Auftrag.' });
	const second = await session(t, directory, progress);
	const rejected = await second({ entwurf: 'Anderer Auftrag.' });
	assert.equal(rejected.neuerAuftragAngelegt, false);
	assert.equal(rejected.id, original.id);
	assert.equal(rejected.approvalUrl, original.approvalUrl);
	assert.equal(allocations, 1);
	assert.equal(progressUpdates.length, 1);
	reviews.get(original.approvalUrl.split('/').at(-1)).status = 'approved';
	assert.equal((await second({})).status, 'freigegeben');
	const report = await second({ id: original.id, aktion: 'abschliessen', bericht: 'Abgearbeitet.' });
	assert.equal(report.phase, 'report');
	assert.equal((await first({ entwurf: 'Dritter Auftrag.' })).neuerAuftragAngelegt, false);
	reviews.get(report.approvalUrl.split('/').at(-1)).status = 'approved';
	assert.equal((await second({})).status, 'geprüft');
	const next = await first({ entwurf: 'Dritter Auftrag.' });
	assert.notEqual(next.id, original.id);
	assert.equal(allocations, 2);
	assert.equal((await second({ id: original.id, aktion: 'pruefen' })).abschlussberichtUrl, report.approvalUrl);
	assert.equal((await second({ id: next.id, aktion: 'anhalten' })).status, 'gestoppt');
	assert.equal((await first({ entwurf: 'Auftrag nach Halt.' })).phase, 'draft');
	assert.equal(allocations, 3);
});
