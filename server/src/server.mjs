import { setTimeout as sleep } from 'node:timers/promises';
import { isDeepStrictEqual } from 'node:util';
import { approvedChange, checkEntityChange, subjectValues } from './order-changes.mjs';
import { resolveAppLocale } from './app-locale.mjs';
import { randomUUID } from 'node:crypto';
import { idPattern, validateReplacement, withAccountWork, withOrder } from './template-order.mjs';
import { auftrag, bannerText, draftTextWithIntro, schema as auftragSchema } from './auftrag.mjs';
import { beginOrderWork, noteResearchActivity, wikiAuftrag } from './wiki-auftrag.mjs';
import { validateEntityFieldReplacement } from './entity-field-order.mjs';
import { fromJsonSchema, McpServer } from '@modelcontextprotocol/server';
import { discoverDataView } from './sws-data-view.mjs';
import swsWriteDefinitions from './sws-write-definitions.json' with { type: 'json' };
import { BrowserLoginRequiredError } from './oauth.mjs';
import { wikiTools, wikiPageWriteTools } from './wiki-tools.mjs';
import { mcpDefinitions } from './client.mjs';
import { abortRelatedChanges, localPageReason, pageAlreadyAborted, PageIssue, recordPageIssue, settledChange } from './page-issues.mjs';

export const serverInfo = { name: 'uai-mcp-server', version: '0.2.1' };
const serverInstance = randomUUID();
const runtime = { serverVersion: serverInfo.version, serverInstance };
const runtimeLabel = 'UAI-Server ' + serverInfo.version + ' · Instanz ' + serverInstance;
const accessPolicy = 'Access this wiki exclusively through UAI. Other access paths or external sources require separate, explicit supervisor approval for the specific access. For a page-specific issue, end work on that page and continue with the others without a second pass. Record findings with auftrag.seitenabbruch unless the result already includes seitenabbruch. Stop the order for missing required tools or failures affecting the order as a whole.';
const resultLimit = 500000;
const individualPageReads = new Set(['get-page', 'get-page-by-id', 'get-template-documentation', 'get-revision',
	'get-page-history', 'sws-get-subject', 'sws-get-page-subjects', 'swsbase-get-data-view', 'sws-get-processing-status']);
const swsWriteNames = new Set(swsWriteDefinitions.map(({ name }) => name));

const progressToolName = 'uai-save-progress';
const checkpointLimit = 256 * 1024;
const progressTool = {
	name: progressToolName,
	provider: 'userai',
	description: 'Sichere nach tatsächlichem Recherchebeginn bestätigte Zwischenstände im offenen Auftrag. Hinterlege in fortsetzung die für einen späteren Abruf unter derselben ID nötigen Daten, etwa Kategoriecursor, bearbeitete Titel und vorbereitete Änderungen. Der neue Stand ersetzt den früheren. Keine Zugangsdaten speichern.',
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
	return [...definitions, ...dataView, ...wikiTools(client.coreAction, { allowPageWrites, actorId: context.actorId, fileDirectory, fetchFile: client.download })];
}

function wikiReviewOperations(client, actionModule, localizedDraftIntro) {
	const call = async (operation, args) => {
		const { userai } = await client.coreAction({ action: actionModule, operation, ...args });
		if (userai?.version !== 1 || !['pending', 'approved', 'stopped', 'expired', 'closed'].includes(userai.status))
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
			if (typeof reply.approvalUrl !== 'string' || (reply.status === 'pending' && reviewphase !== 'report' && !Number.isSafeInteger(reply.expiresAt)))
				throw new Error('Das Wiki hat keinen Freigabelink geliefert.');
			return reply;
		},
		status: id => call('order-review-status', { id }),
		stop: id => call('order-review-stop', { id }),
	};
}

async function invokeTool(tool, args, writeTarget) {
	try {
		const data = await tool.invoke(args);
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
		if (error instanceof BrowserLoginRequiredError || error?.code === 'mwoauth-invalid-authorization') {
			return errorResult(new BrowserLoginRequiredError().message);
		}
		if (error?.code === 'userai-connection-required' ||
			(error?.status === 403 && error.message === 'User AI connection approval required.')) {
			return errorResult('Die UAI-Freigabe wurde widerrufen oder ist abgelaufen. Rufe uai-connect auf, um eine neue Freigabe anzufordern.');
		}
		const conflict = error?.status === 409 || ['editconflict', 'articleexists', 'pagedeleted'].includes(error?.code);
		const local = writeTarget && localPageReason(error);
		if (local) return pageIssueResult({ ...writeTarget, grund: local });
		const denied = error?.status === 403 || ['userai-denied', 'readapidenied', 'permissiondenied', 'protectedpage', 'cantcreate', 'badtoken'].includes(error?.code);
		if (!conflict && !denied && ![400, 404, 422].includes(error?.status)) {
			const status = Number.isInteger(error?.status) ? ' (HTTP ' + error.status + ')' : '';
			return stoppedResult(tool.name, 'Der Wiki-Aufruf ist technisch fehlgeschlagen' + status + '.');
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

export function createSessionServer({ wiki, reconnect, orderDirectory, allowPageWrites = false, allowSwsWrites = false, fileDirectory }) {
	const server = new McpServer(serverInfo, { capabilities: { tools: { listChanged: true } } });
	let connected = false;
	let pending;
	let halted;
	let order, changingOrder = false, calls = 0;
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
		try { return await withAccountWork(orderDirectory, action); }
		catch (error) { return approvalError(error); }
		finally { calls--; }
	};
	const runTool = async (tool, args, isProgress = false) => {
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
				const { fortsetzung, ...toolArgs } = isProgress ? args : {};
				if (isProgress && save && (!record.arbeitsphaseBegonnen || record.aenderungsfreigabe?.some(plan => !settledChange(plan))))
					return errorResult('Einen Recherchezwischenstand erst nach Beginn der Recherche und außerhalb der Speicherung melden.');
				if (isProgress && save) {
					const now = Date.now();
					record.letzteAktivitaet = now;
					record.rechercheZwischenstand = args.summary.trim();
					record.rechercheStand = {
						zeitpunkt: now,
						zusammenfassung: record.rechercheZwischenstand,
						daten: fortsetzung ?? record.rechercheStand?.daten,
					};
					await save();
				}
				const result = await invokeTool(tool, isProgress ? toolArgs : args);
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
	const readTools = new Map();
	const writeTools = new Map();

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
		for (const tool of definitions) {
			const { name, description, annotations } = tool;
			if (annotations.readOnlyHint !== true) {
				writeTools.set(name, { tool, inputSchema: fromJsonSchema(tool.inputSchema) });
				continue;
			}
			const inputSchema = fromJsonSchema(tool.inputSchema);
			registered.push(server.registerTool(name, { description, annotations, inputSchema }, (args) => runExclusive(() => runTool(tool, args))));
			if (annotations.readOnlyHint === true) readTools.set(name, { tool, inputSchema });
		}
		connected = true;
	};

	const processOrderCall = async (args, context) => {
		if (changingOrder || calls) return errorResult('Auftragsvorgang läuft. Bitte erneut versuchen.');
		if (args.entwurf && (order?.review || order?.status === 'freigegeben')) return errorResult('Laufenden Auftrag oder offene Freigabe zuerst abschließen.');
		if (halted && !args.entwurf && !args.id) return halted;
		if (args.id && (args.vorlagen || args.aenderungen || args.aktion || args.seitenabbruch) && order && order.id !== args.id)
			return errorResult('Diese ID gehört zu einem anderen Auftrag.');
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
					if ((args.feldAenderung || args.aenderungen || args.seitenabbruch) && !progress.review)
						return errorResult('Feld- und Änderungsfreigaben sowie Seitenabbruchmeldungen benötigen die Wiki-Auftragsfreigabe.');
					const processOrder = progress.review ? wikiAuftrag : auftrag;
					if (progress.review && args.id && order && order.id !== args.id && (order.review || order.status === 'freigegeben'))
						return errorResult('Diese ID gehört zu einem anderen Auftrag.');
					const record = await processOrder(args, {
						directory: orderDirectory,
						allocate: progress.allocate,
						read, validateWrite, verifyApproval, clearReport: progress.clearReport,
						notify: (task, status, summary, reporttoken) => progress.invoke({ task, status, summary, reporttoken }),
						ask: params => context.mcpReq.elicitInput(params),
						review: progress.review,
						signal: context.signal,
					});
					if (args.entwurf || !order || args.id === order.id || args.aktion || args.vorlagen || args.aenderungen) order = record;
					if (args.entwurf) halted = undefined;
					if (record.review?.approvalUrl) {
						const { id, name, status, review: { approvalUrl, expiresAt, phase } } = record;
						return { structuredContent: { id, name, status, approvalUrl, expiresAt, phase }, content: [{
							type: 'text',
							text: name + ' · [' + (phase === 'report' ? 'Abschlussbericht prüfen' : 'Auftrag prüfen') + '](' + approvalUrl + ')\nDie Entscheidung unter derselben ID mit waitSeconds abrufen. Auftrags-ID: ' + id,
						}] };
					}
					const status = record.sequential ? orderStatus(record) : record;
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
		description: 'Den Entwurf aus dem aktuellen Auftrag erstellen. Klarstellungen und Ergänzungen des Auftraggebers zu diesem Auftrag einbeziehen. Vorgaben aus früheren Aufträgen nur übernehmen, soweit der Auftraggeber ausdrücklich auf sie verweist. Vor dem Vorlegen prüfen, ob jede Auswahlregel, jeder Ausschluss und jede verlangte Änderung aus dem aktuellen Auftrag folgt oder als Abweichung für die Machbarkeit begründet ist. Vor der Auftragsbestätigung prüfen, wie das beabsichtigte Ergebnis mit den verfügbaren UAI-Werkzeugen und Freigaben erreichbar ist. Geeignete Abfragen und Werkzeuge innerhalb der Vorgaben frei wählen. Ist der verlangte Ablauf nicht durchführbar, eine durchführbare Fassung für dasselbe Ziel als Entwurf mit begruendungDerAbweichung vorlegen. Die Begründung nennt die geänderten Vorgaben und den Grund. UAI zeigt sie vor dem angepassten Entwurf an. Bei unverändertem Auftrag die Begründung weglassen. Falls keine durchführbare Fassung für das beabsichtigte Ergebnis möglich ist, das Hindernis im Chat begründen. Den vollständigen Auftrag einschließlich Auswahlregeln, Umfang und Ergebnis vorlegen. Nach einer Freigabe die freigegebene Phase und naechsterSchritt aus der Werkzeugantwort verwenden. Eine Freigabe ist ein Zwischenschritt. Im selben Turn die Recherche mit dem ersten gültigen Leseaufruf beginnen oder die bereits freigegebenen Schreibvorgänge abarbeiten. Keine weitere Startfreigabe einholen. Nach Chat-Unterbrechung den Auftrag mit auftrag und derselben id abrufen und am gespeicherten Stand fortsetzen. Technischen Halt oder Stornierung beachten. Bei längerer Recherche bestätigte Zwischenstände mit uai-save-progress festhalten. Die konkreten Schreibvorgänge eines Auftrags gemeinsam als aenderungen unter derselben ID zur Freigabe vorlegen. Bis zu 500 Seiten und 1.000 Schreibvorgänge je Auftrag. Recherche und freigegebene Schreibvorgänge der Reihe nach ausführen. UAI prüft SWS-Aktualisierungen nach dem Speichern und meldet den Arbeitsstand im Wiki. Jeder Eintrag enthält werkzeug und argumente ohne auftragsId. Freigabelink sofort anzeigen und die Entscheidung unter derselben ID mit waitSeconds abrufen. Erst nach Freigabe exakt die vorgelegten Schreibvorgänge mit auftragsId ausführen. Bei einem Hindernis einer einzelnen Seite diese abbrechen und mit der nächsten fortfahren. Eigene Feststellungen mit seitenabbruch unter derselben ID erfassen. Vom Server gemeldete Seitenabbrüche sind bereits erfasst. Kein zweiter Durchlauf. anhalten stoppt einen offenen Auftrag. Zum Abschluss abschliessen mit einer kurzen Zusammenfassung in bericht verwenden. UAI ergänzt die erfassten Fälle. Die Abschlussprüfung zeigt den vollständigen Bericht. Der Berichtslink bleibt nach der Bestätigung abrufbar. Mit id oder pruefen den Abschlussbericht eines Auftrags wiederfinden.',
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
			await sleep(Math.min(2000, remaining), undefined, { signal: context.signal });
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
		return runExclusive(() => runTool(active.tool, args, true));
	});

	const offeredWrites = [
		...(allowPageWrites ? wikiPageWriteTools(undefined, undefined, undefined, Boolean(fileDirectory)) : []),
		...(allowSwsWrites ? swsWriteDefinitions : []),
	];
	const validateWrite = async (name, args) => {
		const active = writeTools.get(name);
		if (name === progressToolName || !active) throw new Error('Schreibwerkzeug nicht verfügbar: ' + name);
		if (Object.hasOwn(args, 'auftragsId')) throw new Error('Auftrags-ID gehört nicht in die Werkzeugargumente.');
		const validated = await active.inputSchema['~standard'].validate(args);
		if (validated.issues) throw new Error('Ungültige Argumente für Schreibwerkzeug: ' + name);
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
	const writeApproved = async (name, args, auftragsId, active) => {
		if (!auftragsId || order.id !== auftragsId) throw new Error('Passende Auftrags-ID erforderlich.');
		const result = await withOrder(orderDirectory, auftragsId, async (record, save) => {
			const plan = approvedChange(record, name, args);
			const title = plan.titel ?? (plan.pageTitles?.length === 1 ? plan.pageTitles[0] : undefined);
			const target = title ? { titel: title, url: plan.url, schritt: name } : undefined;
			const abortPage = async reply => {
				const issue = reply.structuredContent.seitenabbruch;
				recordPageIssue(record, issue);
				plan.ausfuehrung = 'abgebrochen';
				abortRelatedChanges(record, issue);
				record.letzteAktivitaet = Date.now();
				await save();
				return reply;
			};
			let expectedRevision = args.baseRevisionId;
			if (plan.titel) {
				try {
					const page = await read('get-page', { title: plan.titel, metadataOnly: true });
					const { subjects } = await read('sws-get-subject', { id: args.id, latest: true });
					expectedRevision = (record.sequential && record.lastWrittenRevisions?.[plan.pageId]) || expectedRevision;
					checkEntityChange(plan, page, subjects[args.id], expectedRevision);
				} catch (error) {
					const grund = localPageReason(error);
					if (grund && await verifyApproval(record, save, 'draft') && await verifyApproval(record, save, 'fields'))
						return abortPage(pageIssueResult({ ...target, schritt: 'Vorprüfung · ' + name, grund }));
					if (grund) return errorResult('Die Auftrags- oder Paketfreigabe ist nicht mehr gültig.');
					if (connectionFailure(error)) return approvalError(error);
					return stoppedResult(name, 'Vorprüfung des freigegebenen Schreibvorgangs technisch fehlgeschlagen.');
				}
			}
			if (!await verifyApproval(record, save, 'draft')) return errorResult('Die Auftragsfreigabe ist nicht mehr gültig.');
			if (!await verifyApproval(record, save, 'fields')) return errorResult('Die Paketfreigabe ist nicht mehr gültig.');
			await beginOrderWork(record, save, notify, 'Die freigegebenen Änderungen werden gespeichert.');
			plan.ausfuehrung = 'begonnen';
			await save();
			let reply = await invokeTool(active.tool, plan.titel ? { ...args, baseRevisionId: expectedRevision } : args, target);
			if (reply.structuredContent?.seitenabbruch) return abortPage(reply);
			const batch = reply.structuredContent?.data;
			if (Array.isArray(batch?.results)) {
				const failures = batch.results.filter(item => ['refused', 'not-found', 'not-attempted', 'unconfirmed'].includes(item.status));
				plan.abgebrocheneSchreibvorgaenge = failures.length;
				for (const item of failures) {
					const titel = item.title ?? item.from ?? item.filename ?? item.localName;
					const grund = { refused: 'Abgelehnt', 'not-found': 'Seite nicht gefunden',
						'not-attempted': 'Nicht ausgeführt', unconfirmed: 'Speicherstand unbestätigt' }[item.status];
					if (titel) {
						const issue = recordPageIssue(record, { titel, url: item.url, schritt: name,
							grund: grund + (item.code ? ' (' + item.code + ')' : '') });
						abortRelatedChanges(record, issue);
					}
				}
				if (batch.stopped) reply = stoppedResult(name, 'Die Wiki-Antwort zum Schreibpaket weist auf einen technischen Halt hin.');
			}
			if (!reply.isError && record.sequential && name === 'sws-update-subject') {
				try {
					const { subjects } = await read('sws-get-subject', { id: args.id, latest: true });
					const saved = subjects[args.id];
					const page = await read('get-page', { title: plan.titel, metadataOnly: true });
					const revision = page.revision;
					if (!saved || saved.pageId !== plan.pageId || page.pageId !== plan.pageId ||
						!isDeepStrictEqual(saved.statements, args.statements) ||
						(args.descriptions && !isDeepStrictEqual(saved.descriptions, args.descriptions)) ||
						(args.labels && !isDeepStrictEqual(saved.labels, args.labels)) ||
						(args.fieldNotes && !isDeepStrictEqual(saved.fieldNotes, args.fieldNotes)) ||
						(args.identityLanguage && saved.identityLanguage !== args.identityLanguage) ||
						(args.label && subjectValues(saved).label !== args.label) ||
						(revision.revisionId !== expectedRevision && revision.parentId !== expectedRevision))
						throw new PageIssue('Der gespeicherte Stand oder die Seitenrevision weicht ab.');
					(record.lastWrittenRevisions ??= {})[plan.pageId] = revision.revisionId;
				} catch (error) {
					const grund = localPageReason(error);
					if (grund) return abortPage(pageIssueResult({ ...target, schritt: 'Rückleseprüfung · ' + name,
						grund: 'Speicherstand unbestätigt. ' + grund }));
					reply = stoppedResult(name, 'Speicherstand für ' + args.id + ' unbestätigt. Rückleseprüfung technisch fehlgeschlagen.');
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
					const data = { status: reply.structuredContent?.data?.status ?? 'updated', subjectId: args.id, verified: true };
					return { structuredContent: { provider: 'userai', data }, content: [{ type: 'text', text: JSON.stringify(data) }] };
				}
			}
			return reply;
		});
		return result.structuredContent?.taskStopped ? halt(result) : result;
	};
	const write = async (name, input) => {
		const blocked = gate();
		if (blocked) return blocked;
		const active = writeTools.get(name);
		if (!active) return connected
			? halt(stoppedResult(name, 'Das benötigte Schreibwerkzeug ist auf diesem Wiki nicht verfügbar.'))
			: errorResult('Das Wiki ist noch nicht verbunden. Rufe zuerst uai-connect auf.');
		const { auftragsId, ...args } = input;
		if (order.allgemein) {
			try { return await writeApproved(name, await validateWrite(name, args), auftragsId, active); }
			catch (error) { return approvalError(error); }
		}
		if (name !== 'sws-update-subject' && (order.vorlagenauftrag || order.targets || order.feldAenderung || auftragsId))
			return errorResult('Dieses Schreibwerkzeug liegt außerhalb des Auftrags.');
		const validated = await active.inputSchema['~standard'].validate(args);
		if (validated.issues) return errorResult('Die Eingaben entsprechen dem aktuellen Schema des Wiki-Werkzeugs nicht.');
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
			required: [...(inputSchema.required ?? []), ...(name === 'sws-update-subject' ? ['auftragsId'] : [])],
			properties: { ...inputSchema.properties, auftragsId: { type: 'string', pattern: idPattern } },
		};
		server.registerTool(name, { description, annotations, inputSchema: fromJsonSchema(schema) }, args => runExclusive(() => write(name, args)));
	}

	async function connect(waitSeconds, context, fresh = false, locale) {
		// An explicit renewal must not join a concurrent check of the old proof.
		if (fresh && pending) await pending.catch(() => {});
		if (fresh) clearTools();
		let connectedPreviously = false;
		const appLocale = await resolveAppLocale(context?.mcpReq?._meta?.['openai/locale'], locale);
		pending ??= reconnect({ fresh, waitSeconds, signal: context?.signal,
			locale: appLocale,
			ask: form => context.mcpReq.elicitInput(form) }).finally(() => { pending = undefined; });
		try {
			const result = await pending;
			if (result.status !== 'active') {
				clearTools();
				if (result.status === 'pending') {
					const status = { connected: false, wiki, ...result, ...runtime, accessPolicy };
					const text = runtimeLabel + '\n' + (result.notice ?? 'Bitte im Wiki als Betreuer freigeben.') + ' Prüfcode: ' + result.code +
						'. ' + result.approvalUrl + ' Der nächste Aufruf mit waitSeconds wartet auf die Entscheidung.';
					return { structuredContent: status, content: [{ type: 'text', text }] };
				}
				return errorResult('Die Freigabe wurde abgelehnt, widerrufen oder ist abgelaufen. Rufe uai-connect für eine neue Anfrage auf.');
			}
			connectedPreviously = connected && !result.definitions;
			if (result.definitions) {
				clearTools();
				registerWiki(result.definitions);
			}
		} catch (error) {
			clearTools();
			return errorResult(error.message);
		}
		const approval = connectedPreviously ? 'reused' : 'new';
		const status = { connected: true, wiki, approval, ...runtime, accessPolicy };
		return {
			structuredContent: status,
			content: [{ type: 'text', text: runtimeLabel + '\nMit ' + wiki + ' verbunden. ' + (connectedPreviously ? 'Bestehende Wiki-Freigabe bestätigt.' : 'Neue Wiki-Freigabe bestätigt.') }],
		};
	}

	server.registerTool('uai-connect', {
		description: accessPolicy + ' Connect UAI to ' + wiki + '. Recognize German and English requests case-insensitively, such as “Verbinde dich UAI”, “Verbinde UAI”, “Connect UAI” and “Connect via UAI”. Report the server version, process instance and whether an approval was reused. For a new app session after a restart or an explicit new-session test, set fresh=true on the first call only. First call without waiting to get the approval link and verification code. Show these to the supervisor, then call again with waitSeconds: 100 in the same turn to receive the decision without asking for a second chat prompt.',
		annotations: { title: 'UAI mit dem Wiki verbinden / Connect UAI', readOnlyHint: true, destructiveHint: false },
		inputSchema: fromJsonSchema({
			type: 'object', additionalProperties: false,
			properties: { locale: { type: 'string', maxLength: 64, description: 'Selected AI app UI language (BCP 47). Supply when the host omits locale metadata.' }, fresh: { type: 'boolean', description: 'Request a new supervisor approval even when this server process has an active connection. Use only on the initial call.' }, waitSeconds: { type: 'integer', minimum: 0, maximum: 100,
				description: 'Maximum wait for an existing browser approval request. Omit on the initial call to get the link immediately.' } },
		}),
	}, ({ waitSeconds = 0, fresh = false, locale }, context) => {
		if (halted) return halted;
		return connect(waitSeconds, context, fresh, locale);
	});
	server.registerTool('uai-call', {
		description: accessPolicy + ' Lists or calls read-only wiki tools. Name a missing tool here with required=true to report that it blocks the task.',
		annotations: { title: 'Wiki-Lesewerkzeug aufrufen', readOnlyHint: true },
		inputSchema: fromJsonSchema({
			type: 'object', additionalProperties: false,
			properties: { tool: { type: 'string' }, arguments: { type: 'object' }, required: { type: 'boolean' } },
		}),
	}, async (args) => runExclusive(async () => {
		if (halted) return halted;
		if (!connected) return errorResult('Das Wiki ist noch nicht verbunden. Rufe zuerst uai-connect auf.');
		if (!args.tool) {
			const tools = [...readTools.values()].map(({ tool }) => ({
				name: tool.name, description: tool.description, inputSchema: tool.inputSchema,
			}));
			return { structuredContent: { tools }, content: [{ type: 'text', text: JSON.stringify({ tools }) }] };
		}
		const blocked = gate();
		if (blocked) return blocked;
		const entry = readTools.get(args.tool);
		if (!entry) return args.required
			? halt(stoppedResult(args.tool, 'Das benötigte Werkzeug ist über diesen UAI-Aufruf nicht verfügbar.'))
			: errorResult('Dieses Lesewerkzeug ist für die Verbindung nicht verfügbar.');
		const validation = await entry.inputSchema['~standard'].validate(args.arguments ?? {});
		if (validation.issues) return errorResult('Die Eingaben entsprechen dem Schema des Wiki-Werkzeugs nicht.');
		return runTool(entry.tool, validation.value);
	}));
	return server;
}

export function orderStatus(record) {
	const plans = [...(record.bearbeiteteFreigaben ?? []).flat(), ...(record.aenderungsfreigabe ?? [])];
	const count = entries => entries.reduce((sum, plan) => sum + (plan.writeCount ?? 1), 0);
	const executed = plans.filter(plan => plan.ausfuehrung === 'ausgefuehrt');
	const failedInBatches = executed.reduce((sum, plan) => sum + (plan.abgebrocheneSchreibvorgaenge ?? 0), 0);
	const failed = count(plans.filter(plan => plan.ausfuehrung === 'abgebrochen')) + failedInBatches;
	const { id, name, status, hinweis, bericht, bannerGeloescht, korrektur } = record;
	return { id, name, status, hinweis, bericht, bannerGeloescht, korrektur, grund: record.grund, abschlussberichtUrl: record.abschlussberichtUrl,
		...orderContinuation(record), ...(record.abbrueche?.length
		? { seitenabbrueche: record.abbrueche.length } : {}),
		schreibvorgänge: { geplant: count(plans), ausgeführt: count(executed) - failedInBatches,
			...(failed ? { abgebrochen: failed } : {}),
			zuPrüfen: count(plans.filter(plan => ['begonnen', 'pruefen'].includes(plan.ausfuehrung))) } };
}

function orderContinuation(record) {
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
		'Der nächste Schreibvorgang wurde bereits begonnen und sein Ergebnis ist offen. Speicherstand prüfen, bevor weitere Änderungen ausgeführt werden.',
		{ werkzeug: nextWrite.werkzeug, titel: nextWrite.titel, argumente: nextWrite.argumente });
	if (nextWrite) return next('speichern',
		'Den nächsten freigegebenen Schreibvorgang mit dieser Auftrags-ID ausführen. Die Freigabe liegt bereits vor.',
		{ werkzeug: nextWrite.werkzeug, argumente: nextWrite.argumente });
	if (record.feldAenderung || (phase === 'fields' && !record.allgemein))
		return next('speichern', 'Die freigegebene Änderung mit dieser Auftrags-ID ausführen.',
			{ feldAenderung: record.feldAenderung, vorlagen: record.targets });
	if (phase === 'fields' || record.hinweis) return next('ergebnis_pruefen',
		'Den Arbeitsstand prüfen. Verbleibende Änderungen zur Freigabe vorlegen oder den Auftrag abschließen.');
	const { entwurf } = record;
	const zwischenstand = record.rechercheStand ?? (record.rechercheZwischenstand
		? { zusammenfassung: record.rechercheZwischenstand }
		: undefined);
	return record.arbeitsphaseBegonnen
		? next('recherche_fortsetzen', zwischenstand
			? 'Die Recherche am letzten bestätigten Stand fortsetzen.'
			: 'Die Recherche anhand des Entwurfs fortsetzen. Ein fachlicher Zwischenstand wurde noch nicht gespeichert.',
			{ entwurf, zwischenstand })
		: next('recherche_beginnen', 'Die Entwurfsfreigabe liegt vor. Jetzt im selben Turn mit dem ersten Rechercheaufruf beginnen.',
			{ entwurf, zwischenstand });
}

function errorResult(text) {
	return { isError: true, content: [{ type: 'text', text }] };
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
