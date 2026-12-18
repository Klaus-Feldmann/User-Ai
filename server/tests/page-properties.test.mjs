import { test } from 'node:test';
import assert from 'node:assert/strict';
import { wikiTools } from '../src/wiki-tools.mjs';

const page = { pageid: 97668, title: 'Einordnung:Test', lastrevid: 305336,
	fullurl: 'https://test.wiki/wiki/Einordnung:Test', actions: { read: true },
	pageprops: { 'sws-class-revision': '305336', 'sws-class-example': '["Sprachstufe","lat.-ahd."]',
		'sws-node-key-example': 'Sprachstufe', displaytitle: 'Test' } };
const fixture = response => {
	const requests = [];
	const tool = wikiTools(async args => { requests.push(args); return response; })
		.find(t => t.name === 'get-page-properties');
	return { requests, tool };
};

test('reads stored properties and revision via authenticated pageprops, without redirect or writing', async () => {
	const { requests, tool } = fixture({ query: { pages: [page] } });
	const result = await tool.invoke({ pageId: 97668, prefix: 'sws-' });
	assert.deepEqual(requests[0], { action: 'query', prop: 'info|pageprops', inprop: 'url',
		intestactions: 'read', intestactionsdetail: 'boolean', pageids: 97668 });
	assert.equal(result.revisionId, 305336);
	assert.equal(result.properties['sws-node-key-example'], 'Sprachstufe');
	assert.equal(result.properties['sws-class-example'], '["Sprachstufe","lat.-ahd."]');
	assert.equal(result.properties.displaytitle, undefined);
	assert.equal(tool.annotations.readOnlyHint, true);
});

test('sends exact requested names and filters unexpected properties', async () => {
	const { requests, tool } = fixture({ query: { pages: [page] } });
	const result = await tool.invoke({ title: page.title, propertyNames: ['sws-class-revision', 'missing'] });
	assert.equal(requests[0].ppprop, 'sws-class-revision|missing');
	assert.equal(requests[0].titles, page.title);
	assert.deepEqual(result.properties, { 'sws-class-revision': '305336' });
});

test('empty authorized properties and missing selector are distinguishable from refused reads', async () => {
	const { tool } = fixture({ query: { pages: [{ ...page, pageprops: undefined }] } });
	assert.deepEqual((await tool.invoke({ pageId: 97668 })).properties, {});
	for (const actions of [undefined, { read: false }]) {
		const denied = fixture({ query: { pages: [{ ...page, actions }] } });
		await assert.rejects(denied.tool.invoke({ pageId: 97668 }), { status: 403 });
	}
	const missing = fixture({ query: { pages: [{ missing: true }] } });
	await assert.rejects(missing.tool.invoke({ title: 'Missing' }), { status: 404 });
});

test('does not silently report truncated or unverifiable properties', async () => {
	const truncated = fixture({ query: { pages: [page] }, continue: { ppcontinue: '97668' } });
	await assert.rejects(truncated.tool.invoke({ pageId: 97668 }), { status: 502 });
	const noRevision = fixture({ query: { pages: [{ ...page, lastrevid: undefined }] } });
	await assert.rejects(noRevision.tool.invoke({ pageId: 97668 }), { status: 502 });
});
