import { classificationKey, projectSwsFields, swsWikitextGuide, verifySwsSet } from './sws-wikitext.mjs';
import { setImmediate as yieldTurn, setTimeout as sleep } from 'node:timers/promises';
import { isDeepStrictEqual } from 'node:util';
import { approvedChange, checkEntityChange, duplicateSwsIds, prepareChanges, maxOrderPages, maxOrderWrites, subjectValues, swsProposalsSchema, verifyEntityWrite, verifyPageWrite, verifySchemaWrite } from './order-changes.mjs';
import { schemaUpdateTool } from './sws-schema-write.mjs';
import { checkpointLimit, checkpointPacket, checkpointPage, checkpointSummary, listKey, updateCheckpoint } from './order-checkpoint.mjs';
import { resolveAppLocale } from './app-locale.mjs';
import { randomUUID } from 'node:crypto';
import { accountWorkIsActive, idPattern, readOrderSnapshot, validateReplacement, withAccountWork, withOrder } from './template-order.mjs';
import { currentOrder, holdsOrderSlot, rememberCurrentOrder } from './current-order.mjs';
import { auftrag, bannerText, draftTextWithIntro, schema as auftragSchema } from './auftrag.mjs';
import { beginOrderWork, canResumePreparation, noteResearchActivity, pausePreparation, wikiAuftrag } from './wiki-auftrag.mjs';
import { validateEntityFieldReplacement } from './entity-field-order.mjs';
import { overlappingMoves, pageBatchPreparationSchema } from './page-batches.mjs';
import { fromJsonSchema, McpServer } from '@modelcontextprotocol/server';
import { discoverDataView } from './sws-data-view.mjs';
import { discoverClassTools } from './class-tools.mjs';
import swsWriteDefinitions from './sws-write-definitions.json' with { type: 'json' };
import { BrowserLoginRequiredError } from './oauth.mjs';
import { wikiTools, wikiPageWriteTools } from './wiki-tools.mjs';
import { mcpDefinitions } from './client.mjs';
import { abortRelatedChanges, localPageReason, pageAlreadyAborted, PageIssue, recordPageIssue, settledChange } from './page-issues.mjs';
import { formatOrderReport } from './order-report.mjs';
import { batchStopReason, rateLimitCode, rateLimitNotice } from './wiki-rate-limit.mjs';

export const serverInfo = { name: 'uai-mcp-server', version: '0.4.12' };
const serverInstance = randomUUID();
const runtime = { serverVersion: serverInfo.version, serverInstance };
const runtimeLabel = 'UAI-Server ' + serverInfo.version + ' · Instanz ' + serverInstance;
const accessPolicy = 'Access this wiki exclusively through UAI. Other access paths or external sources require separate, explicit supervisor approval for the specific access. For a page-specific issue, end work on that page and continue with the others without a second pass. Record findings with auftrag.seitenabbruch unless the result already includes seitenabbruch. Stop the order for missing required tools or failures affecting the order as a whole.';
const connectionExpired = 'Die UAI-Freigabe wurde widerrufen oder ist abgelaufen. Rufe uai-connect auf, um eine neue Freigabe anzufordern.';
const searchIntro = 'Gib vor der ersten Wiki-Abfrage zu einer neuen Suchfrage in der ersten Fortschrittsmeldung kurz in eigenen Worten wieder, wie du die Frage verstanden hast.';
const swsSearchTools = ['sws-list-schemas', 'sws-get-schema', 'sws-query-entities'];
const swsSearchPolicy = [
	'Ermittle mit sws-list-schemas das zum Thema der Frage passende Schema und lies seine Felddefinitionen mit sws-get-schema. Die im Schema definierten Informationsträger bestimmen, welche Feldwerte du für die Suche und die Antwort stärker gewichtest.',
	'Wenn eine Wikiseite mit einer SWS-Tabelle die Arbeitsgrundlage vorgibt, verwende sws-read-table, sofern verfügbar. Übernimm die gespeicherten Tabellenfilter und lies die Seiten über nextCursor fort. Zusätzliche Auswahlregeln für sichtbare Spalten kannst du bei Bedarf über columnFilters eingrenzen, sofern das Werkzeug sie anbietet. Prüfe bei Bedarf die zurückgegebenen Feldwerte auf die gemeinte Bedingung.',
	'Nutze SWS und die MediaWiki-Standardsuche gemeinsam. search-page kann mit includeSnippet einen Trefferausschnitt liefern. Führe die Funde je Wiki-Seite zusammen und berücksichtige auch Funde aus nur einem Suchweg. Lies gezielt die SWS-Feldwerte bereits gefundener Seiten.',
	'Fragt der Benutzer nach einem Namen oder einer ausgeschriebenen Benennung, verwende zusätzlich sws-search-subjects mit dem Namensbegriff und, soweit bestimmt, dem passenden Schema. Gewichte einen exakten Treffer in den gespeicherten Entitätsbenennungen (labels) höher als einen bloßen Volltexttreffer. Bei einem ausdrücklich gesuchten exakten Seitentitel hat der tatsächliche Seitentitel Vorrang. Prüfe bei gleichnamigen Treffern, welches Schema und welche Seite zur Frage passen. Unterscheiden sich Entitätsbenennung und Seitentitel, zeige beide an und verwende für Links und Einbindungen den tatsächlichen Seitentitel. Bei Funktionsfragen bleiben Kurzbeschreibung und Beschreibung maßgeblich.',
	'Nutze sws-query-entities über alle Namensräume hinweg, wenn eine Feldabfrage zusätzliche Funde erschließt. Für Kandidaten aus gespeicherten Textfeldern oder der Entitätsbeschreibung verwende strategy graph, sofern das Werkzeug sie anbietet. UAI prüft diese Kandidaten an den veröffentlichten Entitäten.',
	'Graphkandidaten belegen einzelne Treffer. Wenn die Frage Vollständigkeit oder eine belastbare Aussage über fehlende Treffer verlangt, verwende den Schema-Durchlauf ab der ersten Seite und folge seinem Cursor bis zum Ende. Berücksichtige dabei unbestätigte Entitäten.',
	'Prüfe von relevanten Treffern aus mit get-page-facts die tatsächlichen Wiki-Kategorien. Nutze passende Kategorien für den Anwendungsbereich und für weitere Treffer und berücksichtige bei Bedarf Einbindungen. Kategorie und Klassenzuordnung sind Hinweise auf die Relevanz.',
	'Bei einer offenen Anwendungsfrage gib zunächst einen kurzen belegten Überblick und frage gezielt nach dem Einsatzzweck, falls er die Auswahl beeinflusst. Verwende die Standardsuche auch dann, wenn kein passendes Schema existiert oder die Entitätsabfrage leer bleibt.',
	'Für Seiteneinordnungen wie Sprachstufe verwende sws-read-classifications, sofern verfügbar. Für eine vollständige Trefferliste folge nextCursor bis zum Ende. Class-Zuordnungen sind davon unabhängig: Lies direkte Einordnungen mit class-read-assignments, Oberordnungen mit class-read-hierarchy und Untereinordnungen/Einträge mit class-read-members, sofern verfügbar. Für native Kategorien verwende get-category-members mit group und optional includeCounts (vollständige direkte Zählung, null bei unvollständiger Abfrage); bei Bedarf includeStoredCounts zum Vergleich mit den MediaWiki-Zählern; class-read-hierarchy mit type category liest Oberkategorien, class-read-members mit type category (sofern unterstützt) liest gruppierte Unterkategorien, Seiten, Dateien, lesbare direkte Anzahl und SWS-Knotenzusätze.',
	'Wenn der Suchweg geprüft werden soll, nenne die verwendeten Felder, die ausgeführte Strategie, die Zahl der geprüften Entitäten und die gemessene Zeit der Feldabfrage.',
].join(' ');
const mediaWikiSearchPolicy = 'Die SWS-Schemasuche ist in dieser Verbindung nicht verfügbar. Verwende die MediaWiki-Standardsuche (search-page).';
const searchTools = new Set([
	'search-page', 'list-pages', 'get-category-members', 'list-maintenance-pages', 'list-page-usage',
	'sws-list-schemas', 'sws-get-schema', 'sws-query-entities', 'sws-search-subjects', 'sws-read-table', 'sws-read-classifications',
	'sws-get-query-capabilities', 'sws-sparql-query', 'sws-cypher-query', 'wikibase-query',
]);
const resultLimit = 500000;
const individualPageReads = new Set(['get-page', 'get-page-by-id', 'get-page-properties', 'get-template-documentation', 'get-revision',
	'get-page-history', 'sws-get-subject', 'sws-get-page-subjects', 'swsbase-get-data-view', 'sws-get-processing-status', 'sws-read-classifications',
	'class-read-assignments', 'class-read-hierarchy', 'class-read-members']);
const swsWriteNames = new Set(swsWriteDefinitions.map(({ name }) => name));

const progressToolName = 'uai-save-progress';
const proposalValidator = fromJsonSchema(swsProposalsSchema.items);
function validateProposals(proposals) {
	if (!Array.isArray(proposals) || !proposals.length || proposals.length > swsProposalsSchema.maxItems)
		throw new Error('Die SWS-Vorschlagsliste fehlt, ist leer oder überschreitet die Auftragsgrenze.');
	return proposals;
}

function argumentKeys(schema, args, prefix = '') {
	if (!args || typeof args !== 'object' || Array.isArray(args)) return [];
	const properties = schema.properties ?? {};
	const problems = (schema.required ?? []).filter(key => !Object.hasOwn(args, key))
		.map(key => 'Erforderliches Argument fehlt: ' + prefix + key);
	for (const [key, value] of Object.entries(args)) {
		const child = Object.hasOwn(properties, key) ? properties[key] : schema.additionalProperties;
		if (child === false) problems.push('Unzulässiges Argument: ' + prefix + key);
		else if (child && typeof child === 'object') problems.push(...argumentKeys(child, value, prefix + key + '.'));
	}
	return problems;
}

function argumentProblem(schema, args, issues) {
	const keys = argumentKeys(schema, args);
	if (keys.length) return keys.join(' · ');
	return issues.map(issue =>
		[issue.path?.map(part => typeof part === 'object' ? part.key : part).join('.'), issue.message]
			.filter(Boolean).join(' · ')).join(' · ');
}

async function checkProposal(proposal, index, duplicates, report) {
	const id = typeof proposal?.id === 'string' && proposal.id.trim() ? proposal.id : undefined;
	const checked = await proposalValidator['~standard'].validate(proposal);
	if (!checked.issues && !duplicates.has(id)) return checked.value;
	const grund = checked.issues
		? proposal && typeof proposal === 'object' && !Array.isArray(proposal)
			? argumentProblem(swsProposalsSchema.items, proposal, checked.issues)
			: 'Ein SWS-Vorschlag muss als Objekt gespeichert werden.'
		: 'Mehrere Vorschläge für dieselbe Entitäts-ID. Einen gemeinsamen Vorschlag vorlegen.';
	report({ titel: id ?? 'Vorschlag ' + (index + 1), schritt: 'Vorbereitung · sws-update-subject', grund });
}

async function checkInlineProposals(proposals, report) {
	const duplicates = duplicateSwsIds(proposals);
	const valid = [];
	for (const [index, proposal] of proposals.entries()) {
		const entry = await checkProposal(proposal, index, duplicates, report);
		if (entry) valid.push(entry);
	}
	return valid;
}
const progressTool = {
	name: progressToolName,
	provider: 'userai',
	description: 'Sichere nach Recherchebeginn bestätigte Zwischenstände im offenen Auftrag. Ohne paket ersetzt fortsetzung die bisherigen Daten. Mit paket werden Fortsetzungsfelder aktualisiert und bestehende Listen erhalten. Mit paket eine Treffer- oder Vorschlagsliste ab ihrem bestätigten Offset ergänzen. Gleiches Paket kann nach Unterbrechung erneut übermittelt werden. SWS-Vorschläge als Objekte in eintraege übergeben. Mit uai-arbeitsstand gezielt abrufen. Keine Zugangsdaten speichern.',
	annotations: { title: 'UAI-Arbeitsstand speichern', readOnlyHint: false, destructiveHint: false },
	inputSchema: {
		type: 'object',
		additionalProperties: false,
		required: ['task', 'status', 'summary'],
		properties: {
			task: { type: 'string', minLength: 1, maxLength: 120 },
			status: { type: 'string', enum: ['running', 'paused', 'completed'] },
			summary: { type: 'string', maxLength: 480 },
			fortsetzung: { type: 'object', additionalProperties: true, description: 'Daten zur Fortsetzung der Recherche unter derselben Auftrags-ID, maximal 256 KiB.' },
			paket: checkpointPacket,
		},
	},
};

export async function connectToWiki(client, { allowPageWrites = false, allowSwsWrites = false, expectedActorId, fileDirectory } = {}) {
	const catalog = await client.loadCatalog();
	const context = await client.invoke(catalog, 'get-agent-context');
	if (!Number.isSafeInteger(context?.actorId) || context.actorId < 1 ||
		context.catalogVersion !== catalog.version ||
		(expectedActorId !== undefined && context.actorId !== expectedActorId)) {
		throw new Error('The wiki did not confirm an authenticated UAI catalog session.');
	}
	const caps = catalog.tools.some(({ name }) => name === 'sws-get-query-capabilities')
		? await client.invoke(catalog, 'sws-get-query-capabilities')
		: undefined;
	const configuredTools = new Set(catalog.tools.filter((tool) =>
		!tool.calls.some(({ backend }) => backend && caps?.[backend] === 'not-configured'),
	).map(({ name }) => name));
	const definitions = mcpDefinitions(catalog)
		.filter(({ name, annotations }) => configuredTools.has(name) &&
			(annotations?.readOnlyHint === true || (allowSwsWrites && swsWriteNames.has(name))))
		.map((tool) => ({ ...tool, provider: 'userai', invoke: (args) => client.invoke(catalog, tool.name, args) }));
	const dataView = catalog.tools.some(({ name }) => name === 'sws-get-schema')
		? await discoverDataView(client.coreAction)
		: [];
	if (context.progressEnabled === true) {
		const calls = new Map();
		for (const name of ['next-order-number', 'save-progress', 'clear-reviewed-report']) {
			const tool = catalog.tools.find(entry => entry.name === name);
			const call = tool?.calls.find(entry => entry.transport === 'action' && entry.operation === name);
			if (!call || tool.annotations?.readOnlyHint !== false)
				throw new Error('UAI-Extension: Im Werkzeugkatalog fehlt die Auftragsoperation ' + name);
			calls.set(name, call);
		}
		const invokeWorkflow = (name, args = {}) => {
			const call = calls.get(name);
			const parameters = Object.fromEntries(Object.entries(call.parameters).filter(([, key]) =>
				args[key] !== undefined).map(([parameter, key]) => [parameter, args[key]]));
			return client.coreAction({ ...parameters, action: catalog.actionModule, operation: call.operation });
		};
		definitions.push({
			...progressTool,
			review: context.wikiOrderReview === true
				? wikiReviewOperations(client, catalog.actionModule, context.orderDraftIntro === true)
				: undefined,
			allocate: async () => {
				const response = await invokeWorkflow('next-order-number');
				const data = response.userai;
				if (data?.version !== 1 || !Number.isSafeInteger(data.number) || data.number < 1 || !data.user?.trim()) {
					throw new Error('UAI hat die Auftragsnummer nicht bestätigt.');
				}
				return data;
			},
			clearReport: async (task, reporttoken, summary) => {
				const result = await invokeWorkflow('clear-reviewed-report', { task, reporttoken, summary });
				if (result.userai?.version !== 1 || typeof result.userai.cleared !== 'boolean')
					throw new Error('Berichtsprüfung vom Wiki nicht bestätigt.');
				return result.userai.cleared;
			},
			invoke: async ({ task, status, summary, reporttoken }) => {
				const response = await invokeWorkflow('save-progress', { task, status, summary, reporttoken });
				if (response.userai?.version !== 1 || !Number.isSafeInteger(response.userai.updatedAt)) {
					throw new Error('UAI did not confirm the saved progress.');
				}
				return response.userai;
			},
		});
	}
	const checkPageEntities = context.namespaceEntityScan === true
		? async pageIds => {
			const response = await client.coreAction({
				action: catalog.actionModule, operation: 'page-entity-presence', entitypageids: pageIds.join('|'),
			});
			if (response.userai?.version !== 1 || typeof response.userai.data !== 'string')
				throw new Error('The wiki did not confirm the page entity check.');
			return JSON.parse(response.userai.data);
		}
		: undefined;
	const classTools = await discoverClassTools(client.coreAction).catch(() => {
		// Optional discovery must never make the other tools unusable.
		console.error('UAI: Class-Werkzeugerkennung nicht verfügbar.');
		return [];
	});
	return [...definitions, ...dataView, ...classTools, ...wikiTools(client.coreAction, {
		allowPageWrites, actorId: context.actorId, fileDirectory, fetchFile: client.download, checkPageEntities,
		defaultSearchNamespaces: Array.isArray(context.searchNamespaces)
			? context.searchNamespaces.filter(ns => Number.isSafeInteger(ns) && ns >= 0)
			: undefined,
	})];
}

function wikiReviewOperations(client, actionModule, localizedDraftIntro) {
	const call = async (operation, args) => {
		const { userai } = await client.coreAction({ action: actionModule, operation, ...args });
		if (userai?.version !== 1 || !['pending', 'approved', 'stopped', 'expired', 'closed', 'blocked'].includes(userai.status))
			throw new Error('Das Wiki hat den Stand der Auftragsprüfung nicht bestätigt.');
		return userai;
	};
	return {
		create: async (id, task, reviewphase, reviewtext, reason) => {
			const args = { id, task, reviewphase, reviewtext };
			if (reviewphase === 'draft') {
				if (!localizedDraftIntro) args.reviewtext = draftTextWithIntro(reviewtext, reason);
				else if (reason) args.reviewdraftreason = reason;
			}
			const reply = await call('order-review-create', args);
			if (reply.status === 'blocked' && (typeof reply.task !== 'string' || !reply.task))
				throw new Error('Das Wiki hat den laufenden Auftrag nicht angegeben.');
			if (typeof reply.approvalUrl !== 'string' || (reply.status === 'pending' && reviewphase !== 'report' && !Number.isSafeInteger(reply.expiresAt)))
				throw new Error('Das Wiki hat keinen Freigabelink geliefert.');
			return reply;
		},
		status: id => call('order-review-status', { id }),
		stop: id => call('order-review-stop', { id }),
	};
}

export async function invokeTool(tool, args, writeTarget, project) {
	try {
		const raw = await tool.invoke(args);
		const data = project ? project(raw) : raw;
		const payload = { provider: tool.provider, data: data ?? null };
		const text = JSON.stringify(payload);
		const bytes = Buffer.byteLength(text);
		if (bytes > resultLimit) {
			const reason = 'Die Wiki-Antwort umfasst ' + bytes + ' Byte bei einem UAI-Limit von ' + resultLimit + ' Byte.';
			const title = args.title ?? data?.title ?? args.documentationTitle ??
				(tool.name === 'get-template-documentation' ? args.template + (args.template.endsWith('/Doku') ? '' : '/Doku') : undefined) ??
				(args.pageId ? 'Seiten-ID ' + args.pageId : args.revisionId ? 'Revision ' + args.revisionId : args.id ?? args.entity);
			if (individualPageReads.has(tool.name) && title)
				return pageIssueResult({ titel: title, url: data?.title === title ? data.url : undefined,
					schritt: tool.name, grund: reason }, { bytes, limit: resultLimit });
			if (writeTarget)
				return pageIssueResult({ ...writeTarget, grund: 'Speicherstand unbestätigt. ' + reason }, { bytes, limit: resultLimit });
			return stoppedResult(tool.name, reason);
		}
		return { structuredContent: payload, content: [{ type: 'text', text }] };
	} catch (error) {
		if (error?.code === rateLimitCode) return stoppedResult(tool.name, rateLimitNotice(tool.name));
		if (error instanceof BrowserLoginRequiredError || error?.code === 'mwoauth-invalid-authorization') {
			return errorResult(new BrowserLoginRequiredError().message);
		}
		if (error?.code === 'userai-connection-required' ||
			(error?.status === 403 && error.message === 'User AI connection approval required.')) {
			return errorResult(connectionExpired);
		}
		const conflict = error?.status === 409 || ['editconflict', 'articleexists', 'pagedeleted'].includes(error?.code);
		const local = writeTarget && localPageReason(error);
		if (local) return pageIssueResult({ ...writeTarget, grund: local });
		if (tool.name === 'sws-get-page-subjects' && ['missingtitle', 'invalidtitle', 'nosuchpageid'].includes(error?.code)) {
			return pageReadIssue(tool, args, 'Seite nicht gefunden.', { code: error.code });
		}
		const denied = error?.status === 403 || ['userai-denied', 'readapidenied', 'permissiondenied', 'protectedpage', 'cantcreate', 'badtoken', 'specialpage-cantexecute'].includes(error?.code);
		if (!conflict && !denied && ![400, 404, 422].includes(error?.status)) {
			const status = Number.isInteger(error?.status) ? ' (HTTP ' + error.status + ')' : '';
			const code = typeof error?.code === 'string' && /^[\w.-]{1,80}$/.test(error.code) ? error.code : undefined;
			const target = tool.name === 'sws-get-page-subjects' ? pageReadTarget(args) : undefined;
			const context = [target, code].filter(Boolean).join(' · ');
			return stoppedResult(tool.name, 'Der Wiki-Aufruf ist technisch fehlgeschlagen' + status +
				(context ? ' (' + context + ')' : '') + '.');
		}
		return errorResult(conflict
			? 'The wiki reported an edit conflict. Read the current revision before retrying.'
			: denied
				? 'Access was denied for the authenticated wiki account.'
				: error?.status === 404
					? 'The wiki page or revision was not found.'
					: 'The wiki request failed. Check the wiki, arguments and account permissions.');
	}
}

export function createSessionServer({ wiki, reconnect, verifyConnection, orderDirectory, allowPageWrites = false, allowSwsWrites = false, fileDirectory }) {
	const server = new McpServer(serverInfo, { capabilities: { tools: { listChanged: true } } });
	let connected = false;
	let pending;
	let halted;
	let writeRun;
	let order, changingOrder = false, calls = 0;
	server.server.onclose = () => writeRun?.controller.abort();
	const gate = () => halted || (changingOrder || order?.status !== 'freigegeben'
		? errorResult('Zuerst Auftrag vorlegen und die Freigabe bestätigen. Konkrete Änderungen anschließend zur Freigabe vorlegen.') : null);
	const notify = (task, status, summary, reporttoken) =>
		writeTools.get(progressToolName).tool.invoke({ task, status, summary, reporttoken });
	const halt = async result => {
		halted = result;
		if (order?.status === 'freigegeben') {
			await withOrder(orderDirectory, order.id, async (record, save) => {
				record.status = 'unterbrochen';
				record.grund = bannerText(result.content[0].text);
				await save();
				order = record;
			});
			await notify(order.name, 'paused', bannerText(result.content[0].text));
		}
		return result;
	};
	const runExclusive = async action => {
		if (calls || changingOrder) return errorResult('Ein UAI-Arbeitsaufruf läuft bereits.');
		calls++;
		try {
			return await withAccountWork(orderDirectory, async owner => {
				if (order) {
					const current = await currentOrder(orderDirectory);
					if (current?.id === order.id) order = current;
					else {
						order = undefined;
						halted = undefined;
					}
				}
				return action(owner);
			});
		}
		catch (error) { return approvalError(error); }
		finally { calls--; }
	};
	const runTool = async (tool, args, isProgress = false, fallbackToEntityPresence = false, project) => {
		const blocked = gate();
		if (blocked) return blocked;
		try {
			const current = order;
			if (!await requireDraftApproval(current)) return errorResult('Die Auftragsfreigabe ist nicht mehr gültig.');
			if (order !== current || gate()) return errorResult('Auftragsstatus hat sich geändert. Erneut abrufen.');
			const invoke = async (record, save) => {
				if (record.status !== 'freigegeben') return errorResult('Auftrag ist nicht zur Bearbeitung freigegeben.');
				if (!isProgress && record.sequential && record.aenderungsfreigabe?.some(plan => !settledChange(plan)))
					return errorResult('Die freigegebene Änderungsliste zuerst vollständig abarbeiten. UAI prüft SWS-Speicherungen intern.');
				if (!isProgress && save) await noteResearchActivity(record, save, notify);
				const { fortsetzung, paket, ...toolArgs } = isProgress ? args : {};
				if (isProgress && save && (!record.arbeitsphaseBegonnen || record.aenderungsfreigabe?.some(plan => !settledChange(plan))))
					return errorResult('Einen Recherchezwischenstand erst nach Beginn der Recherche und außerhalb der Speicherung melden.');
				if (isProgress && save) {
					const now = Date.now();
					const previous = record.rechercheStand?.daten;
					const data = updateCheckpoint(previous, fortsetzung, paket);
					const preparedList = record.swsVorbereitung?.liste;
					if (preparedList && !isDeepStrictEqual(previous?.[preparedList], data[preparedList])) delete record.swsVorbereitung;
					record.letzteAktivitaet = now;
					record.rechercheZwischenstand = args.summary.trim();
					record.rechercheStand = {
						zeitpunkt: now,
						zusammenfassung: record.rechercheZwischenstand,
						daten: data,
					};
					await save();
				}
				const result = await readWithFallback(tool, isProgress ? toolArgs : args, fallbackToEntityPresence, project);
				if (isProgress && save && !result.isError) {
					record.rechercheGemeldet = Date.now();
					await save();
				}
				if (save && result.structuredContent?.seitenabbruch) {
					recordPageIssue(record, result.structuredContent.seitenabbruch);
					await save();
				}
				return result;
			};
			const result = current.sequential ? await withOrder(orderDirectory, current.id, invoke) : await invoke(current);
			return result.structuredContent?.taskStopped === true ? await halt(result) : result;
		} catch (error) {
			return approvalError(error);
		}
	};
	const readWithFallback = async (tool, args, fallbackToEntityPresence, project) => {
		const result = await invokeTool(tool, args, undefined, project);
		if (!fallbackToEntityPresence || !result.structuredContent?.taskStopped) return result;
		const factsTool = readTools.get('get-page-facts')?.tool;
		if (!factsTool?.inputSchema.properties.facts?.items?.enum?.includes('swsEntityPresence')) return result;
		const page = args.pageId === undefined ? { titles: [args.title] } : { pageIds: [args.pageId] };
		const check = await invokeTool(factsTool, { ...page, facts: ['swsEntityPresence'] });
		const pages = check.structuredContent?.data?.pages;
		const presence = pages?.length === 1 ? pages[0].facts?.swsEntityPresence : undefined;
		if (typeof presence !== 'boolean') return result;
		return pageReadIssue(tool, args, result.structuredContent.reason, { swsEntityPresence: presence });
	};
	const checkReadConnection = async () => {
		if (!connected) return errorResult('Das Wiki ist noch nicht verbunden. Rufe zuerst uai-connect auf.');
		if (!await verifyConnection()) return errorResult(connectionExpired);
		return null;
	};

	const readTools = new Map();
	const writeTools = new Map();
	const hasSwsSearch = names => swsSearchTools.every(name => names.has(name));

	const read = (name, args) => {
		const entry = readTools.get(name);
		if (!entry) throw new Error('Benötigtes Lesewerkzeug fehlt: ' + name);
		return entry.tool.invoke(args);
	};
	const registered = [];
	const clearTools = () => {
		for (const tool of registered.splice(0)) tool.remove();
		readTools.clear();
		writeTools.clear();
		connected = false;
	};

	const registerWiki = (definitions) => {
		const readableNames = new Set(definitions.filter(tool => tool.annotations.readOnlyHint === true).map(tool => tool.name));
		const searchPolicy = hasSwsSearch(readableNames) ? swsSearchPolicy : mediaWikiSearchPolicy;
		for (const definition of definitions) {
			const { name, annotations } = definition;
			const tool = annotations.readOnlyHint && searchTools.has(name)
				? { ...definition, description: searchIntro + ' ' + searchPolicy + ' ' + (definition.description ?? '') }
				: definition;
			const { description } = tool;
			if (annotations.readOnlyHint !== true) {
				writeTools.set(name, { tool, inputSchema: fromJsonSchema(tool.inputSchema) });
				continue;
			}
			const inputSchema = fromJsonSchema(tool.inputSchema);
			registered.push(server.registerTool(name, { description, annotations, inputSchema }, (args) => runExclusive(async () => {
				const blocked = await checkReadConnection();
				return blocked ?? invokeTool(tool, args);
			})));
			if (annotations.readOnlyHint === true) readTools.set(name, { tool, inputSchema });
		}
		connected = true;
	};

	const orderServices = (progress, context) => ({
		directory: orderDirectory, allocate: progress.allocate,
		rememberOrder: id => rememberCurrentOrder(orderDirectory, id),
		read, validateWrite, verifyApproval, clearReport: progress.clearReport, validateProposals, checkInlineProposals,
		notify: (task, status, summary, reporttoken) => progress.invoke({ task, status, summary, reporttoken }),
		ask: context && (params => context.mcpReq.elicitInput(params)), review: progress.review,
		signal: context?.mcpReq.signal,
	});
	const processOrderCall = async (args, context) => {
		if (args.aktion === 'anhalten' && args.id === writeRun?.id) {
			const running = writeRun;
			running.controller.abort();
			await running.done;
		}
		if (changingOrder || calls) return errorResult('Auftragsvorgang läuft. Bitte erneut versuchen.');
		changingOrder = true;
		try {
			return await withAccountWork(orderDirectory, async () => {
				if (!connected) {
					const connection = await connect(0, context);
					if (!connection.structuredContent?.connected) return connection;
				}
				const progress = writeTools.get(progressToolName)?.tool;
				if (!progress) return errorResult('Auftrag benötigt eine aktive UAI-Verbindung mit Banner.');
				try {
					if ((args.feldAenderung || args.aenderungen || args.swsVorschlaege || args.seitenabbruch || args.ausgesparteListe !== undefined) && !progress.review)
						return errorResult('Feld- und Änderungsfreigaben sowie Seitenabbruchmeldungen benötigen die Wiki-Auftragsfreigabe.');
					const processOrder = progress.review ? wikiAuftrag : auftrag;
					const current = await currentOrder(orderDirectory);
					const requestedDraft = Boolean(args.entwurf);
					const otherOrder = current && args.id && args.id !== current.id;
					const statusOnly = !args.aktion && !args.vorlagen && !args.aenderungen && !args.swsVorschlaege && !args.seitenabbruch;
					if (otherOrder && (statusOnly || args.aktion === 'pruefen')) {
						const previous = await withOrder(orderDirectory, args.id, record => record);
						return dataResult(orderStatus(previous));
					}
					if (otherOrder) return errorResult('Dieser Auftrag ist nicht der aktuelle Auftrag des Kontos.');
					const occupied = holdsOrderSlot(current);
					if ((requestedDraft && occupied) || (!requestedDraft && !args.id)) {
						if (!current) return errorResult('Es gibt noch keinen Auftrag für dieses Konto.');
						args = { id: current.id };
					}
					const record = await processOrder(args, orderServices(progress, context));
					if (order?.id !== record.id || (args.aktion === 'fortsetzen' && record.status === 'freigegeben')) halted = undefined;
					order = record;
					const held = requestedDraft && occupied ? {
						neuerAuftragAngelegt: false,
						hinweis: current.name + ' war bereits offen. ' + (record.review?.phase === 'report'
							? 'Den Abschlussbericht zuerst bestätigen oder zurückstellen.'
							: holdsOrderSlot(record) ? 'Diesen Auftrag zuerst abschließen oder anhalten.'
								: 'Der Auftrag ist jetzt beendet. Einen neuen Entwurf separat vorlegen.'),
					} : {};
					if (record.review?.approvalUrl) {
						const { id, name, status, review: { approvalUrl, expiresAt, phase } } = record;
						return { structuredContent: { id, name, status, approvalUrl, expiresAt, phase, ...preparationIssues(record), ...held }, content: [{
							type: 'text',
							text: (held.hinweis ? held.hinweis + '\n' : '') + name + ' · [' + (phase === 'report' ? 'Abschlussbericht prüfen' : 'Auftrag prüfen') + '](' + approvalUrl + ')\nDie Entscheidung steht aus. Unter derselben ID erneut abfragen. Auftrags-ID: ' + id,
						}, ...preparationIssueContent(record)] };
					}
					const status = { ...(record.sequential ? orderStatus(record) : record), ...held };
					const details = status.naechsterSchritt?.hinweis;
					return { structuredContent: status, content: [{ type: 'text', text: JSON.stringify(status) },
						...(details ? [{ type: 'text', text: details }] : [])] };
				} catch (error) {
					if (error.code === 'userai-connection-required' || error.cause?.code === 'userai-connection-required') {
						const connection = await connect(0, context);
						if (connection.isError) return connection;
						const orderId = error.orderId ?? args.id;
						connection.content.push({ type: 'text', text: orderId
							? 'Nach der Verbindung den gespeicherten Auftrag unter derselben ID abrufen: ' + orderId
							: 'Nach der Verbindungsfreigabe den ursprünglichen Auftrag erneut vorlegen.' });
						return connection;
					}
					if (error.code === 'userai-order-in-progress') {
						return { structuredContent: { neuerAuftragAngelegt: false, laufenderAuftrag: error.task,
							pruefLink: error.approvalUrl }, content: [{
							type: 'text', text: error.message + ' [Laufenden Auftrag ansehen](' + error.approvalUrl + ')',
						}] };
					}
					if (args.id && order?.id === args.id)
						order = await auftrag({ id: args.id }, { directory: orderDirectory });
					return errorResult(error.orderId
						? error.message + ' Gespeicherten Auftrag unter derselben ID erneut abrufen: ' + error.orderId
						: error.message);
				}
			});
		} catch (error) {
			return approvalError(error);
		} finally {
			changingOrder = false;
		}
	};
	server.registerTool('auftrag', {
		description: 'Für gewünschte Wiki-Änderungen einen Entwurf aus dem aktuellen Auftrag erstellen. Reine Such- und Leseanfragen nach der Verbindungsfreigabe direkt über die Lesewerkzeuge beantworten. Klarstellungen und Ergänzungen des Auftraggebers zu diesem Auftrag einbeziehen. Vorgaben aus früheren Aufträgen nur übernehmen, soweit der Auftraggeber ausdrücklich auf sie verweist. Vor dem Vorlegen prüfen, ob jede Auswahlregel, jeder Ausschluss und jede verlangte Änderung aus dem aktuellen Auftrag folgt oder als Abweichung für die Machbarkeit begründet ist. Vor der Auftragsbestätigung prüfen, wie das beabsichtigte Ergebnis mit den verfügbaren UAI-Werkzeugen und Freigaben erreichbar ist. Geeignete Abfragen und Werkzeuge innerhalb der Vorgaben frei wählen. Ist der verlangte Ablauf nicht durchführbar, eine durchführbare Fassung für dasselbe Ziel als Entwurf mit begruendungDerAbweichung vorlegen. Die Begründung nennt die geänderten Vorgaben und den Grund. UAI zeigt sie vor dem angepassten Entwurf an. Bei unverändertem Auftrag die Begründung weglassen. Falls keine durchführbare Fassung für das beabsichtigte Ergebnis möglich ist, das Hindernis im Chat begründen. Den vollständigen Auftrag einschließlich Auswahlregeln, Umfang und Ergebnis vorlegen. Ohne Argumente den aktuellen Auftrag dieses Kontos abrufen. Solange ein Auftrag offen ist, legt UAI keinen weiteren an. Bei neuerAuftragAngelegt=false gehört die Antwort zum bisherigen Auftrag. Diesen zuerst abschließen oder nach Anweisung des Auftraggebers anhalten. Nach einer Freigabe entscheidung, phase und naechsterSchritt aus uai-auftragsstatus auswerten. Bei entscheidung=approved und naechsterSchritt sofort gemäß dessen aktion fortfahren, auch wenn status noch ausstehend oder feldfreigabe-ausstehend lautet. Bei entscheidung=pending dieselbe ID mit uai-auftragsstatus und waitSeconds: 10 erneut lesen (außer Abschlussbericht). Ablehnung, Rückstellung und technischen Halt beachten. Eine Freigabe ist ein Zwischenschritt. Im selben Turn die Recherche mit uai-call und derselben auftragsId beginnen oder die bereits freigegebenen Schreibvorgänge abarbeiten. Keine weitere Startfreigabe einholen. Nach Chat-Unterbrechung den Stand mit uai-auftragsstatus und derselben ID abrufen. Einen laufenden Schreibauftrag weiter lesend beobachten. Technischen Halt oder Stornierung beachten. Bestätigte Treffer und Vorschläge mit uai-save-progress paketweise sichern und mit uai-arbeitsstand ausschnittsweise abrufen. Für SWS-Benennungen, Feld- und Beschreibungsänderungen kompakte swsVorschlaege nutzen. Die Vorschläge in paket.eintraege als Objekte speichern. Benennung als label und Feldänderungen unter felder übergeben. Das Schema ergibt sich aus der Entität. Eine vor der Schreibfreigabe unterbrochene Vorbereitung mit fortsetzen unter derselben ID wieder aufnehmen. Gespeicherte Vorschläge mit uai-sws-vorschlaege-pruefen paketweise vorbereiten, danach unter derselben ID mit ihrem Listennamen gemeinsam zur Schreibfreigabe vorlegen. Für allgemeine Schreibvorgänge aenderungen verwenden. Lösch-, Verschiebe- und Wiederherstellungspakete enthalten maximal 100 Einträge je Werkzeugaufruf. Größere Listen in aenderungen werden vor der gemeinsamen Freigabe automatisch in 100er-Pakete unterteilt. Höchstens ' + maxOrderPages.toLocaleString('de-DE') + ' verschiedene von Änderungen betroffene Seitentitel und ' + maxOrderWrites.toLocaleString('de-DE') + ' Schreibvorgänge je Änderungsauftrag. Bei Verschiebungen zählen Quell- und Zieltitel jeweils als ein betroffener Titel; die Verschiebung zählt als ein Schreibvorgang. Gelesene Seiten zählen zu keiner dieser Grenzen. Recherche und freigegebene Schreibvorgänge der Reihe nach ausführen. UAI liest SWS-Aktualisierungen und Wikitextänderungen nach dem Speichern zurück und vergleicht sie mit den freigegebenen Werten. Jeder Eintrag enthält werkzeug und argumente ohne auftragsId. Freigabelink einmalig als kurzen Textlink anzeigen, keine grafischen Bestätigungsfelder erzeugen; anschließend die Entscheidung mit uai-auftragsstatus und derselben ID lesend abrufen. Nach Wiki-Schreibfreigabe für allgemeine Aufträge genau einmal uai-schreibauftrag-starten mit der auftragsId aufrufen. Danach uai-auftragsstatus bis zum Abschluss oder einem technischen Halt lesen. Der Server führt freigegebene Einzel- und Sammelvorgänge aus, prüft sie und legt den Abschlussbericht vor. Bei einem Hindernis einer einzelnen Seite diese abbrechen und mit der nächsten fortfahren. Eigene Feststellungen mit seitenabbruch unter derselben ID erfassen. Vom Server gemeldete Seitenabbrüche sind bereits erfasst. Kein zweiter Durchlauf. anhalten stoppt einen offenen Auftrag. Vor dem Abschluss Rechercheaussparungen als Arbeitsliste mit titel und grund sichern. Beim Start des Schreibauftrags gegebenenfalls ausgesparteListe und einen kurzen Berichtszusatz mitgeben. Bei Aufträgen ohne Schreibauftrag abschliessen mit einer kurzen Zusammenfassung in bericht verwenden. UAI ergänzt die bestätigten Änderungen, ausgesparte oder abgebrochene Fälle und unbestätigte Rücklesungen im vollständigen Bericht zur Abschlussprüfung. Der Berichtslink bleibt nach der Bestätigung abrufbar. Mit id oder pruefen den Abschlussbericht eines Auftrags wiederfinden.',
		annotations: { title: 'Auftrag', readOnlyHint: false, destructiveHint: false },
		inputSchema: fromJsonSchema(auftragSchema),
	}, async ({ waitSeconds, ...args }, context) => {
		if (args.begruendungDerAbweichung !== undefined &&
			(args.id || !args.entwurf?.trim() || !args.begruendungDerAbweichung.trim()))
			return errorResult('Eine Begründung gehört zu einem neuen angepassten Auftragsentwurf und darf nicht leer sein.');
		if (waitSeconds === undefined) return processOrderCall(args, context);
		if (!args.id || Object.keys(args).length !== 1)
			return errorResult('Warteabfrage nur mit Auftrags-ID angeben.');
		const deadline = Date.now() + waitSeconds * 1000;
		while (true) {
			const result = await processOrderCall(args, context);
			const remaining = deadline - Date.now();
			if (remaining <= 0 || !result.structuredContent?.approvalUrl) return result;
			await sleep(Math.min(2000, remaining), undefined, { signal: context.mcpReq.signal });
		}
	});

	server.registerTool(progressToolName, {
		description: progressTool.description,
		annotations: progressTool.annotations,
		inputSchema: fromJsonSchema(progressTool.inputSchema),
	}, async (args) => {
		const blocked = gate();
		if (blocked) return blocked;
		if (args.status !== 'running') return errorResult('Zum Anhalten oder Abschließen auftrag verwenden.');
		args = { ...args, task: order.name };
		const active = writeTools.get(progressToolName);
		if (!active) return errorResult(connected
			? 'Das Wiki unterstützt keine UAI-Statusmeldungen.'
			: 'Das Wiki ist noch nicht verbunden. Rufe zuerst uai-connect auf.');
		if (!args.task.trim() || Buffer.byteLength(args.task.trim()) > 120 || Buffer.byteLength(args.summary.trim()) > 480) {
			return errorResult('Die UAI-Statusmeldung ist ungültig oder zu lang.');
		}
		if (args.fortsetzung && Buffer.byteLength(JSON.stringify(args.fortsetzung)) > checkpointLimit)
			return errorResult('Der Recherchezwischenstand überschreitet 256 KiB.');
		if (args.paket && Buffer.byteLength(JSON.stringify(args.paket)) > checkpointLimit)
			return errorResult('Das Arbeitslistenpaket überschreitet 256 KiB.');
		return runExclusive(() => runTool(active.tool, args, true));
	});

	server.registerTool('uai-arbeitsstand', {
		description: 'Gespeicherten Arbeitsstand eines offenen oder abgeschlossenen Auftrags im eigenen Wiki-Konto abrufen. Ohne feld nur Zusammenfassung und Listengrößen, mit feld und offset ein begrenztes Paket oder einen einzelnen Wert abrufen.',
		annotations: { title: 'UAI-Arbeitsstand abrufen', readOnlyHint: true },
		inputSchema: fromJsonSchema({
			type: 'object', additionalProperties: false, required: ['auftragsId'],
			properties: { auftragsId: { type: 'string', pattern: idPattern }, feld: listKey,
				offset: { type: 'integer', minimum: 0 }, limit: { type: 'integer', minimum: 1, maximum: 100 } },
		}),
	}, ({ auftragsId, feld, offset = 0, limit = 50 }) => runExclusive(async () => {
		const blocked = await checkReadConnection();
		if (blocked) return blocked;
		return withOrder(orderDirectory, auftragsId, record => dataResult(feld
			? checkpointPage(record.rechercheStand, feld, offset, limit)
			: { id: record.id, name: record.name, zwischenstand: checkpointSummary(record.rechercheStand) }));
	}));

	const offeredWrites = [
		...(allowPageWrites ? wikiPageWriteTools(undefined, undefined, undefined, Boolean(fileDirectory)) : []),
		...(allowSwsWrites ? swsWriteDefinitions : []),
	];
	const validateWrite = async (name, args, { prepareBatch = false } = {}) => {
		const active = writeTools.get(name);
		if (name === progressToolName || !active) throw new Error('Schreibwerkzeug nicht verfügbar: ' + name);
		if (Object.hasOwn(args, 'auftragsId')) throw new PageIssue('Unzulässiges Argument: auftragsId. Die Auftrags-ID gehört zur Änderungsfreigabe.');
		const schema = prepareBatch ? pageBatchPreparationSchema(name, active.tool.inputSchema, args, maxOrderWrites) : active.tool.inputSchema;
		const oversized = schema !== active.tool.inputSchema;
		const validator = oversized ? fromJsonSchema(schema) : active.inputSchema;
		const validated = await validator['~standard'].validate(args);
		if (validated.issues) throw new PageIssue('Ungültige Argumente für Schreibwerkzeug: ' + name +
			' · ' + argumentProblem(schema, args, validated.issues));
		if (oversized && name === 'move-pages' && overlappingMoves(validated.value.moves))
			throw new PageIssue('Überlappende Verschiebungen.');
		const pairs = validated.value.swsSetCheck?.pairs;
		if (pairs && new Set(pairs.map(classificationKey)).size !== pairs.length)
			throw new PageIssue('Jedes Einordnungspaar in swsSetCheck nur einmal angeben.');
		const fields = validated.value.swsSetCheck?.fields;
		if (fields && new Set(fields.map(({ field }) => field)).size !== fields.length)
			throw new PageIssue('Jeden SWS-Feldschlüssel in swsSetCheck nur einmal angeben.');
		return validated.value;
	};
	const approvalIsValid = async (record, phase) => {
		const ids = record.freigabeIds ?? [];
		const id = phase === 'draft' ? record.entwurfsfreigabeId ?? ids[0] :
			record.paketfreigabeId ?? (ids.length > 1 ? ids.at(-1) : undefined);
		if (!id) return true;
		const decision = await writeTools.get(progressToolName).tool.review.status(id);
		return decision.status === 'approved' && !decision.feedback;
	};
	const verifyApproval = async (record, save, phase) => {
		if (await approvalIsValid(record, phase)) return true;
		const summary = phase === 'draft' ? 'Auftragsfreigabe ist nicht mehr gültig.' : 'Paketfreigabe ist nicht mehr gültig.';
		await notify(record.name, 'stopped', summary);
		record.status = 'gestoppt';
		delete record.review;
		delete record.candidates;
		delete record.selection;
		await save();
		order = record;
		return false;
	};
	const requireDraftApproval = async current => {
		if (await approvalIsValid(current, 'draft')) return true;
		return withOrder(orderDirectory, current.id, (record, save) =>
			record.status === 'freigegeben' && verifyApproval(record, save, 'draft'));
	};
	server.registerTool('uai-sws-vorschlaege-pruefen', {
		description: 'Bereitet das nächste Paket einer mit uai-save-progress gespeicherten SWS-Vorschlagsliste vor. UAI ergänzt die vorhandenen Werte und validiert jede Änderung serverseitig. Gibt nur Fortschritt zurück. Wenn fertig, mit auftrag.swsVorschlaege den Listennamen für eine gemeinsame Schreibfreigabe angeben.',
		annotations: { title: 'SWS-Vorschläge paketweise vorbereiten', readOnlyHint: false },
		inputSchema: fromJsonSchema({
			type: 'object', additionalProperties: false, required: ['auftragsId', 'liste'],
			properties: { auftragsId: { type: 'string', pattern: idPattern }, liste: listKey,
				limit: { type: 'integer', minimum: 1, maximum: 25 } },
		}),
	}, ({ auftragsId, liste, limit = 10 }, context) => runExclusive(async () => {
		const blocked = gate();
		if (blocked) return blocked;
		if (order.id !== auftragsId || !order.allgemein) return errorResult('Passender allgemeiner Auftrag erforderlich.');
		const connection = await checkReadConnection();
		if (connection) return connection;
		return withOrder(orderDirectory, auftragsId, async (record, save) => {
			if (record.status !== 'freigegeben' || !record.arbeitsphaseBegonnen ||
				record.aenderungsfreigabe?.some(plan => !settledChange(plan)))
				return errorResult('Eine laufende Recherche ohne offene Schreibvorgänge ist erforderlich.');
			if (!await verifyApproval(record, save, 'draft')) return errorResult('Die Auftragsfreigabe ist nicht mehr gültig.');
			const stored = record.rechercheStand?.daten;
			const proposals = await validateProposals(stored && Object.hasOwn(stored, liste) && stored[liste]);
			const preparation = record.swsVorbereitung?.liste === liste ? record.swsVorbereitung : { liste, offset: 0, plans: [] };
			const start = preparation.offset;
			const end = Math.min(proposals.length, start + limit);
			const deadline = Date.now() + 25000;
			const schemas = new Map();
			const duplicates = duplicateSwsIds(proposals);
			const report = issue => recordPageIssue(record, issue);
			while (preparation.offset < end && Date.now() < deadline && !context.mcpReq.signal.aborted) {
				const proposal = await checkProposal(proposals[preparation.offset], preparation.offset, duplicates, report);
				if (proposal) {
					try {
						const plans = await prepareChanges(read, validateWrite, [proposal], report, true, schemas);
						preparation.plans.push(...plans);
					} catch (error) {
						await pausePreparation(record, save, notify, error, true);
					}
				}
				preparation.offset++;
				record.swsVorbereitung = preparation;
				record.letzteAktivitaet = Date.now();
				await save();
			}
			if (preparation.offset > start) await notify(record.name, 'running',
				preparation.offset + ' von ' + proposals.length + ' SWS-Vorschlägen für die Schreibfreigabe geprüft.').catch(() => {});
			return dataResult({ liste, geprueft: preparation.offset, anzahl: proposals.length,
				zurFreigabeGeeignet: preparation.plans.length, fertig: preparation.offset === proposals.length });
		});
	}));
	const writeApproved = async (name, args, auftragsId, active, { recover = false, signal } = {}) => {
		if (!auftragsId || order.id !== auftragsId) throw new Error('Passende Auftrags-ID erforderlich.');
		const result = await withOrder(orderDirectory, auftragsId, async (record, save) => {
			const readSubject = async plan => {
				const { subjects } = await read('sws-get-subject', { id: plan.argumente.id, latest: true });
				return subjects?.[plan.argumente.id];
			};
			const readPage = plan => read('get-page-by-id', { pageId: plan.pageId });
			const abortPage = async (plan, reply, unconfirmed = false) => {
				const issue = reply.structuredContent.seitenabbruch;
				recordPageIssue(record, { ...issue, ...(unconfirmed ? { unbestaetigt: true } : {}) });
				plan.ausfuehrung = unconfirmed ? 'unbestaetigt' : 'abgebrochen';
				abortRelatedChanges(record, issue);
				record.letzteAktivitaet = Date.now();
				await save();
				return reply;
			};
			const readbackFailure = (plan, error) => {
				if (error?.code === rateLimitCode) return stoppedResult(name, 'Rückleseprüfung unbestätigt. ' + rateLimitNotice(name));
				const grund = localPageReason(error);
				const titel = plan.titel ?? plan.pageTitles?.[0] ?? args.title;
				if (grund && titel) return abortPage(plan, pageIssueResult({ titel, url: plan.url,
					schritt: 'Rückleseprüfung · ' + name, grund }), true);
				return stoppedResult(name, 'Speicherstand für ' + (titel ?? args.id ?? name) +
					' unbestätigt. Rückleseprüfung technisch fehlgeschlagen.');
			};
			const pending = record.aenderungsfreigabe?.find(plan => !settledChange(plan));
			if (recover && pending?.ausfuehrung) {
				if (record.status !== 'freigegeben' || pending.werkzeug !== 'sws-update-subject' || !pending.titel)
					return errorResult('Den begonnenen Schreibvorgang im Wiki prüfen. Der Schreibstand ist unbestätigt.');
				if (!await verifyApproval(record, save, 'draft') || !await verifyApproval(record, save, 'fields'))
					return errorResult('Die Auftrags- oder Schreibfreigabe ist nicht mehr gültig.');
				pending.erwarteteRevision ??= record.lastWrittenRevisions?.[pending.pageId] ?? args.baseRevisionId;
				const expected = pending.erwarteteRevision;
				try {
					const current = await readSubject(pending);
					const page = await readPage(pending);
					if (page.revision.revisionId === expected) {
						checkEntityChange(pending, page, current, expected);
						if (!isDeepStrictEqual(pending.beforeSubject, subjectValues(current)))
							throw new PageIssue('Der Feldstand des begonnenen Vorgangs weicht von der Ausgangsrevision ab.');
						delete pending.ausfuehrung;
						await save();
					} else {
						pending.ergebnis = await verifyEntityWrite(read, pending, page, current);
						(record.lastWrittenRevisions ??= {})[pending.pageId] = pending.ergebnis.revisionId;
						pending.ausfuehrung = 'ausgefuehrt';
						record.letzteAktivitaet = Date.now();
						await save();
						return dataResult({ wiederaufgenommen: true, verified: true, ...pending.ergebnis });
					}
				} catch (error) {
					return readbackFailure(pending, error);
				}
			}
			const plan = approvedChange(record, name, args);
			const title = plan.titel ?? (plan.pageTitles?.length === 1 ? plan.pageTitles[0] : undefined);
			const target = title ? { titel: title, url: plan.url, schritt: name } : undefined;
			let expectedRevision = args.baseRevisionId;
			if (plan.titel) {
				try {
					const page = await readPage(plan);
					const current = await readSubject(plan);
					expectedRevision = (record.sequential && record.lastWrittenRevisions?.[plan.pageId]) || expectedRevision;
					checkEntityChange(plan, page, current, expectedRevision);
				} catch (error) {
					if (error?.code === rateLimitCode) return stoppedResult(name, rateLimitNotice(name));
					const grund = localPageReason(error);
					if (grund && await verifyApproval(record, save, 'draft') && await verifyApproval(record, save, 'fields'))
						return abortPage(plan, pageIssueResult({ ...target, schritt: 'Vorprüfung · ' + name, grund }));
					if (grund) return errorResult('Die Auftrags- oder Paketfreigabe ist nicht mehr gültig.');
					if (connectionFailure(error)) return approvalError(error);
					return stoppedResult(name, 'Vorprüfung des freigegebenen Schreibvorgangs technisch fehlgeschlagen.');
				}
			}
			if (!await verifyApproval(record, save, 'draft')) return errorResult('Die Auftragsfreigabe ist nicht mehr gültig.');
			if (!await verifyApproval(record, save, 'fields')) return errorResult('Die Paketfreigabe ist nicht mehr gültig.');
			if (signal?.aborted) return writeCancelled();
			await beginOrderWork(record, save, notify, 'Die freigegebenen Änderungen werden gespeichert.');
			plan.ausfuehrung = 'begonnen';
			if (plan.titel) plan.erwarteteRevision = expectedRevision;
			await save();
			if (signal?.aborted) {
				delete plan.ausfuehrung;
				delete plan.erwarteteRevision;
				await save();
				return writeCancelled();
			}
			const approvedArgs = name === schemaUpdateTool ? { ...args, schemaPageId: plan.schemaPageId }
				: plan.titel ? { ...args, baseRevisionId: expectedRevision } : args;
			let reply = await invokeTool(active.tool, approvedArgs, target);
			if (reply.structuredContent?.seitenabbruch) return abortPage(plan, reply, Boolean(reply.structuredContent.bytes));
			const batch = reply.structuredContent?.data;
			if (Array.isArray(batch?.results)) {
				const failures = batch.results.filter(item => ['refused', 'not-found', 'not-attempted', 'unconfirmed', 'duplicate'].includes(item.status));
				plan.abgebrocheneSchreibvorgaenge = failures.length;
				plan.ergebnis = { status: 'gemeldet', eintraege: batch.results.map(({ title, from, to, filename, localName, status, code }) =>
					({ titel: title ?? from ?? filename ?? localName, ziel: to, status, ...(code ? { code } : {}) })) };
				for (const item of failures) {
					const titel = item.title ?? item.from ?? item.filename ?? item.localName;
					const grund = { refused: 'Abgelehnt', 'not-found': 'Seite nicht gefunden',
						'not-attempted': 'Nicht ausgeführt', unconfirmed: 'Speicherstand unbestätigt', duplicate: 'Doppelter Eintrag' }[item.status];
					if (titel) {
						const issue = recordPageIssue(record, { titel, url: item.url, schritt: name,
							grund: grund + (item.code ? ' (' + item.code + ')' : ''),
							unbestaetigt: item.status === 'unconfirmed' });
						abortRelatedChanges(record, issue);
					}
				}
				if (batch.stopped) reply = stoppedResult(name, batchStopReason(name, batch));
			}
			if (!reply.isError && name === 'sws-update-subject') {
				try {
					const saved = await readSubject(plan);
					plan.ergebnis = await verifyEntityWrite(read, plan, await readPage(plan), saved);
					(record.lastWrittenRevisions ??= {})[plan.pageId] = plan.ergebnis.revisionId;
				} catch (error) {
					reply = await readbackFailure(plan, error);
					if (reply.structuredContent?.seitenabbruch) return reply;
				}
			}
			if (!reply.isError && ['create-page', 'update-page'].includes(name)) {
				try {
					const { pageId, revisionId } = await verifyPageWrite(read, batch, args);
					plan.ergebnis = { status: 'bestaetigt', revisionId, ...(batch.noChange ? { unveraendert: true } : {}) };
					if (args.swsSetCheck) {
						plan.ergebnis.swsSet = await verifySwsSet(read, args.swsSetCheck, pageId, args.title, revisionId);
						plan.ergebnis.pageId = pageId;
						const payload = { ...reply.structuredContent, data: { ...batch, wikitextVerified: true, swsSet: plan.ergebnis.swsSet } };
						reply = dataResult(payload);
					}
				} catch (error) {
					reply = await readbackFailure(plan, error);
					if (reply.structuredContent?.seitenabbruch) return reply;
				}
			}
			if (!reply.isError && name === schemaUpdateTool) {
				try {
					plan.ergebnis = await verifySchemaWrite(read, batch, plan);
					reply = dataResult({ ...reply.structuredContent, data: { ...batch, verified: true, revisionId: plan.ergebnis.revisionId } });
				} catch (error) {
					reply = await readbackFailure(plan, error);
					if (reply.structuredContent?.seitenabbruch) return reply;
				}
			}
			if (reply.isError && !reply.structuredContent?.taskStopped)
				reply = stoppedResult(name, 'Speicherstand unbestätigt. ' + reply.content[0].text);
			plan.ausfuehrung = reply.isError ? 'pruefen' : 'ausgefuehrt';
			record.letzteAktivitaet = Date.now();
			await save();
			if (record.sequential && plan.ausfuehrung === 'ausgefuehrt') {
				const { ausgeführt, geplant } = orderStatus(record).schreibvorgänge;
				if (ausgeführt % 25 === 0 || ausgeführt === geplant || Date.now() - (record.schreibstandGemeldet ?? 0) >= 30_000) {
					await notify(record.name, 'running', ausgeführt + ' von ' + geplant + ' Schreibvorgängen ausgeführt.')
						.then(async () => {
							record.schreibstandGemeldet = Date.now();
							await save();
						}, () => {});
				}
				if (name === 'sws-update-subject') {
					const data = { status: reply.structuredContent?.data?.status ?? 'updated', subjectId: args.id,
						verified: true, revisionId: plan.ergebnis.revisionId };
					return { structuredContent: { provider: 'userai', data }, content: [{ type: 'text', text: JSON.stringify(data) }] };
				}
			}
			return reply;
		});
		return result.structuredContent?.taskStopped ? halt(result) : result;
	};
	const write = async (name, input, signal) => {
		const blocked = gate();
		if (blocked) return blocked;
		const active = writeTools.get(name);
		if (!active) return connected
			? halt(stoppedResult(name, 'Das benötigte Schreibwerkzeug ist auf diesem Wiki nicht verfügbar.'))
			: errorResult('Das Wiki ist noch nicht verbunden. Rufe zuerst uai-connect auf.');
		const { auftragsId, ...args } = input;
		if (order.allgemein) {
			try { return await writeApproved(name, await validateWrite(name, args), auftragsId, active, { signal }); }
			catch (error) { return approvalError(error); }
		}
		if (name === schemaUpdateTool) return errorResult('Schemaänderungen benötigen einen freigegebenen allgemeinen Auftrag.');
		if (name !== 'sws-update-subject' && (order.vorlagenauftrag || order.targets || order.feldAenderung || auftragsId))
			return errorResult('Dieses Schreibwerkzeug liegt außerhalb des Auftrags.');
		const validated = await active.inputSchema['~standard'].validate(args);
		if (validated.issues) return errorResult('Die Eingaben entsprechen dem aktuellen Schema des Wiki-Werkzeugs nicht.');
		if (signal?.aborted) return writeCancelled();
		if (name !== 'sws-update-subject') return runTool(active.tool, validated.value);
		if (!auftragsId || order.id !== auftragsId) return errorResult('Passende Auftrags-ID erforderlich.');
		try {
			const result = await withOrder(orderDirectory, auftragsId, async (record, save) => {
				if (record.status !== 'freigegeben') return errorResult('Auftrag ist nicht zur Bearbeitung freigegeben.');
				if (!await verifyApproval(record, save, 'draft')) return errorResult('Die Auftragsfreigabe ist nicht mehr gültig.');
				const change = record.feldAenderung;
				const target = change ?? record.targets?.find(t => t.id === args.id);
				if (!target || target.id !== args.id) throw new Error('Ziel oder Auftrag nicht freigegeben.');
				if (pageAlreadyAborted(record, target.titel)) return errorResult('Diese Seite wurde in diesem Auftrag bereits abgebrochen.');
				if (!change && !await verifyApproval(record, save, 'fields')) return errorResult('Die Paketfreigabe ist nicht mehr gültig.');
				const writeTarget = { titel: target.titel, schritt: name };
				const persistIssue = async reply => {
					if (reply.structuredContent?.seitenabbruch) {
						recordPageIssue(record, reply.structuredContent.seitenabbruch);
						await save();
					}
					return reply;
				};
				try {
					const page = await read('get-page', { title: target.titel, ...(change ? { metadataOnly: true } : {}) });
					const current = (await read('sws-get-subject', { id: args.id, latest: true })).subjects[args.id];
					if (change) {
						const definition = await read('sws-get-schema', { name: change.schema });
						const unchanged = validateEntityFieldReplacement(change, args, page, current, definition.schema);
						if (unchanged) return { structuredContent: { provider: 'userai', data: { status: 'unchanged', id: args.id } },
							content: [{ type: 'text', text: 'Der freigegebene Feldwert ist bereits gespeichert.' }] };
					} else {
						validateReplacement(record, args, page, current);
					}
					await beginOrderWork(record, save, notify, 'Die freigegebenen Änderungen werden gespeichert.');
					if (signal?.aborted) return writeCancelled();
					return persistIssue(await invokeTool(active.tool, validated.value, writeTarget));
				} catch (error) {
					const grund = localPageReason(error);
					if (!grund) throw error;
					return persistIssue(pageIssueResult({ ...writeTarget, schritt: 'Vorprüfung · ' + name, grund }));
				}
			});
			return result.structuredContent?.taskStopped ? await halt(result) : result;
		} catch (error) { return approvalError(error); }
	};
	for (const { name, description, annotations, inputSchema } of offeredWrites) {
		const schema = {
			...inputSchema,
			required: [...(inputSchema.required ?? []), ...(['sws-update-subject', schemaUpdateTool].includes(name) ? ['auftragsId'] : [])],
			properties: { ...inputSchema.properties, auftragsId: { type: 'string', pattern: idPattern } },
		};
		server.registerTool(name, { description, annotations, inputSchema: fromJsonSchema(schema) },
			(args, context) => runExclusive(() => write(name, args, context.mcpReq.signal)));
	}

	server.registerTool('uai-schreibpaket', {
		description: 'Bisheriger Einzelpaketaufruf. Für einen freigegebenen allgemeinen Auftrag im Normalfall einmal uai-schreibauftrag-starten aufrufen und danach nur uai-auftragsstatus lesen. Ein laufender Schreibauftrag verarbeitet seine Pakete selbst.',
		annotations: { title: 'Freigegebenes UAI-Schreibpaket ausführen', readOnlyHint: false },
		inputSchema: fromJsonSchema({
			type: 'object', additionalProperties: false, required: ['auftragsId'],
			properties: { auftragsId: { type: 'string', pattern: idPattern },
				limit: { type: 'integer', minimum: 1, maximum: 25 },
				zeitbudgetSekunden: { type: 'integer', minimum: 1, maximum: 45 } },
		}),
	}, ({ auftragsId, limit = 15, zeitbudgetSekunden = 25 }, context) => runExclusive(async () => {
		const blocked = gate();
		if (blocked) return blocked;
		if (order.id !== auftragsId || !order.allgemein) return errorResult('Passender allgemeiner Auftrag erforderlich.');
		const connection = await checkReadConnection();
		if (connection) return connection;
		const readOrder = () => withOrder(orderDirectory, auftragsId, record => record);
		let record = await readOrder();
		if (record.status !== 'freigegeben' || !record.paketfreigabeId || !Array.isArray(record.aenderungsfreigabe))
			return errorResult('Eine bestätigte Schreibfreigabe ist erforderlich.');
		const deadline = Date.now() + zeitbudgetSekunden * 1000;
		const abbrueche = [];
		const swsSetPruefungen = [];
		let bearbeitet = 0;
		const { signal } = context.mcpReq;
		while (bearbeitet < limit && Date.now() < deadline && !signal.aborted) {
			const plan = record.aenderungsfreigabe.find(item => !settledChange(item));
			if (!plan) break;
			const active = writeTools.get(plan.werkzeug);
			if (!active) return halt(stoppedResult(plan.werkzeug, 'Das freigegebene Schreibwerkzeug fehlt.'));
			// Bulk tools report counts per operation. Keep larger individual operations on the existing path.
			if ((plan.writeCount ?? 1) > 1)
				return errorResult('Der nächste freigegebene Vorgang umfasst mehrere Einträge. Das freigegebene Einzelwerkzeug ausführen.');
			const result = await writeApproved(plan.werkzeug, plan.argumente, auftragsId, active, { recover: true, signal });
			if (result.structuredContent?.seitenabbruch) abbrueche.push(result.structuredContent.seitenabbruch);
			else if (result.isError) return result;
			const swsSet = result.structuredContent?.data?.swsSet;
			if (swsSet) swsSetPruefungen.push(swsSet);
			bearbeitet++;
			record = await readOrder();
		}
		const status = orderStatus(record);
		return dataResult({ id: auftragsId, bearbeitet, abbrueche, schreibvorgänge: status.schreibvorgänge,
			...(swsSetPruefungen.length ? { swsSetPruefungen } : {}),
			naechsterSchritt: record.aenderungsfreigabe.some(item => !settledChange(item)) ? 'schreibpaket_fortsetzen' : 'ergebnis_pruefen' });
	}));

	const readOrderProgress = async id => {
		let record = await readOrderSnapshot(orderDirectory, id);
		const job = record.schreibauftrag;
		if (job?.status === 'läuft' && !await accountWorkIsActive(orderDirectory, job.owner)) {
			const latest = await readOrderSnapshot(orderDirectory, id);
			if (latest.schreibauftrag?.owner === job.owner && latest.schreibauftrag.status === 'läuft') {
				latest.schreibauftrag.status = 'unterbrochen';
				latest.schreibauftrag.grund = 'Der ausführende MCP-Prozess läuft nicht mehr. Gesicherten Stand prüfen.';
			}
			record = latest;
		}
		const status = orderStatus(record);
		if (record.review?.approvalUrl) {
			const { approvalUrl, expiresAt, phase } = record.review;
			Object.assign(status, { approvalUrl, expiresAt, phase });
			const review = writeTools.get(progressToolName)?.tool.review;
			if (review) {
				const decision = await review.status(record.review.id);
				status.entscheidung = decision.feedback ? 'zurueckgestellt' : decision.status;
				if (status.entscheidung === 'approved' && phase === 'fields')
					status.naechsterSchritt = { aktion: 'speichern', hinweis: 'uai-schreibauftrag-starten einmal mit dieser Auftrags-ID aufrufen.' };
				if (status.entscheidung === 'approved' && phase === 'draft')
					status.naechsterSchritt = { aktion: 'recherche_beginnen', entwurf: record.entwurf, hinweis: 'Recherche mit uai-call und dieser Auftrags-ID beginnen.' };
			}
		}
		return status;
	};
	server.registerTool('uai-auftragsstatus', {
		description: 'Auftrag, Freigabeentscheidung, Schreibfortschritt und Abschlussbericht lesend abrufen. Für die nächste Auftragsphase sind entscheidung, phase und naechsterSchritt maßgeblich; status kann noch ausstehend oder feldfreigabe-ausstehend sein. Bei entscheidung=approved und naechsterSchritt dessen aktion sofort ausführen: recherche_beginnen mit uai-call und derselben ID, speichern mit einmaligem uai-schreibauftrag-starten. Bei entscheidung=pending die Abfrage mit derselben ID und waitSeconds: 10 wiederholen, außer bei phase=report; den Abschlussbericht als kurzen Textlink zur Bestätigung vorlegen. Ein erreichtes Wartezeitlimit beendet nur diese Abfrage. Bei laufendem Schreibauftrag denselben Status erneut lesen und keinen weiteren Start auslösen. Ablehnung, Rückstellung und technischen Halt beachten.',
		annotations: { title: 'UAI-Auftragsstatus lesen', readOnlyHint: true, idempotentHint: true },
		inputSchema: fromJsonSchema({ type: 'object', additionalProperties: false, required: ['id'],
			properties: { id: { type: 'string', pattern: idPattern }, waitSeconds: { type: 'integer', minimum: 0, maximum: 25 } } }),
	}, async ({ id, waitSeconds = 0 }, context) => {
		if (!connected) return errorResult('Das Wiki ist noch nicht verbunden. Rufe zuerst uai-connect auf.');
		try {
			const deadline = Date.now() + waitSeconds * 1000;
			while (true) {
				const status = await readOrderProgress(id);
				const remaining = deadline - Date.now();
				const waiting = status.schreibauftrag?.status === 'läuft' || (status.entscheidung === 'pending' && status.phase !== 'report');
				if (!waiting || remaining <= 0) return dataResult(status);
				await sleep(Math.min(2000, remaining), undefined, { signal: context.mcpReq.signal });
			}
		} catch (error) { return approvalError(error); }
	});

	server.registerTool('uai-schreibauftrag-starten', {
		description: 'Nach bestätigter Wiki-Schreibfreigabe einmal aufrufen. Führt den gespeicherten Schreibauftrag im Hintergrund aus, prüft die Schreibvorgänge und legt den Abschlussbericht vor. Danach ausschließlich uai-auftragsstatus lesen, auch bei Zeitüberschreitung der Statusabfrage. Optional eine gespeicherte Aussparungsliste und einen kurzen Berichtszusatz mitgeben.',
		annotations: { title: 'Freigegebenen UAI-Schreibauftrag starten', readOnlyHint: false },
		inputSchema: fromJsonSchema({ type: 'object', additionalProperties: false, required: ['auftragsId'],
			properties: { auftragsId: { type: 'string', pattern: idPattern }, bericht: { type: 'string', maxLength: 300 }, ausgesparteListe: listKey } }),
	}, async ({ auftragsId, bericht, ausgesparteListe }, context) => {
		if (writeRun?.id === auftragsId) {
			const result = await writeRun.ready;
			return result.isError ? result : dataResult(await readOrderProgress(auftragsId));
		}
		if (writeRun) return errorResult('Ein UAI-Schreibauftrag läuft bereits.');
		if (Buffer.byteLength(bericht?.trim() ?? '') > 300) return errorResult('Der Berichtszusatz ist zu lang.');
		const clientSignal = context.mcpReq.signal;
		const ready = Promise.withResolvers();
		const run = { id: auftragsId, controller: new AbortController(), ready: ready.promise };
		writeRun = run;
		run.done = runExclusive(async owner => {
			const connection = await checkReadConnection();
			if (connection) return connection;
			order = await currentOrder(orderDirectory);
			if (order?.id !== auftragsId || !order.allgemein) return errorResult('Passender allgemeiner Auftrag erforderlich.');
			const progress = writeTools.get(progressToolName)?.tool;
			if (!progress?.review) return errorResult('Der Schreibauftrag benötigt die Wiki-Auftragsfreigabe.');
			const services = orderServices(progress);
			if (order.abschlussberichtUrl) return dataResult(await readOrderProgress(auftragsId));
			if (order.review?.phase === 'fields') order = await wikiAuftrag({ id: auftragsId }, services);
			const reportPending = order.review?.phase === 'report' && !order.abschlussberichtUrl;
			if (!reportPending && (order.status !== 'freigegeben' || !order.paketfreigabeId || !Array.isArray(order.aenderungsfreigabe)))
				return errorResult('Eine bestätigte Wiki-Schreibfreigabe ist erforderlich.');
			if (!reportPending && !order.schreibauftrag && !order.aenderungsfreigabe.some(plan => !settledChange(plan)))
				return errorResult('Dieser Auftrag hat keine freigegebenen Schreibvorgänge mehr.');
			const { signal } = run.controller;
			if (clientSignal.aborted || signal.aborted) return writeCancelled();
			const report = {
				bericht: bericht ?? order.schreibauftrag?.bericht,
				ausgesparteListe: ausgesparteListe ?? order.schreibauftrag?.ausgesparteListe,
			};
			const saveState = (status, grund) => withOrder(orderDirectory, auftragsId, async (record, save) => {
				record.schreibauftrag = { owner, status, ...report, ...(grund && { grund }) };
				await save();
				return record;
			});
			// Validate the optional list before any write.
			formatOrderReport(order, '', report.ausgesparteListe);
			order = await saveState('läuft');
			ready.resolve(dataResult(orderStatus(order)));
			await yieldTurn();
			if (clientSignal.aborted) run.controller.abort();
			try {
				while (!signal.aborted) {
					const plan = order.aenderungsfreigabe?.find(item => !settledChange(item));
					if (!plan) break;
					const active = writeTools.get(plan.werkzeug);
					if (!active) throw new Error('Das freigegebene Schreibwerkzeug fehlt: ' + plan.werkzeug);
					const reply = await writeApproved(plan.werkzeug, plan.argumente, auftragsId, active, { recover: true, signal });
					if (reply.isError && !reply.structuredContent?.seitenabbruch) throw new Error(reply.content[0].text);
					order = await readOrderSnapshot(orderDirectory, auftragsId);
					await yieldTurn();
				}
				if (signal.aborted) throw new Error('Schreibauftrag vor dem nächsten Vorgang angehalten.');
				const { geplant, ausgeführt, abgebrochen = 0, unbestätigt = 0 } = orderStatus(order).schreibvorgänge;
				const summary = ausgeführt + ' von ' + geplant + ' Schreibvorgängen ausgeführt. ' + abgebrochen + ' abgebrochen, ' + unbestätigt + ' unbestätigt.';
				order = await wikiAuftrag(reportPending ? { id: auftragsId } : { id: auftragsId, aktion: 'abschliessen',
					bericht: [report.bericht?.trim(), summary].filter(Boolean).join(' '), ausgesparteListe: report.ausgesparteListe }, services);
				if (!order.abschlussberichtUrl) throw new Error(order.grund ?? 'Abschlussbericht konnte nicht vorgelegt werden.');
				order = await saveState('fertig');
			} catch (error) {
				order = await saveState('unterbrochen', bannerText(approvalError(error).content[0].text));
			}
			return dataResult(orderStatus(order));
		}).then(result => ready.resolve(result)).finally(() => { writeRun = undefined; });
		return ready.promise;
	});

	async function connect(waitSeconds, context, fresh = false, locale, interactiveLogin = false) {
		if (writeRun) return errorResult('Ein Schreibauftrag läuft. Fortschritt mit uai-auftragsstatus abrufen.');
		// An explicit renewal must not join a concurrent check of the old proof.
		if (fresh && pending) await pending.catch(() => {});
		if (fresh) clearTools();
		let connectedPreviously = false;
		let expiresAt;
		const appLocale = await resolveAppLocale(context?.mcpReq?._meta?.['openai/locale'], locale);
		pending ??= reconnect({ fresh, waitSeconds, signal: context?.mcpReq?.signal,
			locale: appLocale,
			ask: interactiveLogin ? form => context.mcpReq.elicitInput(form) : undefined }).finally(() => { pending = undefined; });
		try {
			const result = await pending;
			if (result.status !== 'active') {
				clearTools();
				if (result.status === 'pending') {
					const status = { connected: false, wiki, ...result, ...runtime, accessPolicy };
					const text = runtimeLabel + '\n' + (result.notice ?? 'Bitte im Wiki als Betreuer freigeben.') + ' Prüfcode: ' + result.code +
						'. ' + result.approvalUrl + ' Mit uai-connect ohne fresh und waitSeconds: 10 dieselbe Entscheidung wiederholt abrufen; ein weiterhin offener Status ist kein Verbindungsfehler.';
					return { structuredContent: status, content: [{ type: 'text', text }] };
				}
				return errorResult('Die Freigabe wurde abgelehnt, widerrufen oder ist abgelaufen. Rufe uai-connect für eine neue Anfrage auf.');
			}
			connectedPreviously = result.approval === 'reused' || (result.approval === undefined && connected && !result.definitions);
			expiresAt = result.expiresAt;
			if (result.definitions) {
				clearTools();
				registerWiki(result.definitions);
			}
		} catch (error) {
			clearTools();
			return errorResult(error.message);
		}
		const approval = connectedPreviously ? 'reused' : 'new';
		const swsSearchAvailable = hasSwsSearch(readTools);
		const searchPolicy = swsSearchAvailable ? swsSearchPolicy : mediaWikiSearchPolicy;
		const status = { connected: true, wiki, approval, ...runtime, accessPolicy, swsSearchAvailable, searchPolicy,
			...(Number.isSafeInteger(expiresAt) ? { expiresAt } : {}) };
		return {
			structuredContent: status,
			content: [{ type: 'text', text: runtimeLabel + '\nMit ' + wiki + ' verbunden. ' + (connectedPreviously ? 'Bestehende Wiki-Freigabe bestätigt.' : 'Neue Wiki-Freigabe bestätigt.') + '\n' + searchPolicy }],
		};
	}

	server.registerTool('uai-connect', {
		description: accessPolicy + ' Connect UAI to ' + wiki + '. Call without fresh to reuse a valid approval, including after a new chat or app restart. Use fresh=true only when the supervisor explicitly requests a new approval. Report the server version, process instance and whether the approval was reused. If a new approval is pending, show the link and verification code once as a concise text link. Poll the same approval with repeated calls using waitSeconds: 10 (maximum 25) and omit fresh. A pending result after a polling interval is not a connection failure. Continue polling without asking for a second chat prompt until approved, declined, expired, or cancelled. Once connected=true, proceed immediately.',
		annotations: { title: 'UAI mit dem Wiki verbinden / Connect UAI', readOnlyHint: true, destructiveHint: false },
		inputSchema: fromJsonSchema({
			type: 'object', additionalProperties: false,
			properties: { locale: { type: 'string', maxLength: 64, description: 'Selected AI app UI language (BCP 47). Supply when the host omits locale metadata.' }, fresh: { type: 'boolean', description: 'Request a new supervisor approval explicitly. Omit for routine connections, including after restarts.' }, waitSeconds: { type: 'integer', minimum: 0, maximum: 25,
				description: 'Short wait for an existing browser approval request; use 10 seconds and repeat if pending. Omit on the initial call to get the link immediately.' } },
		}),
	}, ({ waitSeconds = 0, fresh = false, locale }, context) => connect(waitSeconds, context, fresh, locale, true));
	server.registerTool('uai-call', {
		description: searchIntro + ' ' + swsSearchPolicy + ' ' + accessPolicy + ' ' + swsWikitextGuide + ' Nach der UAI-Verbindungsfreigabe Lesewerkzeuge auflisten oder ohne Auftragsentwurf aufrufen. Für Recherche innerhalb eines Änderungsauftrags die freigegebene auftragsId mitgeben. Bei einem dafür benötigten fehlenden Werkzeug required=true setzen. Für die Existenz veröffentlichter SWS-Entitäten direkt get-page-facts verwenden. Ein seitenlesefehler aus sws-get-page-subjects betrifft die angefragte Seite. Fehlt eine Seite für die Zusatzrecherche, normal fortfahren. Betrifft der Fehler eine zu bearbeitende Seite und fehlen notwendige Daten, diese mit auftrag.seitenabbruch erfassen. fallbackToEntityPresence nur setzen, wenn der Existenzstatus für den Arbeitsschritt genügt.',
		annotations: { title: 'Wiki-Lesewerkzeug aufrufen', readOnlyHint: true },
		inputSchema: fromJsonSchema({
			type: 'object', additionalProperties: false,
			properties: {
				tool: { type: 'string' }, arguments: { type: 'object' }, required: { type: 'boolean' },
				swsFelder: { type: 'array', uniqueItems: true, maxItems: 40, items: listKey,
					description: 'Optional: Nur diese Felder aus statements und wikitextStatements mit sws-get-subject oder sws-get-page-subjects ausgeben. Eine leere Liste liefert Entitätsdaten ohne Feldwerte.' },
				fallbackToEntityPresence: { type: 'boolean', description: 'Nur für sws-get-page-subjects. Bei einem technischen Detailfehler einmal get-page-facts prüfen und einen bestätigten Existenzstatus ohne Entitätsdetails zurückgeben.' },
				auftragsId: { type: 'string', pattern: idPattern, description: 'Nur für Recherche innerhalb eines freigegebenen Änderungsauftrags.' },
			},
		}),
	}, async (args) => runExclusive(async () => {
		const connectionError = await checkReadConnection();
		if (connectionError) return connectionError;
		if (!args.tool) {
			const tools = [...readTools.values()].map(({ tool }) => ({
				name: tool.name, description: tool.description, inputSchema: tool.inputSchema,
			}));
			return { structuredContent: { tools }, content: [{ type: 'text', text: JSON.stringify({ tools }) }] };
		}
		if (args.auftragsId) {
			const current = order ?? await currentOrder(orderDirectory);
			if (current?.id !== args.auftragsId) return errorResult('Passende Auftrags-ID erforderlich.');
			const progress = writeTools.get(progressToolName)?.tool;
			if (current.review?.phase === 'draft' && progress?.review) {
				order = await wikiAuftrag({ id: current.id }, orderServices(progress));
			} else order = current;
			const blocked = gate();
			if (blocked) return blocked;
		}
		const entry = readTools.get(args.tool);
		if (!entry) {
			if (!args.required) return errorResult('Dieses Lesewerkzeug ist für die Verbindung nicht verfügbar.');
			const missing = stoppedResult(args.tool, 'Das benötigte Werkzeug ist über diesen UAI-Aufruf nicht verfügbar.');
			return args.auftragsId ? halt(missing) : missing;
		}
		const validation = await entry.inputSchema['~standard'].validate(args.arguments ?? {});
		if (validation.issues) return errorResult('Die Eingaben entsprechen dem Schema des Wiki-Werkzeugs nicht.');
		if (args.fallbackToEntityPresence && args.tool !== 'sws-get-page-subjects')
			return errorResult('fallbackToEntityPresence ist nur für sws-get-page-subjects verfügbar.');
		if (args.swsFelder && !['sws-get-subject', 'sws-get-page-subjects'].includes(args.tool))
			return errorResult('swsFelder ist nur beim Lesen von SWS-Entitäten verfügbar.');
		const project = args.swsFelder ? data => projectSwsFields(data, args.swsFelder) : undefined;
		return args.auftragsId
			? runTool(entry.tool, validation.value, false, args.fallbackToEntityPresence, project)
			: readWithFallback(entry.tool, validation.value, args.fallbackToEntityPresence, project);
	}));
	return server;
}

export function preparationIssues(record) {
	const errors = (record.abbrueche ?? []).filter(issue => issue.schritt.startsWith('Vorbereitung'));
	if (!errors.length) return {};
	return { vorbereitungsabbrueche: errors.length, vorbereitungsfehler: errors.slice(0, 10) };
}

function preparationIssueContent(record) {
	const details = preparationIssues(record);
	return details.vorbereitungsabbrueche ? [{ type: 'text', text: 'Vorbereitungsabbrüche: ' +
		details.vorbereitungsabbrueche + '. ' + details.vorbereitungsfehler.map(issue => issue.titel + ' · ' + issue.grund).join('\n') }] : [];
}

export function orderStatus(record) {
	const plans = [...(record.bearbeiteteFreigaben ?? []).flat(), ...(record.aenderungsfreigabe ?? [])];
	const count = entries => entries.reduce((sum, plan) => sum + (plan.writeCount ?? 1), 0);
	const executed = plans.filter(plan => plan.ausfuehrung === 'ausgefuehrt');
	const failedInBatches = executed.reduce((sum, plan) => sum + (plan.abgebrocheneSchreibvorgaenge ?? 0), 0);
	const failed = count(plans.filter(plan => plan.ausfuehrung === 'abgebrochen')) + failedInBatches;
	const unconfirmed = count(plans.filter(plan => plan.ausfuehrung === 'unbestaetigt'));
	const { id, name, status, hinweis, bericht, bannerGeloescht, korrektur, freigabeErgebnis } = record;
	const job = record.schreibauftrag;
	return { id, name, status, hinweis, bericht, bannerGeloescht, korrektur, grund: record.grund, abschlussberichtUrl: record.abschlussberichtUrl,
		...(freigabeErgebnis ? { freigabeErgebnis } : {}),
		...(job ? { schreibauftrag: { status: job.status, ...(job.grund && { grund: job.grund }) } } : {}),
		...orderContinuation(record), ...preparationIssues(record), ...(record.abbrueche?.length
		? { seitenabbrueche: record.abbrueche.length } : {}),
		schreibvorgänge: { geplant: count(plans), ausgeführt: count(executed) - failedInBatches,
			...(failed ? { abgebrochen: failed } : {}),
			...(unconfirmed ? { unbestätigt: unconfirmed } : {}),
			zuPrüfen: count(plans.filter(plan => ['begonnen', 'pruefen'].includes(plan.ausfuehrung))) } };
}

function orderContinuation(record) {
	if (record.schreibauftrag?.status === 'läuft') return { naechsterSchritt: {
		aktion: 'schreibauftrag_beobachten', hinweis: 'Nur uai-auftragsstatus aufrufen. Der Server führt den Schreibauftrag aus.',
	} };
	if (record.schreibauftrag?.status === 'unterbrochen') return { naechsterSchritt: {
		aktion: 'schreibauftrag_pruefen', hinweis: record.schreibauftrag.grund,
	} };
	if (record.freigabeErgebnis?.status === 'abgelaufen') {
		const retryDraft = record.freigabeErgebnis.phase === 'draft';
		return { naechsterSchritt: {
			aktion: retryDraft ? 'entwurf_erneut_vorlegen' : 'schreibfreigabe_erneut_vorlegen',
			hinweis: retryDraft ? record.grund : record.hinweis,
		} };
	}
	if (record.status === 'unterbrochen' && canResumePreparation(record))
		return { naechsterSchritt: { aktion: 'vorbereitung_fortsetzen', hinweis:
			'Nach Behebung der Ursache dieselbe Auftrags-ID mit aktion fortsetzen aufrufen und die Schreibfreigabe neu vorbereiten.' } };
	if (record.status !== 'freigegeben') return {};
	const phase = record.freigegebenePhase ?? (record.paketfreigabeId ? 'fields' : 'draft');
	const nextWrite = record.aenderungsfreigabe?.find(plan => !settledChange(plan));
	const state = {
		freigegebenePhase: phase,
		freigegebenSeit: record.freigegebenSeit,
		arbeitsphaseBegonnen: Boolean(record.arbeitsphaseBegonnen),
		letzteAktivitaet: record.letzteAktivitaet ?? record.rechercheGemeldet,
	};
	const next = (aktion, hinweis, data = {}) => ({
		...state, naechsterSchritt: { aktion, hinweis, ...data },
	});
	if (nextWrite?.ausfuehrung) return next('schreibstand_pruefen',
		'Der nächste Schreibvorgang wurde begonnen. Bei einer SWS-Aktualisierung prüft der Schreibauftrag den Speicherstand vor dem Fortsetzen.',
		{ werkzeug: nextWrite.werkzeug, titel: nextWrite.titel,
			...(nextWrite.werkzeug === 'sws-update-subject' ? {} : { argumente: nextWrite.argumente }) });
	if (nextWrite) return next('speichern',
		'uai-schreibauftrag-starten einmal mit dieser Auftrags-ID aufrufen. Danach uai-auftragsstatus lesen.',
		{ werkzeug: nextWrite.werkzeug, ...((nextWrite.writeCount ?? 1) > 1 ? { argumente: nextWrite.argumente } : {}) });
	if (record.feldAenderung || (phase === 'fields' && !record.allgemein))
		return next('speichern', 'Die freigegebene Änderung mit dieser Auftrags-ID ausführen.',
			{ feldAenderung: record.feldAenderung, vorlagen: record.targets });
	if (phase === 'fields' || record.hinweis) return next('ergebnis_pruefen',
		'Den Arbeitsstand prüfen. Verbleibende Änderungen zur Freigabe vorlegen oder den Auftrag abschließen.');
	const { entwurf } = record;
	const zwischenstand = checkpointSummary(record.rechercheStand) ?? (record.rechercheZwischenstand
		? { zusammenfassung: record.rechercheZwischenstand }
		: undefined);
	return record.arbeitsphaseBegonnen
		? next('recherche_fortsetzen', zwischenstand
			? 'Die Recherche am letzten bestätigten Stand fortsetzen.'
			: 'Die Recherche anhand des Entwurfs fortsetzen. Ein fachlicher Zwischenstand wurde noch nicht gespeichert.',
			{ entwurf, zwischenstand })
		: next('recherche_beginnen', 'Die Entwurfsfreigabe liegt vor. Jetzt im selben Turn mit uai-call und derselben auftragsId die Recherche beginnen.',
			{ entwurf, zwischenstand });
}

function errorResult(text) {
	return { isError: true, content: [{ type: 'text', text }] };
}

function writeCancelled() {
	return errorResult('Der Client hat diesen Aufruf vor dem nächsten Schreibvorgang abgebrochen. Den Auftrag unter derselben ID abrufen.');
}

function dataResult(data) {
	return { structuredContent: data, content: [{ type: 'text', text: JSON.stringify(data) }] };
}

function pageReadTarget(args) {
	return args.title ?? (args.pageId === undefined ? undefined : 'Seiten-ID ' + args.pageId);
}

function pageReadIssue(tool, args, grund, { code, swsEntityPresence }) {
	const issue = { titel: pageReadTarget(args), schritt: tool.name, grund, ...(code ? { code } : {}) };
	const fallback = typeof swsEntityPresence === 'boolean';
	const text = issue.titel + ' · ' + issue.grund + (fallback
		? ' get-page-facts bestätigt ' + (swsEntityPresence ? 'vorhandene veröffentlichte SWS-Entitäten.' : 'das Fehlen veröffentlichter SWS-Entitäten.')
		: '');
	return {
		isError: !fallback,
		structuredContent: { seitenlesefehler: issue, ...(fallback ? { fallback: { tool: 'get-page-facts', swsEntityPresence } } : {}) },
		content: [{ type: 'text', text }],
	};
}

function pageIssueResult(issue, details = {}) {
	const text = 'Seitenabbruch bei ' + issue.titel + ' (' + issue.schritt + '): ' + issue.grund +
		' Mit der nächsten Seite fortfahren.';
	return { isError: true, structuredContent: { seitenabbruch: issue, ...details }, content: [{ type: 'text', text }] };
}

function approvalError(error) {
	if (connectionFailure(error))
		return errorResult('Die UAI-Verbindung muss erneuert werden. Nach uai-connect denselben Auftrag unter seiner ID abrufen.');
	return errorResult(error.message);
}

function connectionFailure(error) {
	return error.code === 'userai-connection-required' || error.cause?.code === 'userai-connection-required';
}

function stoppedResult(tool, reason) {
	const text = 'UAI-Halt bei ' + tool + ': ' + reason + ' Melde den betroffenen Arbeitsschritt und kläre die Fortsetzung mit dem Betreuer.';
	return {
		isError: true,
		structuredContent: { taskStopped: true, tool, reason },
		content: [{ type: 'text', text }],
	};
}
