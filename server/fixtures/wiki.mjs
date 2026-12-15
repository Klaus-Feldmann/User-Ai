let orderNumber = 0;
import writes from '../src/sws-write-definitions.json' with { type: 'json' };
const schema = { type: 'object', additionalProperties: false };
const graph = { ...schema, properties: { query: { type: 'string' } }, required: ['query'] };
const catalog = { version: 1, actionModule: 'userai', tools: [
    {"name": "next-order-number", "description": "Nächste Auftragsnummer vergeben.", "annotations": {"readOnlyHint": false}, "requiresSws": false, "inputSchema": {"type": "object", "properties": {}, "required": [], "additionalProperties": false}, "calls": [{"transport": "action", "operation": "next-order-number", "parameters": {}}]},
    {"name": "save-progress", "description": "Arbeitsstand im privaten Banner speichern.", "annotations": {"readOnlyHint": false}, "requiresSws": false, "inputSchema": {"type": "object", "properties": {"task": {"type": "string"}, "status": {"type": "string"}, "summary": {"type": "string"}, "reporttoken": {"type": "string"}}, "required": ["task", "status", "summary"], "additionalProperties": false}, "calls": [{"transport": "action", "operation": "save-progress", "parameters": {"task": "task", "status": "status", "summary": "summary", "reporttoken": "reporttoken"}}]},
    {"name": "clear-reviewed-report", "description": "Den vom Betreuer geprüften Abschlussbericht schließen.", "annotations": {"readOnlyHint": false}, "requiresSws": false, "inputSchema": {"type": "object", "properties": {"task": {"type": "string"}, "reporttoken": {"type": "string"}, "summary": {"type": "string"}}, "required": ["task", "reporttoken"], "additionalProperties": false}, "calls": [{"transport": "action", "operation": "clear-reviewed-report", "parameters": {"task": "task", "reporttoken": "reporttoken", "summary": "summary"}}]},

	{ name: 'get-agent-context', inputSchema: schema, annotations: { readOnlyHint: true },
		calls: [{ transport: 'action', operation: 'context' }] },
	{ name: 'sws-validate-subject', inputSchema: { type: 'object' }, annotations: { readOnlyHint: true },
		calls: [{ transport: 'action', operation: 'validate-subject' }] },
	{ name: 'sws-get-schema', inputSchema: schema, annotations: { readOnlyHint: true },
		calls: [{ transport: 'action', operation: 'schema' }] },
	{ name: 'sws-list-schemas', inputSchema: schema, annotations: { readOnlyHint: true },
		calls: [{ transport: 'action', operation: 'schemas', response: 'json-data' }] },
	{ name: 'sws-query-entities', inputSchema: { ...schema, properties: { schema: { type: 'string' } }, required: ['schema'] },
		annotations: { readOnlyHint: true }, calls: [{ transport: 'action', operation: 'query-entities',
			jsonParameter: 'payload', parameters: { schema: 'schema' }, response: 'json-data' }] },
	{ name: 'sws-get-page-subjects', inputSchema: { type: 'object', properties: { title: { type: 'string' }, pageId: { type: 'integer' } } },
		annotations: { readOnlyHint: true }, calls: [{ transport: 'action', operation: 'sws-get-page-subjects',
			prepare: ['resolve-page-id'], parameters: { pageid: 'pageId' }, response: 'json-data' }] },
	{ name: 'sws-get-subject', inputSchema: { type: 'object' }, annotations: { readOnlyHint: true },
		calls: [{ transport: 'action', operation: 'sws-get-subject', response: 'json-data' }] },
	{ ...writes.find(t => t.name === 'sws-update-subject'), calls: [{ transport: 'rest', method: 'PUT', path: '/uai/v0/subject/{id}', csrf: true, pathArguments: { id: 'id' }, body: ['statements','descriptions','baseRevisionId'] }] },
	...writes.filter(({ name }) => name === 'sws-create-subject').map((tool) => ({ ...tool,
		calls: [{ transport: 'rest', method: 'POST', path: '/uai/v0/page/{pageId}/subjects', csrf: true,
			pathArguments: { pageId: 'pageId' }, body: ['schema','statements'] }] })),
	{ name: 'sws-sparql-query', inputSchema: graph, annotations: { readOnlyHint: true },
		calls: [{ transport: 'rest', method: 'POST', path: '/uai/v0/query/sparql', body: ['query'] }] },
] };
const proof = 'a'.repeat(32) + '.' + 'b'.repeat(64);
let phase = 'pending';
let wikiReviews = false;
let hasSws = true;
const reviews = new Map();
let savedSubject;
let createdPage;
process.on('message', ({ phase: next }) => {
	if (next === 'wiki-reviews') wikiReviews = true;
	else if (next === 'without-sws') hasSws = false;
	else if (next === 'approve-order') {
		for (const review of reviews.values()) if (review.status === 'pending') review.status = 'approved';
	} else if (next === 'stop-order') {
		const review = [...reviews.values()].at(-1);
		if (review) review.status = 'stopped';
	} else phase = next;
	process.send({ acknowledged: next });
});

function namespacePage(id) {
	const number = id - 10000;
	const title = 'Vorlage:Test-' + (number === 4006 ? '4006/Doku' : number);
	return { title, pageid: id, ns: 10, redirect: number === 4005, fullurl: 'https://test.wiki/wiki/' + title };
}

globalThis.fetch = async (target, options) => {
	const url = new URL(target);
	const headers = new Headers(options.headers);
	const connected = headers.get('X-UAI-Connection') === proof;
	const operation = new URLSearchParams(String(options.body)).get('operation');
	process.send({ path: url.pathname, operation, connected, csrf: headers.has('X-CSRF-TOKEN') });
	if (headers.get('Authorization') !== 'Bearer fixture-only') return Response.json({ error: { code: 'readapidenied' } });
	let data;
	switch (operation) {
		case 'connection-request':
			phase = 'pending';
			data = { connectionProof: proof, approvalUrl: 'https://test.wiki/wiki/Special:UserAIConnection/' + 'a'.repeat(32),
				expiresAt: Math.floor(Date.now()/1000) + 60, code: 'aaaaaaaa' }; break;
		case 'connection-claim': data = { status: connected ? phase : 'closed' }; break;
		default:
			const params = new URLSearchParams(String(options.body));
			// MediaWiki's core queries use OAuth and do not enforce the UAI proof themselves.
			if (params.get('generator') === 'allpages') {
				const start = Number(params.get('gapcontinue') ?? 0);
				const total = 4007;
				const limit = Number(params.get('gaplimit'));
				const end = Math.min(start + limit, total);
				const pages = Array.from({ length: end - start }, (_, index) => namespacePage(10000 + start + index));
				return Response.json({
					query: { pages },
					...(end < total ? { continue: { gapcontinue: String(end), continue: 'gapcontinue||' } } : {}),
				});
			}
			if (!connected || phase !== 'active') {
				return url.pathname.includes('/rest.php/')
					? Response.json({ message: 'User AI connection approval required.' }, { status: 403 })
					: Response.json({ error: { code: 'userai-connection-required' } });
			}
			if (params.get('intestactions') === 'read') {
				const ids = params.has('titles') ? [14005, 14006] : params.get('pageids').split('|').map(Number);
				const pages = ids.map(id => ({ ...namespacePage(id), actions: { read: id !== 14004 } }));
				return Response.json({ query: { pages } });
			}
			if (params.get('prop') === 'categories') {
				const ids = params.get('pageids').split('|').map(Number);
				if (ids.includes(14004)) throw new Error('An unreadable page must not be queried for categories.');
				const more = params.get('clcontinue') === '14006|Further';
				const pages = ids.map(id => ({
					...namespacePage(id),
					categories: id === 10000 ? [] : [
						{ title: more ? 'Kategorie:Weitere' : 'Kategorie:Test', hidden: !more && id === 14006 },
					],
				})).filter(page => !more || page.pageid === 14006);
				return Response.json({ query: { pages }, ...(!more && ids.includes(14006)
					? { continue: { clcontinue: '14006|Further', continue: '||' } } : {}) });
			}
			if (params.get('siprop') === 'namespaces|namespacealiases')
				return Response.json({ query: { namespaces: { 10: { id: 10, name: 'Vorlage' } }, namespacealiases: [] } });
			const revision = savedSubject?.revision ?? 45;
			const page = { title: 'Vorlage:Beispiel', pageid: 42, ns: 10, revisions: [{ revid: revision, parentid: revision - 1, slots: { main: { content: 'Beispiel' } } }] };
			if (params.get('list') === 'querypage' && params.get('qppage') === 'DoubleRedirects')
				return Response.json({ query: { querypage: { name: 'DoubleRedirects', results: [{ ns: 10, title: 'Vorlage:Alter Name' }] } } });
			if (params.get('generator') === 'embeddedin' && params.get('geititle') === 'Vorlage:Alter Name')
				return Response.json({ query: { pages: [page] } });
			if (params.get('titles') === 'Vorlage:Fehlende Hauptvorlage')
				return Response.json({ query: { pages: [{ title: 'Vorlage:Fehlende Hauptvorlage', missing: true }] } });
			if (params.get('revids') === '43' && createdPage)
				return Response.json({ query: { pages: [createdPage] } });
			if (params.get('generator') === 'categorymembers' || params.get('titles') === page.title ||
				params.get('pageids') === String(page.pageid))
				return Response.json({ query: { pages: [page] } });
			if (operation === 'validate-subject') data = { violations: [] };
			if (operation === 'sws-get-page-subjects' && ['14004', '14005'].includes(params.get('pageid')))
				return Response.json({ error: { code: 'fixture-detail-error' } });
			if (operation === 'sws-get-page-subjects') data = { data: JSON.stringify({ mainSubjectId: 'E1' }) };
			if (operation === 'sws-get-subject') data = { data: JSON.stringify({ subjects: { E1: { id: 'E1', pageId: 42, pageTitle: 'Vorlage:Beispiel', schema: { id: 'S11' }, descriptions: {}, fieldKeyVersion: 1, statements: { FQ1: { propertyType: 'select', value: ['dewiki'] }, ...(wikiReviews ? { FK4: { propertyType: 'page', value: ['Kategorie:Testkategorie2'] } } : {}) } } } }) };
			if (operation === 'sws-get-subject' && savedSubject) {
				const { subjects } = JSON.parse(data.data);
				const { revision, ...values } = savedSubject;
				data.data = JSON.stringify({ subjects: { E1: { ...subjects.E1, ...values } } });
			}
			if (url.pathname === '/w/rest.php/uai/v0/subject/E1' && options.method === 'PUT') {
				const payload = JSON.parse(options.body);
				if (payload.statements.FK3) {
					savedSubject = { statements: payload.statements, descriptions: payload.descriptions, revision: payload.baseRevisionId + 1 };
				}
				return Response.json({ status: 'updated' });
			}
			if (operation === 'schema') data = { schema: { id: 'S11', propertyDefinitions: { FQ1: { options: [{ label: 'Wikipedia (de)', id: 'dewiki' }] }, FK3: { type: 'page', labels: { de: 'Hauptkategorie' } }, FK4: { type: 'page', multiple: true } } } };
			if (params.get('meta') === 'userinfo') {
				return Response.json({ query: { userinfo: { id: 7, name: 'Sophos' } } });
			}
			if (params.get('meta') === 'siteinfo') return Response.json({ query: { extensions: [{ name: 'SchemaBaseBridge' }] } });
			if (params.get('action') === 'swsbasedataview') return Response.json({
				swsbasedataview: { version: 1, readOnly: true, page: { id: 42 }, subjects: [
					{ id: 'E1', fields: [{ name: 'FK3', effective: 'Beispiel' }, { name: 'FK4' }] },
				] },
			});
			if (url.pathname === '/w/rest.php/uai/v0/page/42/subjects' && headers.get('X-CSRF-TOKEN') === 'fixture-csrf') {
				return Response.json({ status: 'created', subjectId: 'E2' });
			}
			if (params.get('meta') === 'tokens') {
				return Response.json({ query: { tokens: { csrftoken: 'fixture-csrf' } } });
			}
			if (params.get('action') === 'edit' && params.get('createonly') === '1' && params.get('assertuser') === 'Sophos') {
				createdPage = { title: params.get('title'), pageid: 43, ns: 0,
					revisions: [{ revid: 43, parentid: 0, slots: { main: { content: params.get('text') } } }] };
				return Response.json({ edit: { result: 'Success', title: createdPage.title, pageid: createdPage.pageid, newrevid: 43 } });
			}
			if (params.get('generator') === 'search' && params.get('gsrsearch') === 'Kardinal')
				return Response.json({ query: { pages: [page] } });
			if (operation === 'catalog') {
				const tools = catalog.tools.filter(tool => hasSws || !tool.name.startsWith('sws-'));
				data = { data: JSON.stringify({ ...catalog, tools }) };
			}
			if (operation === 'schemas') data = { data: JSON.stringify({ schemas: [
				{ id: 'S42', label: 'Wiki-Bausteine', description: 'Vorlagen aller Namensräume' },
			], nextCursor: null }) };
			if (operation === 'query-entities' && JSON.parse(params.get('payload')).schema === 'S42')
				data = { data: JSON.stringify({ matches: [{ id: 'E42', pageTitle: 'Portal:Religion/Kardinäle', pageNamespaceId: 100 }], nextCursor: null }) };
			if (operation === 'next-order-number') data = { number: ++orderNumber, user: 'Sophos' };
			if (operation === 'save-progress' && ['running', 'paused', 'decision', 'draft', 'fields', 'approved', 'completed', 'stopped'].includes(params.get('status'))) data = { updatedAt: 123 };
			if (operation === 'clear-reviewed-report') data = { cleared: true };
			if (operation === 'context') data = { catalogVersion: 1, actorId: 7, progressEnabled: true, wikiOrderReview: wikiReviews, namespaceEntityScan: hasSws };
			if (operation === 'page-entity-presence') {
				const ids = params.get('entitypageids').split('|').map(Number);
				if (ids.length > 50 || ids.includes(14004)) throw new Error('Expected a bounded entity check on readable pages');
				data = { data: JSON.stringify(Object.fromEntries(ids.map(id => [
					id, [10000, 14005, 14006].includes(id) ? 'without-entities' : 'with-entities',
				]))) };
			}
			if (operation === 'order-review-create' && wikiReviews) {
				const id = params.get('id');
				data = {
					status: 'pending', approvalUrl: 'https://test.wiki/wiki/Special:UserAIOrderReview/' + id,
					expiresAt: Math.floor(Date.now() / 1000) + 60,
				};
				reviews.set(id, data);
			}
			if (['order-review-status', 'order-review-stop'].includes(operation) && wikiReviews) {
				data = reviews.get(params.get('id')) ?? { status: 'expired' };
				if (operation === 'order-review-stop' && data.status !== 'expired') data.status = 'stopped';
			}
			if (url.pathname === '/w/rest.php/uai/v0/query/sparql') return Response.json({ head: {}, boolean: true });
	}
	return Response.json({ userai: { version: 1, ...data } });
};

const { default: childProcess } = await import('node:child_process');
const { syncBuiltinESMExports } = await import('node:module');
childProcess.execFile = (file, args, options, callback) => {
	process.send({ browserOpened: true });
	queueMicrotask(() => callback(null, '', ''));
};
syncBuiltinESMExports();
