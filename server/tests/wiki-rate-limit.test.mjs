import { test } from 'node:test';
import assert from 'node:assert/strict';
import { createUaiClient } from '../src/client.mjs';
import { managementHandlers } from '../src/wiki-management.mjs';
import { wikiTools } from '../src/wiki-tools.mjs';
import { invokeTool } from '../src/server.mjs';
import { bannerText } from '../src/auftrag.mjs';
import { batchStopReason, rateLimitNotice } from '../src/wiki-rate-limit.mjs';

const authenticated = async () => ({ assert: 'user', assertuser: 'Fixture', token: 'fixture' });

// Model the exact 91st-operation limit without network or wiki writes.
test('move-pages preserves ratelimited and stops at operation 91 without retry', async () => {
	let count = 0;
	const client = createUaiClient({ action: async req => {
		if (req.action === 'query') return { query: { pages: [{ missing: true }] } };
		if (++count === 91) return { error: { code: 'ratelimited', info: 'Fixture' } };
		return { move: { from: req.from, to: req.to, redirectcreated: false } };
	} });
	const handler = managementHandlers({ action: client.coreAction, authenticated });
	const moves = Array.from({ length: 100 }, (_, i) => ({ from: `Kategorie:•Test${i}`, to: `Einordnung:Test${i}`, leaveRedirect: false }));
	for (let i = 0; i < 75; i += 25) {
		const batch = await handler.move({ moves: moves.slice(i, i + 25), reason: 'Fixture' });
		assert.equal(batch.stopped, false);
		assert.equal(batch.results.filter(r => r.status === 'moved').length, 25);
	}
	const batch = await handler.move({ moves: moves.slice(75), reason: 'Fixture' });
	assert.equal(count, 91);
	assert.equal(batch.stopped, true);
	assert.deepEqual(batch.results.map(r => r.status), [...Array(15).fill('moved'), 'refused', ...Array(9).fill('not-attempted')]);
	assert.deepEqual(batch.results[15], { from: moves[90].from, to: moves[90].to, status: 'refused', code: 'ratelimited' });
	const message = batchStopReason('move-pages', batch);
	assert.match(message, /ratelimited/);
	assert.match(message, /\$wgRateLimits in LocalSettings\.php/);
	assert.match(message, /move und edit/);
	assert.match(message, /kein automatischer Wiederholungsversuch/);
	assert.ok(Buffer.byteLength('UAI-Halt bei move-pages: ' + message + ' Melde den betroffenen Arbeitsschritt und kläre die Fortsetzung mit dem Betreuer.') <= 477);
});

test('ratelimited overrides HTTP 400 page refusal and does not continue a batch', async () => {
	let count = 0;
	const handler = managementHandlers({ authenticated, action: async req => {
		if (req.action === 'query') return { query: { pages: [{ missing: true }] } };
		count++;
		throw Object.assign(new Error('Fixture'), { status: 400, code: 'ratelimited' });
	} });
	const batch = await handler.move({ moves: [{ from: 'A', to: 'B' }, { from: 'C', to: 'D' }], reason: 'Fixture' });
	assert.equal(count, 1);
	assert.equal(batch.stopped, true);
	assert.equal(batch.results[0].code, 'ratelimited');
	assert.equal(batch.results[1].status, 'not-attempted');
});

test('delete-pages preserves an explicit rate limit and does not start the next deletion', async () => {
	let count = 0;
	const tools = wikiTools(async req => {
		if (req.meta === 'userinfo') return { query: { userinfo: { id: 7, name: 'Fixture' } } };
		if (req.meta === 'tokens') return { query: { tokens: { csrftoken: 'fixture' } } };
		if (req.action === 'delete') { count++; throw Object.assign(new Error('Fixture'), { code: 'ratelimited' }); }
		return { query: { pages: [{ pageid: req.titles === 'A' ? 1 : 2, title: req.titles }] } };
	}, { allowPageWrites: true, actorId: 7 });
	const batch = await tools.find(t => t.name === 'delete-pages').invoke({ titles: ['A', 'B'], reason: 'Fixture' });
	assert.equal(count, 1);
	assert.equal(batch.stopped, true);
	assert.equal(batch.results[0].code, 'ratelimited');
	assert.equal(batch.results[1].status, 'not-attempted');
	assert.match(batchStopReason('delete-pages', batch), /\$wgRateLimits/);
});

test('single writes return a technical halt with useful guidance, also with a page-specific HTTP status', async () => {
	for (const name of ['create-page', 'update-page', 'sws-update-subject', 'sws-update-schema']) {
		const tool = { name, provider: 'fixture', invoke: async () => { throw Object.assign(new Error('Fixture'), { code: 'ratelimited', status: 409 }); } };
		const result = await invokeTool(tool, {}, { titel: 'Fixture', schritt: name });
		assert.equal(result.isError, true);
		assert.equal(result.structuredContent.taskStopped, true);
		assert.equal(result.structuredContent.seitenabbruch, undefined);
		assert.match(result.content[0].text, /ratelimited/);
		assert.match(bannerText(result.content[0].text), /\$wgRateLimits/);
		assert.match(result.content[0].text, /kein automatischer Wiederholungsversuch/);
	}
});

test('other technical errors are not mislabeled as MediaWiki rate limits', () => {
	assert.doesNotMatch(batchStopReason('move-pages', { results: [{ status: 'refused', code: 'badtoken' }] }), /ratelimited/);
	assert.doesNotMatch(batchStopReason('move-pages', { results: [{ status: 'unconfirmed' }] }), /ratelimited/);
	assert.doesNotMatch(rateLimitNotice('delete-pages'), /move und edit/);
});
