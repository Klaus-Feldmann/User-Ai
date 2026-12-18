/** Read the optional Class API through the same authenticated UAI transport. */
const modules = ['classassignments', 'classhierarchy', 'classmembers'];
const title = { type: 'string', minLength: 1, maxLength: 255, pattern: '^[^|]+$' };
const pageId = { type: 'integer', minimum: 1, maximum: Number.MAX_SAFE_INTEGER };
const nonNegative = { type: 'integer', minimum: 0, maximum: Number.MAX_SAFE_INTEGER };
const withPage = (properties = {}) => ({ type: 'object', additionalProperties: false,
	oneOf: [{ required: ['title'] }, { required: ['pageId'] }],
	properties: { title, pageId, ...properties } });
const validId = id => Number.isSafeInteger(id) && id > 0;
const invalid = message => Object.assign(new Error(message), { status: 400 });
const unconfirmed = () => Object.assign(new Error('Unconfirmed Class API response.'), { status: 502 });
const countsValid = value => value == null || ['subassignments', 'pages', 'files'].every(key => Number.isSafeInteger(value[key]) && value[key] >= 0);
const supplementsValid = values => Array.isArray(values) && values.every(value =>
	typeof value?.text === 'string' && (value.url == null || typeof value.url === 'string'));
const tool = (name, description, inputSchema, invoke) => ({
	name, description, provider: 'mediawiki', annotations: { readOnlyHint: true, idempotentHint: true }, inputSchema, invoke,
});

export async function discoverClassTools(action) {
	const site = await action({ action: 'query', meta: 'siteinfo', siprop: 'extensions' });
	if (!site.query?.extensions?.some(ext => ext.name === 'Class')) return [];
	// Discover the actual API modules/parameters, not the wiki's localized namespace label.
	const info = await action({ action: 'paraminfo', modules: modules.join('|') });
	const found = info.paraminfo?.modules ?? [];
	const has = (name, structured = false) => found.some(entry => entry.name === name && !entry.missing &&
		(!structured || entry.parameters?.some(p => p.name === 'structured')));
	async function resolve(args) {
		if ((args.title === undefined) === (args.pageId === undefined)) throw invalid('Provide exactly one title or pageId.');
		if (args.pageId !== undefined) {
			if (!validId(args.pageId)) throw invalid('Invalid page ID.');
			return args.pageId;
		}
		if (typeof args.title !== 'string' || !args.title.trim() || args.title.includes('|')) throw invalid('Invalid page title.');
		const page = (await action({ action: 'query', titles: args.title })).query?.pages?.[0];
		if (!validId(page?.pageid) || page.missing || page.invalid) throw Object.assign(new Error('Wiki page not found.'), { status: 404 });
		return page.pageid;
	}
	async function readClass(params) {
		try { return await action(params); }
		catch (error) {
			if (error?.code === 'unavailable') throw Object.assign(new Error('Class page unavailable.'), { status: 404 });
			throw error;
		}
	}
	const tools = [];
	const categoryMembers = found.some(entry => entry.name === 'classmembers' && entry.parameters?.some(p => p.name === 'type' && (!Array.isArray(p.type) || p.type.includes('category'))));
	if (has('classassignments')) tools.push(tool('class-read-assignments',
		'Read direct indexed Class assignments of a page (not native categories or SWS #sws-set classifications). ' +
		'Follow nextOffset until null; missing targets have pageId 0. No traversal, wikitext parsing or SWS queries.',
		withPage({ offset: nonNegative, limit: { type: 'integer', minimum: 1, maximum: 100 } }),
		async args => {
			const pageid = await resolve(args);
			const data = (await readClass({ action: 'classassignments', pageid, offset: args.offset ?? 0, limit: args.limit ?? 100 })).classassignments;
			if (data?.version !== 1 || data.pageId !== pageid || !Array.isArray(data.assignments) ||
				data.assignments.some(row => typeof row.title !== 'string' || !Number.isSafeInteger(row.pageId) || row.pageId < 0) ||
				(data.nextOffset != null && (!Number.isSafeInteger(data.nextOffset) || data.nextOffset <= (args.offset ?? 0)))) throw unconfirmed();
			return { ...data, nextOffset: data.nextOffset ?? null };
		}));
	if (has('classhierarchy', true)) tools.push(tool('class-read-hierarchy',
		'Read the indexed upward Class or native category hierarchy as a graph. Nodes list parent keys and optional SWS supplements; ' +
		'cycles and shared parents can occur. graphComplete and complete indicate graph and displayed-path limits; supplementFailed distinguishes unavailable supplements from an empty field. ' +
		'Optionally return the exact server-rendered tree HTML for display testing. Hidden categories follow the authenticated wiki user settings.',
		withPage({ type: { type: 'string', enum: ['class', 'category'] }, includeHtml: { type: 'boolean' } }),
		async args => {
			const pageid = await resolve(args);
			const data = (await readClass({ action: 'classhierarchy', pageid, type: args.type ?? 'class', structured: 1 })).classhierarchy;
			if (data?.version !== 1 || !Array.isArray(data.nodes) || typeof data.root !== 'string' ||
				typeof data.complete !== 'boolean' || typeof data.graphComplete !== 'boolean' || typeof data.supplementFailed !== 'boolean' ||
				data.nodes.some(node => typeof node.key !== 'string' || typeof node.title !== 'string' ||
					!Number.isSafeInteger(node.pageId) || node.pageId < 0 || !Array.isArray(node.parents) || !supplementsValid(node.supplements))) throw unconfirmed();
			const keys = new Set(data.nodes.map(node => node.key));
			if (keys.size !== data.nodes.length || !data.nodes.some(node => node.key === data.root && node.pageId === pageid) ||
				data.nodes.some(node => node.parents.some(parent => !keys.has(parent)))) throw unconfirmed();
			const { html, ...result } = data;
			if (args.includeHtml && typeof html !== 'string') throw unconfirmed();
			return { ...result, type: args.type ?? 'class', ...(args.includeHtml ? { html } : {}) };
		}));
	if (has('classmembers', true)) tools.push(tool('class-read-members',
		'Read one Class branch (or native category if supported): subassignments, pages and files, each grouped and paginated independently with optional SWS supplements and direct readable member counts. ' +
		'Use a specific group and its next/previous cursor for additional pages. No recursive traversal. Use includeHtml to read the exact rendered branch.',
		withPage({ ...(categoryMembers ? { type: { type: 'string', enum: ['class', 'category'] } } : {}), group: { type: 'string', enum: ['all', 'subassignments', 'pages', 'files'] },
			cursor: { type: 'integer', minimum: -Number.MAX_SAFE_INTEGER, maximum: Number.MAX_SAFE_INTEGER }, includeHtml: { type: 'boolean' } }),
		async args => {
			const pageid = await resolve(args);
			const group = args.group ?? 'all';
			const type = args.type ?? 'class';
			if (type === 'category' && !categoryMembers) throw invalid('Category branches require Class 0.2.0-alpha.10 or later. Native get-category-members remains available.');
			if (type === 'category' && args.includeHtml) throw invalid('Native category HTML is not the Class-rendered branch. Omit includeHtml for category reads.');
			if (group === 'all' && args.cursor) throw invalid('Select a specific member group for pagination.');
			const data = (await readClass({ action: 'classmembers', pageid, group, cursor: args.cursor ?? 0, structured: 1, ...(categoryMembers ? {type} : {}) })).classmembers;
			if (data?.version !== 1 || data.pageId !== pageid || !Array.isArray(data.groups) ||
				typeof data.supplementFailed !== 'boolean' || !supplementsValid(data.supplements) || !countsValid(data.memberCounts) || (categoryMembers && data.type !== type) ||
				data.groups.some(entry => !['subassignments', 'pages', 'files'].includes(entry.group) ||
					!Number.isSafeInteger(entry.previous) || !Number.isSafeInteger(entry.next) || !Array.isArray(entry.members) ||
					entry.members.some(row => !validId(row.pageId) || typeof row.title !== 'string' || !supplementsValid(row.supplements) || !countsValid(row.memberCounts)))) throw unconfirmed();
			const expected = group === 'all' ? ['subassignments', 'pages', 'files'] : [group];
			if (data.groups.length !== expected.length || expected.some(name => !data.groups.some(entry => entry.group === name))) throw unconfirmed();
			const { html, rootSupplement, ...result } = data;
			if (args.includeHtml && (typeof html !== 'string' || typeof rootSupplement !== 'string')) throw unconfirmed();
			return { ...result, ...(args.includeHtml ? { html, rootSupplement } : {}) };
		}));
	return tools;
}
