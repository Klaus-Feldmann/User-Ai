import { isDeepStrictEqual } from 'node:util';
import { swsSetCheckSchema, swsWikitextGuide } from './sws-wikitext.mjs';
import { fileInformation, managementHandlers, managementTools } from './wiki-management.mjs';
import { maxPageBatch } from './page-batches.mjs';
import { rateLimitCode } from './wiki-rate-limit.mjs';
import { mergeSchemaFields, readSchemaRevision, schemaContentModel, schemaUpdateTool } from './sws-schema-write.mjs';

const text = { type: 'string', minLength: 1 };
const id = { type: 'integer', minimum: 1 };
const limit = { type: 'integer', minimum: 1, maximum: 50 };
const cursor = { type: 'string', minLength: 1, maxLength: 4096 };
const namespace = { type: 'integer', minimum: 0 };
const redirects = { type: 'string', enum: ['all', 'redirects', 'nonredirects'] };
const pageBatchSize = limit.maximum;
const namespaces = { type: 'array', minItems: 1, maxItems: 30, items: { type: 'integer', minimum: 0 } };
const maintenanceReports = [
	'BrokenRedirects', 'DoubleRedirects', 'Wantedfiles', 'Wantedcategories', 'Wantedpages', 'Wantedtemplates',
	'GloballyWantedFiles', 'Shortpages', 'Longpages', 'Unwatchedpages', 'Uncategorizedpages',
	'Uncategorizedimages', 'Uncategorizedcategories', 'Uncategorizedtemplates', 'Deadendpages',
	'Withoutinterwiki', 'Ancientpages', 'Fewestrevisions', 'UnconnectedPages',
	'Unusedimages', 'Unusedcategories', 'Lonelypages', 'Unusedtemplates',
];
const usageModules = {
	transclusions: ['embeddedin', 'gei'],
	links: ['backlinks', 'gbl'],
	files: ['imageusage', 'giu'],
};

function tool(name, description, properties, required, invoke, { write = false, ...constraints } = {}) {
	return {
		name, description, invoke,
		inputSchema: { type: 'object', properties, required, additionalProperties: false, ...constraints },
		annotations: { readOnlyHint: !write, destructiveHint: write, idempotentHint: !write },
		provider: 'mediawiki',
	};
}

function wikiError(message, status) {
	return Object.assign(new Error(message), { status });
}

const continuationPrefix = 'mw:';

function validContinuation(block, parameter) {
	if (!block || typeof block !== 'object' || Object.keys(block).length !== 2 ||
		!Object.hasOwn(block, parameter) || typeof block.continue !== 'string' || !block.continue.includes('||')) {
		return false;
	}
	const value = block[parameter];
	if (['gsroffset', 'sroffset', 'qpoffset'].includes(parameter)) {
		return typeof value === 'number' ? Number.isSafeInteger(value) && value >= 0 :
			typeof value === 'string' && /^\d+$/.test(value);
	}
	return typeof value === 'string' && value.length > 0;
}

function continuationArgs(value, parameter) {
	if (value === undefined) return {};
	if (!value.startsWith(continuationPrefix)) {
		// Earlier versions returned only the module-specific portion.
		const block = { [parameter]: value, continue: parameter === 'rvcontinue' ? '-||' : parameter + '||' };
		if (!validContinuation(block, parameter)) throw wikiError('Invalid MediaWiki continuation cursor.', 400);
		return block;
	}
	try {
		const block = JSON.parse(Buffer.from(value.slice(continuationPrefix.length), 'base64url').toString('utf8'));
		if (validContinuation(block, parameter)) return block;
	} catch {
		// Malformed cursors must not alter any of the fixed MediaWiki request parameters.
	}
	throw wikiError('Invalid MediaWiki continuation cursor.', 400);
}

function nextCursor(response, parameter) {
	const block = response.continue;
	if (block === undefined) return null;
	if (!validContinuation(block, parameter)) throw wikiError('Unexpected MediaWiki continuation response.', 502);
	return continuationPrefix + Buffer.from(JSON.stringify(block), 'utf8').toString('base64url');
}

function pageFrom(response) {
	const page = response.query?.pages?.[0];
	if (!page || page.invalid || page.missing) throw wikiError('Wiki page not found.', 404);
	return page;
}

function revisionView(revision) {
	return {
		revisionId: revision.revid, parentId: revision.parentid, timestamp: revision.timestamp,
		user: revision.user, comment: revision.comment, contentModel: revision.slots?.main?.contentmodel,
		source: revision.slots?.main?.content,
	};
}

function pageView(page) {
	return { pageId: page.pageid, title: page.title, url: page.fullurl };
}

const revFields = 'ids|timestamp|user|comment|contentmodel|content';

export function wikiTools(action, { allowPageWrites = false, actorId, fileDirectory, fetchFile, checkPageEntities, defaultSearchNamespaces } = {}) {
	const availableFacts = ['categories', ...(checkPageEntities ? ['swsEntityPresence'] : [])];
	const factSelection = {
		type: 'array', minItems: 1, uniqueItems: true, items: { type: 'string', enum: availableFacts },
	};

	const resultOptions = {
		where: {
			type: 'array', minItems: 1, maxItems: availableFacts.length * 2,
			items: {
				type: 'object', required: ['fact', 'is'], additionalProperties: false,
				properties: { fact: factSelection.items, is: { type: 'string', enum: ['present', 'absent'] } },
			},
		},
		result: { type: 'string', enum: ['pages', 'count'] },
	};

	function requestedFacts(facts = [], where = []) {
		return [...new Set([...facts, ...where.map(({ fact }) => fact)])];
	}

	function pageResult(pages, { where = [], result }) {
		if (!where.length && result !== 'count') return { pages };
		const matches = [];
		const unverified = [];
		for (const page of pages) {
			const states = where.map(({ fact, is }) => {
				const value = page.facts?.[fact];
				if (value == null) return null;
				const present = Array.isArray(value) ? value.length > 0 : value;
				return present === (is === 'present');
			});
			if (states.includes(false)) continue;
			if (states.includes(null)) unverified.push(page);
			else matches.push(page);
		}
		return {
			scanned: pages.length, matchCount: matches.length, unverifiedCount: unverified.length,
			...(result === 'count' ? {} : { pages: matches, unverified }),
		};
	}

	async function pageCategories(pageIds) {
		const categories = new Map();
		let next;
		do {
			const response = await action({
				action: 'query', pageids: pageIds.join('|'), prop: 'categories', clprop: 'hidden', cllimit: 500,
				...continuationArgs(next, 'clcontinue'),
			});
			for (const page of response.query?.pages ?? []) {
				if (page.missing || page.invalid) continue;
				const current = categories.get(page.pageid) ?? [];
				for (const { title, hidden } of page.categories ?? []) current.push({ title, hidden: hidden === true });
				categories.set(page.pageid, current);
			}
			const previous = next;
			next = nextCursor(response, 'clcontinue');
			if (next && next === previous) throw wikiError('MediaWiki returned the same category cursor.', 502);
		} while (next);
		return categories;
	}

	async function getPageFacts({ pageIds, titles, facts }) {
		const response = await action({
			action: 'query', prop: 'info', inprop: 'url', intestactions: 'read', intestactionsdetail: 'boolean',
			...(pageIds ? { pageids: pageIds.join('|') } : { titles: titles.join('|') }),
		});
		const records = response.query?.pages;
		if (!Array.isArray(records)) throw wikiError('MediaWiki did not return page information.', 502);
		const idsToRead = records.filter(page => !page.missing && !page.invalid && page.actions?.read === true)
			.map(page => page.pageid);
		const readable = new Set(idsToRead);
		const categories = facts.includes('categories') && readable.size ? await pageCategories(idsToRead) : new Map();
		const entities = facts.includes('swsEntityPresence') && readable.size ? await checkPageEntities(idsToRead) : {};
		const pages = records.map(page => {
			const values = {};
			if (facts.includes('categories'))
				values.categories = readable.has(page.pageid) ? categories.get(page.pageid) ?? null : null;
			if (facts.includes('swsEntityPresence')) {
				const state = readable.has(page.pageid) ? entities?.[page.pageid] : 'unverified';
				if (!['with-entities', 'without-entities', 'unverified'].includes(state))
					throw wikiError('The wiki did not return an entity status for every readable page.', 502);
				values.swsEntityPresence = state === 'unverified' ? null : state === 'with-entities';
			}
			return { ...pageView(page), facts: values };
		});
		if (pageIds) {
			const found = new Set(pages.map(page => page.pageId));
			for (const pageId of pageIds) {
				if (!found.has(pageId)) pages.push({ pageId, facts: Object.fromEntries(facts.map(fact => [fact, null])) });
			}
		}
		return { pages };
	}

	async function listPages({ namespace, redirects = 'all', limit = pageBatchSize, continueFrom, facts, where, result }) {
		const response = await action({
			action: 'query', generator: 'allpages', gapnamespace: namespace, gapfilterredir: redirects,
			gaplimit: limit, prop: 'info', inprop: 'url', ...continuationArgs(continueFrom, 'gapcontinue'),
		});
		const next = nextCursor(response, 'gapcontinue');
		if (next && next === continueFrom) throw wikiError('MediaWiki returned the same namespace cursor.', 502);
		let pages = (response.query?.pages ?? []).map(page => ({ ...pageView(page), redirect: page.redirect === true }));
		const selection = requestedFacts(facts, where);
		if (selection.length && pages.length) {
			const details = await getPageFacts({ pageIds: pages.map(page => page.pageId), facts: selection });
			const factsById = new Map(details.pages.map(page => [page.pageId, page.facts]));
			pages = pages.map(page => ({ ...page, facts: factsById.get(page.pageId) }));
		}
		return { ...pageResult(pages, { where, result }), nextCursor: next };
	}

	async function readPage({ title, pageId, metadataOnly = false, followRedirects = true }) {
		const response = await action({
			action: 'query', ...(pageId === undefined ? { titles: title } : { pageids: pageId }),
			prop: 'info|revisions', inprop: 'url', ...(metadataOnly || !followRedirects ? {} : { redirects: 1 }),
			rvprop: metadataOnly ? 'ids|timestamp' : revFields, rvslots: 'main',
		});
		const page = pageFrom(response);
		return { ...pageView(page), revision: revisionView(page.revisions?.[0] ?? {}) };
	}

	const tools = [
		tool('get-page', 'Read a wiki page by title, including the current revision and canonical URL. Set metadataOnly to omit wikitext.', {
			title: text, metadataOnly: { type: 'boolean' },
		}, ['title'], (args) => readPage(args)),
		tool('get-page-by-id', 'Read title and revision metadata for a page ID. Set includeSource to also read its own wikitext without following redirects.',
			{ pageId: id, includeSource: { type: 'boolean' } }, ['pageId'],
			({ pageId, includeSource = false }) => readPage({ pageId, metadataOnly: !includeSource, followRedirects: false })),
		tool('get-page-properties', 'Read stored MediaWiki page properties (page_props) as exposed by the authenticated pageprops API, without following redirects. Use title or pageId. Optionally select exact property names or filter by a literal prefix, e.g. sws- or sws-node-key-. Returns the page revision ID and stored property names and values; they are parser/index metadata and may be stale. For SWS compare sws-class-revision with revisionId. Does not expose SQL, raw table access or sort keys.', {
			title: { ...text, maxLength: 255, pattern: '^[^|]+$' },
			pageId: { ...id, maximum: Number.MAX_SAFE_INTEGER },
			prefix: { ...text, maxLength: 255 },
			propertyNames: { type: 'array', minItems: 1, maxItems: 50, uniqueItems: true,
				items: { ...text, maxLength: 255, pattern: '^[^|]+$' } },
		}, [], async ({ title, pageId, prefix, propertyNames }) => {
			const response = await action({ action: 'query', prop: 'info|pageprops', inprop: 'url',
				intestactions: 'read', intestactionsdetail: 'boolean',
				...(pageId === undefined ? { titles: title } : { pageids: pageId }),
				...(propertyNames ? { ppprop: propertyNames.join('|') } : {}),
			});
			const page = pageFrom(response);
			if (page.actions?.read !== true) throw wikiError('Wiki page is not confirmed readable.', 403);
			if (response.continue !== undefined) throw wikiError('Page properties exceed the response limit; select exact property names.', 502);
			if (!Number.isSafeInteger(page.lastrevid) || page.lastrevid < 1)
				throw wikiError('Page property revision could not be verified.', 502);
			const raw = page.pageprops ?? {};
			if (typeof raw !== 'object' || raw === null || Array.isArray(raw))
				throw wikiError('Unexpected page properties response.', 502);
			return { ...pageView(page), revisionId: page.lastrevid, properties: Object.fromEntries(
				Object.entries(raw).filter(([key]) => (prefix === undefined || key.startsWith(prefix)) &&
					(!propertyNames || propertyNames.includes(key)))) };
		}, { oneOf: [{ required: ['title'] }, { required: ['pageId'] }] }),
		tool('get-template-documentation', 'Read the /Doku subpage of a template unless a different documentation title is provided.', {
			template: text, documentationTitle: text,
		}, ['template'], async ({ template, documentationTitle }) => {
			if (documentationTitle) return readPage({ title: documentationTitle });
			const resolved = await action({ action: 'query', titles: template, prop: 'info' });
			const candidate = resolved.query?.pages?.[0];
			const title = candidate?.ns === 10 ? candidate.title : 'Template:' + template;
			return readPage({ title: title.endsWith('/Doku') ? title : title + '/Doku' });
		}),
		tool('get-namespace-info', 'Discover actual namespace IDs, local names and aliases in the connected wiki.', {}, [], async () => {
			const { query } = await action({ action: 'query', meta: 'siteinfo', siprop: 'namespaces|namespacealiases' });
			return { namespaces: Object.values(query.namespaces ?? {}), aliases: query.namespacealiases ?? [] };
		}),
		tool('list-pages', 'Enumerate the connected wiki page table for a numeric namespace, including redirects and subpages by default. Optionally read facts and combine present/absent conditions with AND. Use result=count for counts only. Counts apply to this batch. Follow nextCursor as continueFrom with the same inputs until nextCursor is null, even for zero matches. Report unverified counts separately.', {
			namespace, redirects, limit, continueFrom: cursor, facts: factSelection, ...resultOptions,
		}, ['namespace'], listPages),
		tool('get-page-facts', 'Read selected facts for a batch of pages from any source. categories lists direct memberships including hidden categories. swsEntityPresence, when offered, is true if a page has any published SWS entity across schemas. null means unverified; an empty list or false means verified absence. Optionally filter by presence or absence of the requested facts and return counts.', {
			pageIds: { type: 'array', minItems: 1, maxItems: pageBatchSize, uniqueItems: true, items: id },
			titles: { type: 'array', minItems: 1, maxItems: pageBatchSize, uniqueItems: true, items: { ...text, pattern: '^[^|]+$' } },
			facts: factSelection, ...resultOptions,
		}, [], async ({ facts, where, result, ...source }) => {
			const { pages } = await getPageFacts({ ...source, facts: requestedFacts(facts, where) });
			return pageResult(pages, { where, result });
		}, {
			oneOf: [{ required: ['pageIds'] }, { required: ['titles'] }],
			anyOf: [{ required: ['facts'] }, { required: ['where'] }],
		}),
		tool('search-page', 'Search wiki text or page titles. Uses the wiki site’s default search namespaces unless namespaces are supplied. Use mode text to find indexed field and option labels. Set includeSnippet for short text excerpts. Pass nextCursor unchanged as continueFrom with the same search settings for further hits.', {
			query: text, limit, continueFrom: cursor, namespaces, includeSnippet: { type: 'boolean' },
			mode: { type: 'string', enum: ['text', 'title'] },
		}, ['query'], async ({ query, limit = 10, continueFrom, namespaces, includeSnippet, mode }) => {
			const scope = namespaces ?? defaultSearchNamespaces;
			const namespaceParameter = scope?.length ? scope.join('|') : undefined;
			const runSearch = async (parameters, queryKey, modeKey) => {
				try {
					return await action(parameters);
				} catch (error) {
					if (mode !== 'title' || error?.code !== 'search-title-disabled') throw error;
					// CirrusSearch exposes title matching through its text-search keyword.
					const phrase = query.replace(/[\\"]/gu, '\\$&');
					return action({ ...parameters, [queryKey]: 'intitle:"' + phrase + '"', [modeKey]: 'text' });
				}
			};
			if (includeSnippet) {
				const response = await runSearch({
					action: 'query', list: 'search', srsearch: query, srlimit: limit, srprop: 'snippet',
					...continuationArgs(continueFrom, 'sroffset'),
					...(namespaceParameter !== undefined ? { srnamespace: namespaceParameter } : {}),
					...(mode ? { srwhat: mode } : {}),
				}, 'srsearch', 'srwhat');
				const hits = response.query?.search ?? [];
				const matches = [];
				if (hits.length > 0) {
					const info = await action({
						action: 'query', pageids: hits.map(hit => hit.pageid).join('|'), prop: 'info', inprop: 'url',
					});
					const pages = new Map((info.query?.pages ?? []).map(page => [page.pageid, page]));
					for (const hit of hits) {
						const page = pages.get(hit.pageid);
						if (!page || page.missing || page.invalid) continue;
						const snippet = hit.snippet?.replace(/<[^>]*>/gu, '').trim();
						matches.push({ ...pageView(page), ...(snippet ? { snippet } : {}) });
					}
				}
				return { matches, nextCursor: nextCursor(response, 'sroffset') };
			}
			const response = await runSearch({
				action: 'query', generator: 'search', gsrsearch: query, gsrlimit: limit,
				prop: 'info', inprop: 'url',
				...continuationArgs(continueFrom, 'gsroffset'),
				...(namespaceParameter !== undefined ? { gsrnamespace: namespaceParameter } : {}),
				...(mode ? { gsrwhat: mode } : {}),
			}, 'gsrsearch', 'gsrwhat');
			const pages = [...(response.query?.pages ?? [])].sort((a, b) => (a.index ?? 0) - (b.index ?? 0));
			return { matches: pages.map(pageView), nextCursor: nextCursor(response, 'gsroffset') };
		}),
		tool('get-category-members', 'List native category members without depending on Class. Optionally select a member group and count actual direct indexed memberships by reading every continuation page (includeCounts). Counts are null if the bounded count is incomplete. includeChildCounts also counts listed subcategories; includeStoredCounts reads the native cached categoryinfo totals separately for diagnosis. Counts are not recursive. Use class-read-members with type category, when available, for structured groups, readable direct counts and SWS supplements. Pass nextCursor unchanged as continueFrom.', {
			category: text, limit, continueFrom: cursor, namespaces,
			group: { type: 'string', enum: ['all', 'subcategories', 'pages', 'files'] },
			includeCounts: { type: 'boolean' }, includeChildCounts: { type: 'boolean' }, includeStoredCounts: { type: 'boolean' },
		}, ['category'], async ({ category, limit = 20, continueFrom, namespaces, group = 'all', includeCounts = false, includeChildCounts = false, includeStoredCounts = false }) => {
			const continuation = continuationArgs(continueFrom, 'gcmcontinue');
			const named = await action({ action: 'query', titles: category });
			const title = named.query?.pages?.[0]?.ns === 14 ? category : 'Category:' + category;
			const types = { subcategories: 'subcat', pages: 'page', files: 'file' };
			const response = await action({
				action: 'query', generator: 'categorymembers', gcmtitle: title, gcmlimit: limit, prop: 'info', inprop: 'url',
				...continuation,
				...(group !== 'all' ? { gcmtype: types[group] } : {}),
				...(namespaces ? { gcmnamespace: namespaces.join('|') } : {}),
			});
			const members = (response.query?.pages ?? []).map(p => ({
				...pageView(p), namespace: p.ns,
			}));
			const result = { members, nextCursor: nextCursor(response, 'gcmcontinue') };
			if (includeCounts || includeChildCounts) {
				// Count the index itself, rather than trusting cached categoryinfo totals.
				// Bound work across all requested nodes. An incomplete read never appears as zero.
				let remaining = 20000;
				const deadline = Date.now() + 12000;
				async function countDirect(target) {
					const totals = { subassignments: 0, pages: 0, files: 0 };
					const seen = new Set(), cursors = new Set();
					let cont = {};
					do {
						if (remaining <= 0 || Date.now() >= deadline) return null;
						const batch = await action({action:'query', list:'categorymembers', cmtitle:target,
							cmprop:'ids|title', cmlimit:Math.min(500, remaining), ...cont});
						const rows = batch.query?.categorymembers;
						if (!Array.isArray(rows)) throw wikiError('Unconfirmed category count response.',502);
						for (const row of rows) {
							if (!Number.isSafeInteger(row.ns) || row.ns < 0 || !Number.isSafeInteger(row.pageid) || row.pageid <= 0) throw wikiError('Unconfirmed category member namespace or ID.',502);
							const key = row.ns === 14 ? 'subassignments' : row.ns === 6 ? 'files' : 'pages';
							if (seen.has(row.pageid)) return null;
							seen.add(row.pageid); totals[key]++; remaining--;
						}
						cont = batch.continue && validContinuation(batch.continue,'cmcontinue') ? batch.continue : null;
						if (batch.continue && !cont) throw wikiError('Unexpected category count continuation.',502);
						if (cont) {
							const key=JSON.stringify(cont);
							if (cursors.has(key)) return null;
							cursors.add(key);
						}
					} while(cont);
					return totals;
				}
				result.memberCounts = await countDirect(title);
				result.countSource = 'categorymembers';
				if (includeChildCounts) for (const member of members) {
					if (member.namespace === 14) member.memberCounts = await countDirect(member.title);
				}
			}
			if (includeStoredCounts) {
				const data = await action({action:'query', prop:'categoryinfo', titles:title});
				const info = data.query?.pages?.[0]?.categoryinfo;
				result.storedMemberCounts = info && [info.subcats,info.pages,info.files].every(x=>Number.isSafeInteger(x)&&x>=0)
					? {subassignments:info.subcats,pages:info.pages,files:info.files} : null;
			}
			return result;
		}),

		tool('get-page-history', 'List recent revisions of a page with users, timestamps and edit summaries.', {
			title: text, limit, continueFrom: cursor,
		}, ['title'], async ({ title, limit = 10, continueFrom }) => {
			const response = await action({
				action: 'query', titles: title, prop: 'info|revisions', inprop: 'url', rvlimit: limit,
				rvprop: 'ids|timestamp|user|comment',
				...continuationArgs(continueFrom, 'rvcontinue'),
			});
			const page = pageFrom(response);
			return { ...pageView(page), revisions: (page.revisions ?? []).map(revisionView), nextCursor: nextCursor(response, 'rvcontinue') };
		}),
		tool('get-revision', 'Read the wikitext and metadata of a specific past wiki revision.', {
			revisionId: id,
		}, ['revisionId'], async ({ revisionId }) => {
			const response = await action({ action: 'query', revids: revisionId, prop: 'info|revisions', inprop: 'url', rvprop: revFields, rvslots: 'main' });
			const page = pageFrom(response);
			const revision = page.revisions?.find((r) => r.revid === revisionId);
			if (!revision) throw wikiError('Wiki revision not found.', 404);
			return { ...pageView(page), revision: revisionView(revision) };
		}),
		tool('compare-pages', 'Compare two exact wiki revisions and return MediaWiki’s line-by-line diff HTML.', {
			fromRevisionId: id, toRevisionId: id,
		}, ['fromRevisionId', 'toRevisionId'], async ({ fromRevisionId, toRevisionId }) => {
			const response = await action({
				action: 'compare', fromrev: fromRevisionId, torev: toRevisionId, prop: 'ids|title|size|diff',
			});
			const diff = response.compare;
			const html = diff?.body ?? diff?.['*'];
			if (typeof html !== 'string' || diff.fromrevid !== fromRevisionId || diff.torevid !== toRevisionId) {
				throw wikiError('The wiki did not return the requested revision comparison.', 502);
			}
			return {
				from: { revisionId: diff.fromrevid, pageId: diff.fromid, title: diff.fromtitle, size: diff.fromsize },
				to: { revisionId: diff.torevid, pageId: diff.toid, title: diff.totitle, size: diff.tosize },
				diffHtml: html,
			};
		}),
		tool('check-redirects', 'Check the destination of a wiki redirect and list redirect pages pointing directly to the given title. Pass nextCursor unchanged as continueFrom for more incoming redirects.', {
			title: { ...text, pattern: '^[^|]+$' }, limit, continueFrom: cursor, namespaces,
		}, ['title'], async ({ title, limit = 20, continueFrom, namespaces }) => {
			const continuation = continuationArgs(continueFrom, 'gblcontinue');
			const outgoing = await action({ action: 'query', titles: title, redirects: 1, prop: 'info', inprop: 'url' });
			const incoming = await action({
				action: 'query', generator: 'backlinks', gbltitle: title, gblfilterredir: 'redirects',
				gbllimit: limit, prop: 'info', inprop: 'url',
				...continuation,
				...(namespaces ? { gblnamespace: namespaces.join('|') } : {}),
			});
			const page = outgoing.query?.pages?.[0];
			const hops = (outgoing.query?.redirects ?? []).map(({ from, to, tofragment }) => ({
				from, to, ...(tofragment !== undefined ? { fragment: tofragment } : {}),
			}));
			return {
				title: outgoing.query?.normalized?.[0]?.to ?? title,
				outgoing: {
					status: page?.invalid ? 'invalid-title'
						: !page ? 'unresolved'
							: hops.length === 0 ? (page.missing ? 'missing-page' : 'not-a-redirect')
								: page.missing ? 'missing-target' : 'resolved',
					hops,
					...(page && !page.missing && !page.invalid ? { target: pageView(page) } : {}),
				},
				incoming: (incoming.query?.pages ?? []).map(pageView),
				nextCursor: nextCursor(incoming, 'gblcontinue'),
			};
		}),
		tool('list-maintenance-pages', 'Read a MediaWiki maintenance report by its canonical name. Reports may be disabled or cached and size-limited. Verify candidates before editing. Namespace filtering applies to the current batch. Follow nextCursor even when a batch has no matches.', {
			report: { type: 'string', enum: maintenanceReports }, namespaces, limit, continueFrom: cursor,
		}, ['report'], async ({ report, namespaces, limit = 20, continueFrom }) => {
			const continuation = continuationArgs(continueFrom, 'qpoffset');
			let response;
			try {
				response = await action({ action: 'query', list: 'querypage', qppage: report, qplimit: limit, ...continuation });
			} catch (error) {
				if (['badvalue', 'unknown_querypage', 'unrecognizedvalues'].includes(error?.code))
					return { report, status: 'unavailable', nextCursor: null };
				throw error;
			}
			const result = response.query?.querypage;
			if (result?.name !== report || (result.results !== undefined && !Array.isArray(result.results)))
				throw wikiError('The wiki did not return the requested maintenance report.', 502);
			if (result.disabled === true || result.disabled === '') return { report, status: 'disabled', nextCursor: null };
			const rows = result.results ?? [];
			return {
				report, status: 'ok', cached: result.cached === true || result.cached === '',
				cachedAt: result.cachedtimestamp ?? null, cacheLimit: result.maxresults ?? null,
				scanned: rows.length, results: namespaces ? rows.filter(row => namespaces.includes(row.ns)) : rows,
				nextCursor: nextCursor(response, 'qpoffset'),
			};
		}),
		tool('list-page-usage', 'List pages with recorded transclusions, incoming links or file uses for the specified title. Pass the full page title. The lookup uses this title without following redirect targets. Check current wikitext if a literal reference must be verified. Follow nextCursor to the end.', {
			title: { ...text, pattern: '^[^|]+$' }, kind: { type: 'string', enum: Object.keys(usageModules) },
			namespaces, limit, continueFrom: cursor,
		}, ['title', 'kind'], async ({ title, kind, namespaces, limit = 20, continueFrom }) => {
			const [generator, prefix] = usageModules[kind];
			const parameter = prefix + 'continue';
			const response = await action({
				action: 'query', generator, [prefix + 'title']: title, [prefix + 'limit']: limit,
				prop: 'info', inprop: 'url',
				...(namespaces ? { [prefix + 'namespace']: namespaces.join('|') } : {}),
				...continuationArgs(continueFrom, parameter),
			});
			return {
				title, kind, pages: (response.query?.pages ?? []).map(page => ({ ...pageView(page), namespace: page.ns })),
				nextCursor: nextCursor(response, parameter),
			};
		}),
		tool('get-file', 'Read wiki file metadata, the description page link and the direct file URL. Supply the filename without a namespace prefix.', {
			filename: text,
		}, ['filename'], ({ filename }) => fileInformation(action, filename)),
	];

	if (!allowPageWrites) return tools;

	async function authorizedIdentity() {
		const identity = (await action({ action: 'query', meta: 'userinfo' })).query?.userinfo;
		if (identity?.id !== actorId || !identity.name) throw wikiError('Wiki account changed.', 403);
		return identity.name;
	}

	async function csrfToken() {
		const csrf = (await action({ action: 'query', meta: 'tokens', type: 'csrf' })).query?.tokens?.csrftoken;
		if (!csrf || csrf === '+\\') throw wikiError('MediaWiki did not issue an authenticated token.', 403);
		return csrf;
	}

	async function edit(args, create, schemaPageId) {
		const username = await authorizedIdentity();
		if (!create) {
			const target = schemaPageId === undefined ? { titles: args.title } : { pageids: schemaPageId };
			const current = pageFrom(await action({ action: 'query', ...target, prop: 'info' }));
			if (current.lastrevid !== args.baseRevisionId || (schemaPageId !== undefined &&
				(current.title !== args.title || current.contentmodel !== schemaContentModel)))
				throw wikiError('The page revision changed.', 409);
		}
		const csrf = await csrfToken();
		const response = await action({
			action: 'edit',
			...(schemaPageId === undefined ? { title: args.title } : { pageid: schemaPageId, contentmodel: schemaContentModel }),
			text: args.source, summary: args.comment, token: csrf,
			assert: 'user', assertuser: username,
			...(create ? { createonly: 1, contentmodel: 'wikitext' } : { nocreate: 1, baserevid: args.baseRevisionId }),
		});
		if (response.edit?.result !== 'Success') throw wikiError('The wiki did not report a successful edit.', 502);
		const saved = response.edit;
		return { title: saved.title, pageId: saved.pageid, revisionId: saved.newrevid, noChange: Object.hasOwn(saved, 'nochange') };
	}

	async function updateSchema(args) {
		if (!Number.isSafeInteger(args.schemaPageId)) throw wikiError('A reviewed schema page is required.', 409);
		const page = await readPage({ pageId: args.schemaPageId, followRedirects: false });
		if (page.title !== args.title || page.revision.revisionId !== args.baseRevisionId)
			throw wikiError('The schema revision changed.', 409);
		const current = readSchemaRevision(page.revision);
		const updated = mergeSchemaFields(current, args.propertyDefinitions, args.nodeField);
		if (isDeepStrictEqual(current, updated))
			return { title: page.title, pageId: page.pageId, revisionId: args.baseRevisionId, noChange: true };
		return edit({ ...args, source: JSON.stringify(updated) }, false, args.schemaPageId);
	}

	async function deletePages({ titles, reason }) {
		const username = await authorizedIdentity();
		const csrf = await csrfToken();
		const targetList = [];
		const seen = new Set();

		// Resolve every explicitly named title before the first deletion. Never follow redirects.
		for (const title of titles) {
			if (!title.trim() || title.includes('|')) throw wikiError('Invalid wiki page title.', 400);
			const response = await action({ action: 'query', titles: title, prop: 'info', inprop: 'url' });
			const page = response.query?.pages?.[0];
			if (!page || page.invalid || page.missing || !Number.isSafeInteger(page.pageid) || page.pageid < 1) {
				targetList.push({ title, status: 'not-found' });
				continue;
			}
			if (seen.has(page.pageid)) {
				targetList.push({ title, status: 'duplicate' });
				continue;
			}
			seen.add(page.pageid);
			targetList.push({ page: pageView(page) });
		}

		const results = [];
		let stopped = false;
		for (const target of targetList) {
			if (!target.page) {
				results.push(target);
				continue;
			}
			const page = target.page;
			if (stopped) {
				results.push({ ...page, status: 'not-attempted' });
				continue;
			}
			try {
				const response = await action({
					action: 'delete', pageid: page.pageId, reason, token: csrf,
					assert: 'user', assertuser: username,
				});
				if (!response.delete || !Number.isSafeInteger(response.delete.logid)) {
					throw wikiError('Unconfirmed deletion.', 502);
				}
				results.push({ ...page, title: response.delete.title ?? page.title,
					status: 'deleted', logId: response.delete.logid });
			} catch (error) {
				const known = ['permissiondenied', 'protectedpage', 'cantdelete', 'missingtitle', 'nosuchpageid'];
				if (known.includes(error.code)) {
					results.push({ ...page, status: 'refused', code: error.code });
					continue;
				}
				const blocked = ['userai-connection-required', 'mwoauth-invalid-authorization',
					'badtoken', 'assertuserfailed', rateLimitCode].includes(error.code);
				results.push({ ...page, status: blocked ? 'refused' : 'unconfirmed',
					...(blocked ? { code: error.code } : {}) });
				stopped = true;
			}
		}
		return { results, deleted: results.filter(({ status }) => status === 'deleted').length, stopped };
	}

	const authenticated = async () => ({ assert: 'user', assertuser: await authorizedIdentity(), token: await csrfToken() });
	const handlers = managementHandlers({ action, authenticated, directory: fileDirectory, fetchFile });
	return [...tools, ...wikiPageWriteTools(edit, deletePages, handlers, Boolean(fileDirectory), updateSchema)];
}

export function wikiPageWriteTools(edit, deletePages, handlers, filesEnabled, updateSchema) {
	const editFields = { title: text, source: { type: 'string', maxLength: 500000 }, comment: text, swsSetCheck: swsSetCheckSchema };
	return [
		tool('create-page', 'Create a new wikitext page. Existing pages are protected from overwrite. ' + swsWikitextGuide, editFields,
			['title', 'source', 'comment'], (args) => edit(args, true), { write: true }),
		tool('update-page', 'Replace the wikitext of an existing page using the revision ID obtained when reading the page. ' + swsWikitextGuide, {
			...editFields, baseRevisionId: id,
		}, ['title', 'source', 'comment', 'baseRevisionId'], (args) => edit(args, false), { write: true }),
		tool(schemaUpdateTool, 'Add or replace field definitions or select the node supplement field on an existing SWS schema, with an approved UAI order. ' +
			'Read the editable schema page first with get-page. Use its exact title and revision. Supply the complete definition for each field being changed; nodeField selects an existing exact field key of an eligible type (not wikitext, wikitextValue, image or relation); null clears the selection. Omission preserves it, and an incompatible field type change is refused.', {
			title: { ...text, pattern: '^[^|]+$' },
			baseRevisionId: id,
			comment: text,
			nodeField: { type: ['string', 'null'], minLength: 1, maxLength: 255, description: 'One exact field key for the node supplement; null removes the selection; omission preserves it.' },
			propertyDefinitions: { type: 'object', minProperties: 1,
				additionalProperties: { type: 'object', required: ['type'],
					properties: { type: text }, additionalProperties: true } },
		}, ['title', 'baseRevisionId', 'comment'], (args) => updateSchema(args), { write: true,
			anyOf: [{ required: ['propertyDefinitions'] }, { required: ['nodeField'] }] }),
		tool('delete-pages', 'Delete one explicit list of wiki pages in a single approval. No title patterns or redirect targets. Review every title before approving. Maximum ' + maxPageBatch + ' titles per call.', {
			titles: { type: 'array', minItems: 1, maxItems: maxPageBatch, uniqueItems: true, items: {
				type: 'string', minLength: 1, maxLength: 255, pattern: '^[^|]+$',
			} },
			reason: { type: 'string', minLength: 1, maxLength: 255 },
		}, ['titles', 'reason'], (args) => deletePages(args), { write: true }),
		...managementTools(tool, handlers, { filesEnabled }),
	];
}
