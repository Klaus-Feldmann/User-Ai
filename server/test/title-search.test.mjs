import assert from 'node:assert/strict';
import test from 'node:test';
import { wikiTools } from '../src/wiki-tools.mjs';

const page = {
	pageid: 42, title: 'Vorlage:ADB', fullurl: 'https://wiki.example/Vorlage:ADB',
};

function searchTool(action) {
	return wikiTools(action, { defaultSearchNamespaces: [0] }).find(tool => tool.name === 'search-page');
}

for (const includeSnippet of [false, true]) {
	test(`disabled title mode falls back with the same scope and cursor (snippets: ${includeSnippet})`, async () => {
		const prefix = includeSnippet ? 'sr' : 'gsr';
		const calls = [];
		const search = searchTool(async parameters => {
			if (parameters.pageids) return { query: { pages: [page] } };
			calls.push(parameters);
			if (parameters[prefix + 'what'] === 'title') {
				throw Object.assign(new Error('Title search disabled'), { code: 'search-title-disabled' });
			}
			return {
				query: includeSnippet ? { search: [{ ...page, snippet: '<span>ADB</span>' }] } : { pages: [page] },
				...(parameters[prefix + 'offset'] === undefined
					? { continue: { [prefix + 'offset']: 1, continue: '-||' } } : {}),
			};
		});
		const args = { query: 'ADB', mode: 'title', namespaces: [10], limit: 1, includeSnippet };
		const first = await search.invoke(args);
		const second = await search.invoke({ ...args, continueFrom: first.nextCursor });
		assert.equal(first.matches[0].title, page.title);
		assert.equal(first.matches[0].snippet, includeSnippet ? 'ADB' : undefined);
		assert.equal(second.nextCursor, null);
		assert.deepEqual(calls.map(call => call[prefix + 'what']), ['title', 'text', 'title', 'text']);
		assert.deepEqual(calls.map(call => call[prefix + 'search']), ['ADB', 'intitle:"ADB"', 'ADB', 'intitle:"ADB"']);
		assert.deepEqual(calls.map(call => call[prefix + 'namespace']), ['10', '10', '10', '10']);
		assert.deepEqual(calls.map(call => call[prefix + 'offset']), [undefined, undefined, 1, 1]);
	});
}

test('a supported title query and text search use their existing paths', async () => {
	const calls = [];
	const search = searchTool(async parameters => {
		calls.push(parameters);
		return { query: { pages: [] } };
	});
	await search.invoke({ query: 'ADB', mode: 'title' });
	await search.invoke({ query: 'ADB', mode: 'text' });
	assert.deepEqual(calls.map(call => [call.gsrwhat, call.gsrsearch]), [['title', 'ADB'], ['text', 'ADB']]);
});

test('unrelated search failures are propagated', async () => {
	const error = Object.assign(new Error('Unavailable'), { status: 503 });
	let calls = 0;
	const search = searchTool(async () => { calls++; throw error; });
	await assert.rejects(search.invoke({ query: 'ADB', mode: 'title' }), error);
	assert.equal(calls, 1);
});
