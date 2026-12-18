import { test } from 'node:test';
import assert from 'node:assert/strict';
import { spawn } from 'node:child_process';
import { createInterface } from 'node:readline';
import { fileURLToPath } from 'node:url';

// A real stdio MCP session with a simulated approval; never connects to a wiki.
test('short connection polls retain the same approval and expose the decision workflow', { timeout: 10000 }, async t => {
	const program = `
		import { serveStdio } from '@modelcontextprotocol/server/stdio';
		import { createSessionServer } from './src/server.mjs';
		let calls = 0;
		serveStdio(() => createSessionServer({
			wiki: 'test.wiki', allowPageWrites: true, verifyConnection: async () => true,
			reconnect: async ({ fresh, waitSeconds }) => {
				if (fresh || waitSeconds !== (calls ? 10 : 0)) throw new Error('Unexpected polling arguments');
				if (++calls >= 3) return { status: 'active', approval: 'new' };
				return { status: 'pending', approvalUrl: 'https://test.wiki/approval', code: 'aaaaaaaa' };
			}
		}));`;
	const child = spawn(process.execPath, ['--input-type=module', '--eval', program], {
		cwd: fileURLToPath(new URL('../', import.meta.url)), stdio: ['pipe', 'pipe', 'pipe']
	});
	t.after(() => child.kill());
	let stderr = '', serial = 0;
	child.stderr.on('data', chunk => { stderr += chunk; });
	const requests = new Map();
	createInterface({ input: child.stdout }).on('line', line => {
		const answer = JSON.parse(line);
		requests.get(answer.id)?.(answer);
		requests.delete(answer.id);
	});
	child.on('exit', code => {
		for (const resolve of requests.values()) resolve({ error: { message: `Child stopped (${code}): ${stderr}` } });
	});
	function send(message) { child.stdin.write(JSON.stringify({ jsonrpc: '2.0', ...message }) + '\n'); }
	function rpc(method, params = {}) {
		const id = ++serial;
		return new Promise(resolve => { requests.set(id, resolve); send({ id, method, params }); });
	}
	const init = await rpc('initialize', { protocolVersion: '2025-11-25', capabilities: {}, clientInfo: { name: 'approval-test', version: '1' } });
	assert.equal(init.result.serverInfo.version, '0.4.12');
	send({ method: 'notifications/initialized' });
	const { result: { tools } } = await rpc('tools/list');
	for (const [name, key] of [['delete-pages', 'titles'], ['move-pages', 'moves'], ['undelete-pages', 'titles']]) {
		const tool = tools.find(t => t.name === name);
		assert.equal(tool.inputSchema.properties[key].maxItems, 100);
		assert.match(tool.description, /Maximum 100/);
	}
	const connect = tools.find(t => t.name === 'uai-connect');
	assert.equal(connect.inputSchema.properties.waitSeconds.maximum, 25);
	assert.match(connect.description, /waitSeconds: 10/);
	assert.doesNotMatch(connect.description, /waitSeconds: 100/);
	for (const name of ['auftrag', 'uai-auftragsstatus']) {
		const description = tools.find(t => t.name === name).description;
		assert.match(description, /entscheidung=approved/);
		assert.match(description, /naechsterSchritt/);
		assert.match(description, /feldfreigabe-ausstehend/);
		assert.match(description, /entscheidung=pending/);
	}
	assert.match(tools.find(t => t.name === 'auftrag').description, /1\.000 verschiedene von Änderungen betroffene Seitentitel und 1\.000 Schreibvorgänge/);
	assert.match(tools.find(t => t.name === 'auftrag').description, /Quell- und Zieltitel/);
	const call = args => rpc('tools/call', { name: 'uai-connect', arguments: { locale: 'de-DE', ...args } });
	const invalid = await call({ waitSeconds: 26 });
	assert.ok(invalid.error || invalid.result.isError, JSON.stringify(invalid));
	const first = (await call({})).result;
	assert.equal(first.structuredContent.connected, false);
	assert.match(first.content[0].text, /waitSeconds: 10/);
	const second = (await call({ waitSeconds: 10 })).result;
	assert.equal(second.structuredContent.approvalUrl, first.structuredContent.approvalUrl);
	assert.equal(second.structuredContent.code, first.structuredContent.code);
	assert.equal(second.structuredContent.serverInstance, first.structuredContent.serverInstance);
	const third = (await call({ waitSeconds: 10 })).result;
	assert.equal(third.structuredContent.connected, true);
	assert.equal(third.structuredContent.serverVersion, '0.4.12');
});
