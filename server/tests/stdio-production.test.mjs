import { spawn } from 'node:child_process';
import { createInterface } from 'node:readline';
import { fileURLToPath } from 'node:url';
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { mkdtemp, readFile, rm, symlink, writeFile } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import release from '../package.json' with { type: 'json' };
import swsWrites from '../src/sws-write-definitions.json' with { type: 'json' };
import { oauthConfig, storeToken } from '../src/oauth.mjs';

test('keeps API tools closed until wiki approval and blocks them again after revocation', { timeout: 12000 }, async (t) => {
	const tmp = await mkdtemp(join(tmpdir(), 'uai-approval-'));
	const env = { ...process.env, UAI_ACTION_URL: 'https://test.wiki/w/api.php',
		UAI_REST_URL: 'https://test.wiki/w/rest.php', UAI_CLIENT_ID: 'fixture-client', UAI_CLIENT_SECRET: '',
		UAI_EXPECTED_ACTOR_ID: '7', UAI_OAUTH_DIR: tmp, UAI_ALLOW_WRITES: '0',
		UAI_CREATE_PROFILE: '0', UAI_ALLOW_PAGE_WRITES: '1', UAI_ALLOW_SWS_WRITES: '1' };
	await storeToken(oauthConfig(env).tokenPath, { accessToken: 'fixture-only', expiresAt: Date.now() + 60000 });
	const fixture = fileURLToPath(new URL('../fixtures/wiki-production.mjs', import.meta.url));
	const entry = fileURLToPath(new URL('../src/start.mjs', import.meta.url));
	const child = spawn(process.execPath, ['--import', fixture, entry], { env, stdio: ['pipe', 'pipe', 'pipe', 'ipc'] });
	t.after(async () => { child.kill(); await rm(tmp, { recursive: true, force: true }); });
	const events = [];
	child.on('message', (message) => events.push(message));
	const requests = new Map();
	let decision, wikiReviews = false;
	const lines = createInterface({ input: child.stdout });
	lines.on('line', (line) => {
		const response = JSON.parse(line);
		if (response.method === 'elicitation/create') {
			if (response.params.requestedSchema.properties.open) {
				assert.match(response.params.message, /OAuth/);
				assert.doesNotMatch(response.params.message, /Sophos/);
				send({ id: response.id, result: { action: 'accept', content: { open: true } } });
				return;
			}
			assert.ok(!wikiReviews, 'Der Wiki-Auftrag darf kein App-Freigabeformular öffnen.');
			assert.match(response.params.message, /^Sophos · Auftrag [1234]\n/);
			assert.ok(response.params.message.includes('Kategorie lesen'));
			send({ id: response.id, result: { action: 'accept', content: { entscheidung: decision } } });
			return;
		}
		requests.get(response.id)?.(response);
		requests.delete(response.id);
	});
	let serial = 0;
	function send(command) {
		child.stdin.write(JSON.stringify({ jsonrpc: '2.0', ...command }) + '\n');
	}
	function rpc(method, params = {}) {
		const id = ++serial;
		return new Promise((resolve) => { requests.set(id, resolve); send({ id, method, params }); });
	}
	async function tools() {
		return (await rpc('tools/list')).result.tools.map(({ name }) => name).sort();
	}
	const initialTools = ['auftrag', 'create-page', 'delete-pages', 'move-pages', 'sws-update-schema', 'uai-arbeitsstand', 'uai-auftragsstatus', 'uai-call',
		'uai-connect', 'uai-save-progress', 'uai-schreibauftrag-starten', 'uai-schreibpaket', 'uai-sws-vorschlaege-pruefen',
		'undelete-pages', 'update-page', ...swsWrites.map(({ name }) => name)].sort();
	async function call(name, args = {}) {
		return (await rpc('tools/call', { name, arguments: args })).result;
	}
	function phase(name) {
		return new Promise((resolve) => {
			const confirmation = (message) => {
				if (message.acknowledged === name) { child.off('message', confirmation); resolve(); }
			};
			child.on('message', confirmation);
			child.send({ phase: name });
		});
	}

	await rpc('initialize', { protocolVersion: '2025-11-25', capabilities: { elicitation: { form: {} } }, clientInfo: { name: 'test', version: '1' } });
	send({ method: 'notifications/initialized' });
	assert.deepEqual(await tools(), initialTools);
	const write = { title: 'Test', source: 'Testinhalt', comment: 'Test' };
	assert.ok((await call('create-page', write)).isError);
	assert.ok((await call('delete-pages', { titles: ['Test'], reason: 'Test' })).isError);
	const subject = { pageId: 42, schema: 'S11', statements: {} };
	assert.ok((await call('sws-create-subject', subject)).isError);
	const prematureProgress = await call('uai-save-progress', { task: 'Test', status: 'running', summary: '' });
	assert.ok(prematureProgress.isError);
	assert.equal(events.length, 0);
	assert.ok((await call('uai-call')).isError);
	const waiting = await call('uai-connect');
	assert.equal(waiting.structuredContent.status, 'pending');
	assert.equal(Object.hasOwn(waiting.structuredContent, 'proof'), false);
	assert.ok(events.some(({ browserOpened }) => browserOpened));
	assert.equal((await call('uai-connect')).structuredContent.status, 'pending');
	assert.deepEqual(await tools(), initialTools);
	assert.ok(events.filter(({ operation }) => operation).every(({ operation }) => operation.startsWith('connection-')));
	const waitingForDecision = call('uai-connect', { waitSeconds: 5 });
	await new Promise((resolve) => setTimeout(resolve, 75));
	await phase('active');
	const approved = (await waitingForDecision).structuredContent;
	assert.equal(approved.connected, true);
	assert.equal(approved.approval, 'new');
	assert.equal(approved.swsSearchAvailable, true);
	assert.match(approved.searchPolicy, /zum Thema der Frage passende Schema/);
	assert.match(approved.searchPolicy, /Nutze SWS und die MediaWiki-Standardsuche gemeinsam/);
	assert.match(approved.searchPolicy, /Informationsträger bestimmen/);
	assert.match(approved.searchPolicy, /tatsächlichen Wiki-Kategorien/);
	assert.match(approved.searchPolicy, /verwende strategy graph, sofern das Werkzeug sie anbietet/);
	assert.match(approved.searchPolicy, /Vollständigkeit.*Schema-Durchlauf/);
	assert.equal(approved.serverVersion, release.version);
	assert.match(approved.serverInstance, /^[0-9a-f-]{36}$/);
	assert.equal(waiting.structuredContent.serverInstance, approved.serverInstance);
	const reused = (await call('uai-connect')).structuredContent;
	assert.equal(reused.approval, 'reused');
	assert.equal(reused.swsSearchAvailable, true);
	const countRequests = () => events.filter(e => e.operation === 'connection-request').length;
	const previous = countRequests();
	assert.equal((await call('uai-connect', { fresh: true })).structuredContent.status, 'pending');
	assert.equal((await call('uai-connect', { fresh: true })).structuredContent.status, 'pending');
	assert.equal(countRequests(), previous + 1);
	assert.ok((await call('create-page', write)).isError);
	await phase('active');
	assert.equal((await call('uai-connect', { waitSeconds: 5 })).structuredContent.approval, 'new');
	assert.ok((await tools()).includes('sws-sparql-query'));
	const intro = 'Gib vor der ersten Wiki-Abfrage zu einer neuen Suchfrage in der ersten Fortschrittsmeldung kurz in eigenen Worten wieder, wie du die Frage verstanden hast.';
	const directTools = (await rpc('tools/list')).result.tools;
	const listedTools = (await call('uai-call')).structuredContent.tools;
	assert.ok(directTools.find(tool => tool.name === 'uai-call').description.startsWith(intro));
	for (const available of [directTools, listedTools]) {
		for (const name of ['search-page', 'get-category-members', 'sws-sparql-query', 'sws-query-entities']) {
			assert.ok(available.find(tool => tool.name === name).description.startsWith(intro), name);
			assert.ok(available.find(tool => tool.name === name).description.includes(approved.searchPolicy), name);
		}
		assert.ok(!available.find(tool => tool.name === 'get-page-by-id').description.includes(intro));
	}
	const schemas = await call('uai-call', { tool: 'sws-list-schemas' });
	const candidateSchema = schemas.structuredContent.data.schemas[0];
	assert.equal(candidateSchema.label, 'Wiki-Bausteine');
	const entities = await call('uai-call', { tool: 'sws-query-entities', arguments: { schema: candidateSchema.id } });
	assert.equal(entities.structuredContent.data.matches[0].pageTitle, 'Portal:Religion/Kardinäle');
	const reports = await call('uai-call', { tool: 'list-maintenance-pages', arguments: { report: 'DoubleRedirects' } });
	assert.equal(reports.structuredContent?.data?.results?.[0]?.title, 'Vorlage:Alter Name', JSON.stringify(reports));
	const uses = await call('uai-call', { tool: 'list-page-usage', arguments: { title: 'Vorlage:Alter Name', kind: 'transclusions' } });
	assert.equal(uses.structuredContent?.data?.pages?.[0]?.pageId, 42, JSON.stringify(uses));
	assert.equal((await call('get-agent-context')).structuredContent.data.actorId, 7);
	assert.equal((await call('uai-call', { tool: 'get-agent-context' })).structuredContent.data.actorId, 7);
	const namespaces = await call('get-namespace-info');
	assert.deepEqual(namespaces.structuredContent.data.namespaces, [{ id: 10, name: 'Vorlage' }]);
	const firstPages = await call('list-pages', { namespace: 10 });
	assert.equal(firstPages.structuredContent.data.pages.length, 50);
	assert.ok(firstPages.structuredContent.data.nextCursor);
	const researchStart = events.length;
	let cursor, checked = 0, withEntities = 0;
	const unverified = [], noEntities = [], noCategories = [];
	do {
		const result = await call('uai-call', {
			tool: 'list-pages',
			arguments: { namespace: 10, facts: ['categories', 'swsEntityPresence'], ...(cursor ? { continueFrom: cursor } : {}) },
		});
		assert.equal(result.isError, undefined, JSON.stringify(result));
		const batch = result.structuredContent.data;
		for (const { pageId, facts, redirect, title } of batch.pages) {
			checked++;
			if (facts.swsEntityPresence === false) noEntities.push({ pageId, title, redirect });
			if (facts.swsEntityPresence === true) withEntities++;
			if (facts.categories?.length === 0) noCategories.push(pageId);
			if (facts.categories === null || facts.swsEntityPresence === null) unverified.push(pageId);
		}
		cursor = batch.nextCursor;
	} while (cursor);
	assert.equal(checked, 4007);
	assert.equal(withEntities, 4003);
	assert.deepEqual(unverified, [14004]);
	assert.deepEqual(noCategories, [10000]);
	assert.deepEqual(noEntities, [
		{ pageId: 10000, title: 'Vorlage:Test-0', redirect: false },
		{ pageId: 14005, title: 'Vorlage:Test-4005', redirect: true },
		{ pageId: 14006, title: 'Vorlage:Test-4006/Doku', redirect: false },
	]);
	const scanEvents = events.slice(researchStart);
	assert.equal(scanEvents.filter(({ operation }) => operation === 'page-entity-presence').length, 81);
	assert.ok(scanEvents.every(({ operation }) => [null, 'connection-claim', 'page-entity-presence'].includes(operation)));
	const titledFacts = await call('get-page-facts', { titles: ['Vorlage:Test-4005', 'Vorlage:Test-4006/Doku'], facts: ['categories'] });
	assert.deepEqual(titledFacts.structuredContent.data.pages[1].facts.categories, [
		{ title: 'Kategorie:Test', hidden: true },
		{ title: 'Kategorie:Weitere', hidden: false },
	]);
	const filtered = await call('list-pages', {
		namespace: 10, where: [{ fact: 'categories', is: 'absent' }, { fact: 'swsEntityPresence', is: 'absent' }],
		result: 'count',
	});
	const { nextCursor: filteredCursor, ...counts } = filtered.structuredContent.data;
	assert.ok(filteredCursor);
	assert.deepEqual(counts, { scanned: 50, matchCount: 1, unverifiedCount: 0 });
	const uncertain = await call('get-page-facts', {
		pageIds: [14004, 14005], where: [{ fact: 'swsEntityPresence', is: 'absent' }],
	});
	assert.equal(uncertain.structuredContent.data.matchCount, 1);
	assert.equal(uncertain.structuredContent.data.unverified[0].pageId, 14004);
	assert.ok((await call('create-page', write)).isError);
	let currentOrder;
	for (const [choice, status] of [['Stoppen', 'gestoppt'], ['Freigeben', 'freigegeben']]) {
		decision = choice;
		const result = await call('auftrag', { entwurf: 'Kategorie lesen' });
		assert.ok(result.structuredContent?.id, JSON.stringify(result));
		assert.equal(result.structuredContent.name, 'Sophos · Auftrag ' + (choice === 'Stoppen' ? 1 : 2));
		assert.equal(result.structuredContent.status, status);
		currentOrder = result.structuredContent.id;
		assert.deepEqual((await call('auftrag', { id: result.structuredContent.id })).structuredContent, result.structuredContent);
	}
	assert.ok((await call('uai-call', { tool: 'sws-create-subject', arguments: subject })).isError);
	assert.equal((await call('sws-create-subject', subject)).structuredContent.data.subjectId, 'E2');
	assert.equal(events.at(-1).csrf, true);
	assert.equal(events.at(-1).connected, true);
	const view = await call('uai-call', { tool: 'swsbase-get-data-view', arguments: { pageId: 42, fields: ['FK3'] } });
	assert.deepEqual(view.structuredContent.data.subjects[0].fields, [{ name: 'FK3', effective: 'Beispiel' }]);
	assert.ok((await call('uai-call', { tool: 'create-page', arguments: write })).isError);
	assert.equal((await call('create-page', write)).structuredContent.data.revisionId, 43);
	const result = await call('uai-call', { tool: 'sws-sparql-query', arguments: { query: 'ASK WHERE {}' } });
	assert.equal(result.structuredContent.data.boolean, true);
	assert.equal(events.at(-1).connected, true);
	await phase('closed');
	const blockedRest = await call('uai-call', { tool: 'sws-sparql-query', arguments: { query: 'ASK WHERE {}' } });
	const blockedAction = await call('uai-call', { tool: 'get-agent-context' });
	const blockedList = await call('list-pages', { namespace: 10 });
	for (const result of [blockedRest, blockedAction, blockedList]) {
		assert.ok(result.isError);
		assert.match(result.content[0].text, /widerrufen oder ist abgelaufen.*uai-connect/);
	}
	const requestsBefore = events.filter(e => e.operation === 'connection-request').length;
	const expiredOrder = await call('auftrag', { id: currentOrder, aktion: 'anhalten' });
	assert.equal(expiredOrder.structuredContent.status, 'pending');
	assert.equal(expiredOrder.structuredContent.code, 'aaaaaaaa');
	const retry = await call('uai-connect');
	assert.equal(events.filter(e => e.operation === 'connection-request').length, requestsBefore + 1);
	assert.equal(retry.structuredContent.status, 'pending');
	assert.deepEqual(await tools(), initialTools);
	await phase('active');
	assert.equal((await call('uai-connect', { waitSeconds: 5 })).structuredContent.connected, true);
	decision = 'Freigeben';
	await call('auftrag', { id: currentOrder });
	const resumed = await call('auftrag', { entwurf: 'Kategorie lesen', vorlagenauftrag: true });
	assert.equal(resumed.structuredContent.status, 'freigegeben');
	assert.equal(resumed.structuredContent.name, 'Sophos · Auftrag 3');
	const plan = await call('auftrag', { id: resumed.structuredContent.id, vorlagen: [
		{ titel: 'Vorlage:Beispiel', beschreibung: 'Beispielbeschreibung.' },
	] });
	assert.ok(plan.structuredContent?.targets, JSON.stringify(plan));
	const update = { auftragsId: plan.structuredContent.id, id: 'E1', baseRevisionId: 45, fieldKeyVersion: 1,
		descriptions: { de: 'Beispielbeschreibung.' }, statements: { FQ1: { propertyType: 'select', value: ['dewiki'] } } };
	const writesBefore = () => events.filter(e => e.path === '/w/rest.php/uai/v0/subject/E1').length;
	const initial = writesBefore();
	assert.ok((await call('sws-update-subject', { ...update, id: 'E3' })).isError);
	assert.ok((await call('sws-update-subject', { ...update, statements: {} })).isError);
	assert.ok((await call('uai-call', { tool: 'sws-update-subject', arguments: update })).isError);
	assert.equal(writesBefore(), initial);
	const allowed = await call('sws-update-subject', update);
	assert.equal(allowed.structuredContent?.data?.status, 'updated', JSON.stringify(allowed));
	assert.equal((await call('auftrag', { id: update.auftragsId, aktion: 'anhalten' })).structuredContent.status, 'gestoppt');
	assert.ok((await call('sws-update-subject', update)).isError);
	assert.equal(writesBefore(), initial + 1);
	wikiReviews = true;
	await phase('wiki-reviews');
	assert.equal((await call('uai-connect', { fresh: true })).structuredContent.status, 'pending');
	await phase('active');
	assert.equal((await call('uai-connect', { waitSeconds: 5 })).structuredContent.connected, true);
	const wikiDraft = await call('auftrag', { entwurf: 'Kategorie ergänzen\n'.repeat(250), feldAenderung: {
		id: 'E1', titel: 'Vorlage:Beispiel', schema: 'S11', feld: 'FK4', propertyType: 'page',
		operation: 'hinzufuegen', value: ['Kategorie:Testkategorie3'],
	} });
	assert.equal(wikiDraft.structuredContent.status, 'ausstehend');
	assert.match(wikiDraft.content[0].text, /\[Auftrag prüfen\]\(https:\/\/test\.wiki\/wiki\/Special:UserAIOrderReview\//);
	assert.equal((await call('uai-call', { tool: 'get-agent-context' })).structuredContent.data.actorId, 7);
	assert.ok((await call('uai-call', { tool: 'get-agent-context', auftragsId: wikiDraft.structuredContent.id })).isError);
	await phase('approve-order');
	const wikiApproved = await call('auftrag', { id: wikiDraft.structuredContent.id, waitSeconds: 5 });
	assert.equal(wikiApproved.structuredContent.status, 'freigegeben');
	const detail = arguments_ => call('uai-call', { tool: 'sws-get-page-subjects',
		auftragsId: wikiDraft.structuredContent.id, ...arguments_ });
	const missingParent = await detail({ arguments: { title: 'Vorlage:Fehlende Hauptvorlage' } });
	assert.deepEqual(missingParent.structuredContent, { seitenlesefehler: {
		titel: 'Vorlage:Fehlende Hauptvorlage', schritt: 'sws-get-page-subjects', grund: 'Seite nicht gefunden.', code: 'missingtitle',
	} });
	const fallback = await detail({ arguments: { pageId: 14005 }, fallbackToEntityPresence: true });
	assert.ok(!fallback.isError);
	assert.deepEqual(fallback.structuredContent.fallback, { tool: 'get-page-facts', swsEntityPresence: false });
	assert.match(fallback.structuredContent.seitenlesefehler.grund, /fixture-detail-error/);
	assert.equal((await detail({ arguments: { title: 'Vorlage:Beispiel' } })).structuredContent.data.mainSubjectId, 'E1');
	assert.equal((await call('auftrag', { id: wikiDraft.structuredContent.id })).structuredContent.seitenabbrueche, undefined);
	const categoryUpdate = { ...update, auftragsId: wikiDraft.structuredContent.id, descriptions: {},
		statements: { ...update.statements, FK4: { propertyType: 'page', value: ['Kategorie:Testkategorie2', 'Kategorie:Testkategorie3'] } } };
	assert.ok((await call('sws-update-subject', { ...categoryUpdate, statements: {
		...categoryUpdate.statements, FK4: { propertyType: 'page', value: ['Kategorie:Testkategorie3'] },
	} })).isError);
	const categoryResult = await call('sws-update-subject', categoryUpdate);
	assert.equal(categoryResult.structuredContent?.data?.status, 'updated', JSON.stringify(categoryResult));
	const conflict = await call('sws-update-subject', { ...categoryUpdate, baseRevisionId: 44 });
	assert.equal(conflict.structuredContent?.seitenabbruch?.titel, 'Vorlage:Beispiel', JSON.stringify(conflict));
	assert.match((await call('sws-update-subject', categoryUpdate)).content[0].text, /bereits abgebrochen/);
	const missing = await call('uai-call', { tool: 'required-missing-tool', required: true,
		auftragsId: wikiDraft.structuredContent.id });
	assert.ok(missing.isError);
	assert.equal(missing.structuredContent.taskStopped, true);
	assert.equal(missing.structuredContent.tool, 'required-missing-tool');
	const beforeBlockedWrite = events.length;
	assert.deepEqual((await call('create-page', write)).structuredContent, missing.structuredContent);
	assert.equal(events.length, beforeBlockedWrite);
	assert.equal((await call('uai-connect')).structuredContent.connected, true);
	assert.equal((await call('uai-call', { tool: 'get-agent-context' })).structuredContent.data.actorId, 7);

	assert.ok((await tools()).includes('uai-save-progress'));
	const progress = { task: 'Vorlagenbereinigung', status: 'paused', summary: 'Eine Vorlage geprüft.' };
	assert.ok((await call('uai-save-progress', progress)).isError);

	const stoppedOrder = await call('auftrag', { id: wikiDraft.structuredContent.id, aktion: 'anhalten' });
	assert.equal(stoppedOrder.structuredContent.status, 'gestoppt');
	const general = await call('auftrag', { entwurf: 'Auswahl nach diesem Auftrag und Hauptkategorie ergänzen.' });
	const generalId = general.structuredContent.id;
	await phase('approve-order');
	assert.equal((await call('auftrag', { id: generalId })).structuredContent.status, 'freigegeben');
	const { auftragsId: ignored, ...originalUpdate } = update;
	const statements = {
		...originalUpdate.statements,
		FK3: { propertyType: 'page', value: ['Kategorie:Wikipedia:WikiProjekt Vorlagen'] },
		FK4: { propertyType: 'page', value: ['Kategorie:Testkategorie2'] },
	};
	const edit = { ...originalUpdate, statements };
	const changes = [
		{ werkzeug: 'sws-update-subject', argumente: edit },
		{ werkzeug: 'create-page', argumente: write },
	];
	assert.ok((await call('create-page', { ...write, auftragsId: generalId })).isError);
	const fields = await call('auftrag', { id: generalId, aenderungen: changes });
	assert.equal(fields.structuredContent?.phase, 'fields', JSON.stringify(fields));
	assert.ok((await call('sws-update-subject', { ...edit, auftragsId: generalId })).isError);
	await phase('approve-order');
	assert.equal((await call('auftrag', { id: generalId })).structuredContent.status, 'freigegeben');
	assert.ok((await call('create-page', { ...write, source: 'Abweichung', auftragsId: generalId })).isError);
	const stored = await call('uai-schreibpaket', { auftragsId: generalId, limit: 1 });
	assert.equal(stored.structuredContent?.schreibvorgänge.ausgeführt, 1, JSON.stringify(stored));
	assert.equal(stored.structuredContent.schreibvorgänge.unbestätigt, undefined);
	assert.ok((await call('sws-update-subject', { ...edit, auftragsId: generalId })).isError);
	await phase('stop-order');
	assert.ok((await call('create-page', { ...write, auftragsId: generalId })).isError);
	assert.equal((await call('auftrag', { id: generalId })).structuredContent.status, 'gestoppt');

	const compact = await call('auftrag', { entwurf: 'Die deutsche Entitätsbeschreibung ergänzen.' });
	const compactId = compact.structuredContent.id;
	await phase('approve-order');
	await call('auftrag', { id: compactId });
	const projected = await call('uai-call', { tool: 'sws-get-subject', arguments: { id: 'E1', latest: true },
		swsFelder: ['FQ1'], auftragsId: compactId });
	assert.deepEqual(Object.keys(projected.structuredContent.data.subjects.E1.statements), ['FQ1']);
	const proposal = { id: 'E1', baseRevisionId: 46, descriptions: { de: 'Kompakte Beschreibung.' } };
	const progressPacket = await call('uai-save-progress', { task: 'Test', status: 'running', summary: 'Vorschlag gespeichert.',
		paket: { liste: 'vorschlaege', offset: 0, eintraege: [proposal] } });
	assert.equal(progressPacket.isError, undefined, JSON.stringify(progressPacket));
	assert.ok((await call('auftrag', { id: compactId, swsVorschlaege: 'vorschlaege' })).isError);
	const prepared = await call('uai-sws-vorschlaege-pruefen', { auftragsId: compactId, liste: 'vorschlaege' });
	assert.deepEqual(prepared.structuredContent, { liste: 'vorschlaege', geprueft: 1, anzahl: 1, zurFreigabeGeeignet: 1, fertig: true });
	const proposalReview = await call('auftrag', { id: compactId, swsVorschlaege: 'vorschlaege' });
	assert.equal(proposalReview.structuredContent?.phase, 'fields', JSON.stringify(proposalReview));
	assert.ok((await call('uai-schreibpaket', { auftragsId: compactId })).isError);
	await phase('approve-order');
	await call('auftrag', { id: compactId });
	const writePacket = await call('uai-schreibpaket', { auftragsId: compactId });
	assert.equal(writePacket.structuredContent?.schreibvorgänge.ausgeführt, 1, JSON.stringify(writePacket));
	const orderDir = oauthConfig(env).tokenPath + '.auftraege-test.wiki-7';
	const path = join(orderDir, compactId + '.json');
	const persisted = JSON.parse(await readFile(path, 'utf8'));
	assert.deepEqual(persisted.aenderungsfreigabe[0].argumente.statements, statements);
	persisted.aenderungsfreigabe[0].ausfuehrung = 'begonnen';
	delete persisted.lastWrittenRevisions;
	await writeFile(path, JSON.stringify(persisted));
	const beforeRecovery = writesBefore();
	const abandonedOwner = '2147483647-3edd2078-e384-491d-b4f5-cbe58d0d7018';
	await symlink(abandonedOwner, join(orderDir, '.work.lock'));
	await symlink(abandonedOwner, path + '.lock');
	const recovered = await call('uai-schreibpaket', { auftragsId: compactId });
	assert.equal(recovered.structuredContent?.schreibvorgänge.ausgeführt, 1, JSON.stringify(recovered));
	assert.equal(writesBefore(), beforeRecovery);
	assert.equal((await call('auftrag', { id: compactId, aktion: 'abschliessen', bericht: 'Entität geprüft.' })).structuredContent.status, 'abgeschlossen');
	assert.equal((await call('uai-arbeitsstand', { auftragsId: compactId, feld: 'vorschlaege' })).structuredContent.anzahl, 1);
	await phase('approve-order');
	assert.equal((await call('auftrag', { id: compactId })).structuredContent.status, 'geprüft');

	const pending = await call('auftrag', { entwurf: 'Offene Warteabfrage stoppen' });
	const pendingId = pending.structuredContent.id;
	const waitingForOrder = call('auftrag', { id: pendingId, waitSeconds: 180 });
	await new Promise(resolve => setTimeout(resolve, 100));
	assert.equal((await call('auftrag', { id: pendingId, aktion: 'anhalten' })).structuredContent.status, 'gestoppt');
	assert.equal((await waitingForOrder).structuredContent.status, 'gestoppt');

	const blocked = await call('auftrag', { entwurf: 'Entitätsstatus nicht bestätigbar' });
	const blockedId = blocked.structuredContent.id;
	await phase('approve-order');
	assert.equal((await call('auftrag', { id: blockedId })).structuredContent.status, 'freigegeben');
	const unverifiedFallback = await detail({ auftragsId: blockedId, arguments: { pageId: 14004 }, fallbackToEntityPresence: true });
	assert.equal(unverifiedFallback.structuredContent.taskStopped, true);
	assert.equal(unverifiedFallback.structuredContent.fallback, undefined);
	assert.match(unverifiedFallback.structuredContent.reason, /14004.*fixture-detail-error/);
	assert.equal((await call('auftrag', { id: blockedId })).structuredContent.status, 'unterbrochen');

	await phase('without-sws');
	assert.equal((await call('uai-connect', { fresh: true })).structuredContent.status, 'pending');
	await phase('active');
	const standard = (await call('uai-connect', { waitSeconds: 5 })).structuredContent;
	assert.equal(standard.swsSearchAvailable, false);
	assert.match(standard.searchPolicy, /MediaWiki-Standardsuche/);
	const standardTools = (await call('uai-call')).structuredContent.tools;
	assert.ok(!standardTools.some(tool => tool.name === 'sws-list-schemas'));
	assert.ok(standardTools.find(tool => tool.name === 'search-page').description.includes(standard.searchPolicy));
	const standardSearch = await call('uai-call', { tool: 'search-page', arguments: { query: 'Kardinal' } });
	assert.equal(standardSearch.structuredContent.data.matches[0].title, 'Vorlage:Beispiel');
});
