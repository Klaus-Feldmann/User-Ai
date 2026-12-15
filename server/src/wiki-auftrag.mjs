import { createHash, randomUUID } from 'node:crypto';
import { mkdir, readFile, rename, writeFile } from 'node:fs/promises';
import { join } from 'node:path';

import { bannerText, draftText, fieldReviewText } from './auftrag.mjs';
import { checkOrderLimits, maxReviewBytes, prepareChanges } from './order-changes.mjs';
import { idPattern, prepare, withOrder } from './template-order.mjs';
import { abortRelatedChanges, excludeAbortedPages, pageAlreadyAborted, recordPageIssue, settledChange } from './page-issues.mjs';
import { formatOrderReport } from './order-report.mjs';
import { verifySwsSet } from './sws-wikitext.mjs';

export async function beginOrderWork(record, save, notify, summary) {
	if (record.arbeitsphaseBegonnen) return;
	await notify(record.name, 'running', summary);
	record.arbeitsphaseBegonnen = true;
	record.letzteAktivitaet = Date.now();
	await save?.();
}

const researchSummary = 'Seiten und Daten werden ermittelt und geprüft.';
const researchIntervalMs = 30_000;

export async function noteResearchActivity(record, save, notify, now = Date.now()) {
	if (record.arbeitsphaseBegonnen && now - (record.rechercheGemeldet ?? 0) < researchIntervalMs) return;
	await notify(record.name, 'running', record.rechercheZwischenstand ?? researchSummary);
	record.arbeitsphaseBegonnen = true;
	record.rechercheGemeldet = now;
	record.letzteAktivitaet = now;
	await save();
}

export function canResumePreparation(record) {
	return record.status === 'unterbrochen' && record.allgemein && !record.review &&
		!record.aenderungsfreigabe?.some(plan => !settledChange(plan)) &&
		(record.wiederaufnahme === 'vorbereitung' ||
			(record.rechercheStand && /^Ungültige Argumente für Schreibwerkzeug: sws-update-subject(?:$| ·)/u.test(record.grund ?? '')));
}

export async function pausePreparation(record, save, notify, error, resumable) {
	if (error.code === 'userai-connection-required' || error.cause?.code === 'userai-connection-required') throw error;
	record.status = 'unterbrochen';
	record.grund = bannerText(error.message);
	if (resumable) record.wiederaufnahme = 'vorbereitung';
	await save();
	await notify(record.name, 'paused', record.grund);
	throw error;
}

async function readPendingDraft(directory, path) {
	let id;
	try {
		id = await readFile(path, 'utf8');
	} catch (error) {
		if (error.code === 'ENOENT') return;
		throw error;
	}
	if (!new RegExp(idPattern).test(id)) return;
	const record = JSON.parse(await readFile(join(directory, id + '.json'), 'utf8'));
	if (record.review?.phase === 'draft' &&
		(!record.review.expiresAt || record.review.expiresAt * 1000 > Date.now())) return id;
}

export async function wikiAuftrag(args, services) {
	const { directory, allocate, notify, read, clearReport, review, validateWrite, validateProposals, checkInlineProposals, verifyApproval, rememberOrder } = services;
	let changes = args.aenderungen ?? args.swsVorschlaege;
	if (args.aenderungen && args.swsVorschlaege) throw new Error('Nur eine Form der Änderungsliste pro Aufruf angeben.');
	if (!directory) throw new Error('Der Auftragsspeicher ist nicht eingerichtet.');
	if (!args.id) {
		const entwurf = args.entwurf?.trim();
		if (!entwurf || args.aktion || args.bericht || args.ausgesparteListe !== undefined || changes || args.seitenabbruch || args.waitSeconds !== undefined)
			throw new Error('Vollständigen Auftragsentwurf vorlegen.');
		if (args.feldAenderung && (args.vorlagenauftrag || args.vorlagen || !Object.hasOwn(args.feldAenderung, 'value')))
			throw new Error('Einzelfeldauftrag mit Feldwert separat von einer Vorlagenanreicherung vorlegen.');
		await mkdir(directory, { recursive: true, mode: 0o700 });
		// The account-wide work lock also covers draft allocation across MCP processes.
		const draftKey = createHash('sha256').update(JSON.stringify([
			entwurf, args.begruendungDerAbweichung?.trim(), Boolean(args.vorlagenauftrag || args.vorlagen),
			args.vorlagen, args.feldAenderung,
		])).digest('hex');
		const draftPath = join(directory, '.draft-' + draftKey);
		const existing = await readPendingDraft(directory, draftPath);
		if (existing) return wikiAuftrag({ id: existing }, services);
		const { number, user } = await allocate();
		const record = {
			id: randomUUID(), name: user + ' · Auftrag ' + number, entwurf,
			...(args.begruendungDerAbweichung ? { begruendungDerAbweichung: args.begruendungDerAbweichung.trim() } : {}),
			vorlagenauftrag: Boolean(args.vorlagenauftrag || args.vorlagen),
			allgemein: !args.vorlagenauftrag && !args.vorlagen && !args.feldAenderung,
			sequential: true,
			status: 'ausstehend',
			...(args.vorlagen ? { selection: args.vorlagen } : {}),
			...(args.feldAenderung ? { feldAenderung: args.feldAenderung } : {}),
			review: { id: randomUUID(), phase: 'draft' },
		};
		await writeFile(join(directory, record.id + '.json'), JSON.stringify(record), { flag: 'wx', mode: 0o600 });
		const draftTemporary = draftPath + '.' + record.id;
		await writeFile(draftTemporary, record.id, { flag: 'wx', mode: 0o600 });
		await rename(draftTemporary, draftPath);
		await rememberOrder?.(record.id);
		try {
			return await wikiAuftrag({ id: record.id }, services);
		} catch (error) {
			throw Object.assign(error, { orderId: record.id });
		}
	}
	if (args.entwurf !== undefined || args.vorlagenauftrag !== undefined || args.feldAenderung !== undefined ||
		(args.waitSeconds !== undefined && (args.aktion || args.vorlagen || changes || args.bericht)) ||
		(args.vorlagen && (changes || args.aktion || args.bericht)) ||
		(changes && (args.aktion || args.bericht)) ||
		((args.bericht || args.ausgesparteListe !== undefined) && args.aktion !== 'abschliessen') ||
		(args.seitenabbruch && (args.aktion || args.bericht || args.vorlagen || changes || args.waitSeconds !== undefined))) {
		throw new Error('Auftragsentscheidung separat abrufen.');
	}
	return withOrder(directory, args.id, async (record, save) => {
		const start = async (phase, status) => {
			record.review = { id: randomUUID(), phase };
			record.status = status;
			delete record.freigabeErgebnis;
			await save();
		};
		const fields = async (selection, allgemein = false, compact = false, prepared) => {
			await notify(record.name, 'running', 'Die Änderungen werden für die Schreibfreigabe geprüft.');
			record.arbeitsphaseBegonnen = true;
			record.letzteAktivitaet = Date.now();
			await save();
			try {
				const report = issue => recordPageIssue(record, issue);
				const entries = compact && !prepared ? await checkInlineProposals(selection, report) : selection;
				record.candidates = prepared ?? (allgemein
					? await prepareChanges(read, validateWrite, entries, report, compact)
					: await prepare(read, selection, report));
			} catch (error) {
				await pausePreparation(record, save, notify, error, allgemein);
			}
			if (allgemein) {
				record.candidates = excludeAbortedPages(record, record.candidates);
				checkOrderLimits([...(record.bearbeiteteFreigaben ?? []).flat(), ...(record.aenderungsfreigabe ?? [])], record.candidates);
			} else {
				record.candidates = record.candidates.filter(target => !pageAlreadyAborted(record, target.titel));
			}
			if (!record.candidates.length) {
				delete record.candidates;
				record.hinweis = 'Keine zur Freigabe geeigneten Änderungen. Abbrüche sind erfasst.';
				await save();
				return;
			}
			if (Buffer.byteLength(fieldReviewText(record, record.candidates)) > maxReviewBytes)
				throw new Error('Der Prüftext überschreitet 2 MiB. Umfang des Auftrags verkleinern.');
			delete record.hinweis;
			await start('fields', 'feldfreigabe-ausstehend');
		};

		if (args.aktion !== 'anhalten' && ['freigegeben', 'feldfreigabe-ausstehend'].includes(record.status) &&
			!await verifyApproval(record, save, 'draft')) return record;
		// Treat another request during review as a status read. The pending proposal stays immutable.
		if (record.review && args.aktion !== 'anhalten') {
			args = { id: args.id };
			changes = undefined;
		}
		if (changes) {
			if (record.status !== 'freigegeben' || !record.allgemein)
				throw new Error('Kein offener Auftrag für diese Änderungsliste.');
			if (record.aenderungsfreigabe?.some(plan => !settledChange(plan)))
				throw new Error('Vorherige Änderungsliste zuerst vollständig abarbeiten.');
			const compact = args.swsVorschlaege !== undefined;
			const stored = record.rechercheStand?.daten;
			const proposals = typeof changes === 'string'
				? stored && Object.hasOwn(stored, changes) && stored[changes] : changes;
			const validated = compact ? await validateProposals(proposals) : changes;
			const cached = typeof changes === 'string' ? record.swsVorbereitung : undefined;
			if (typeof changes === 'string' && (cached?.liste !== changes || cached.offset !== validated.length))
				throw new Error('Die gespeicherten Vorschläge zuerst mit uai-sws-vorschlaege-pruefen vollständig vorbereiten.');
			await fields(validated, true, compact, cached?.plans);
		} else if (args.seitenabbruch) {
			if (record.status !== 'freigegeben') throw new Error('Kein offener Auftrag für diesen Seitenabbruch.');
			const { titel, schritt, grund } = args.seitenabbruch;
			if (![titel, schritt, grund].every(value => value.trim())) throw new Error('Titel, Schritt und Grund des Seitenabbruchs angeben.');
			const issue = recordPageIssue(record, { titel: titel.trim(), schritt: schritt.trim(), grund: grund.trim() });
			abortRelatedChanges(record, issue);
			await save();
		} else if (args.vorlagen) {
			if (record.status !== 'freigegeben' || !record.vorlagenauftrag || record.targets)
				throw new Error('Kein offener Vorlagenauftrag für diese Auswahl.');
			await fields(args.vorlagen);
		} else if (args.aktion === 'fortsetzen') {
			if (!canResumePreparation(record))
				throw new Error('Nur eine vor der Schreibfreigabe unterbrochene Vorbereitung kann fortgesetzt werden.');
			if (!await verifyApproval(record, save, 'draft')) return record;
			await notify(record.name, 'running', 'Auftrag wird am gespeicherten Stand fortgesetzt. Änderungen erneut zur Schreibfreigabe vorbereiten.');
			record.status = 'freigegeben';
			record.freigegebenePhase = 'draft';
			delete record.grund;
			delete record.hinweis;
			delete record.wiederaufnahme;
			delete record.candidates;
			await save();
		} else if (args.aktion === 'anhalten') {
			if (!['ausstehend', 'freigegeben', 'feldfreigabe-ausstehend', 'unterbrochen'].includes(record.status))
				throw new Error('Der Auftrag kann in diesem Status nicht angehalten werden.');
			if (record.review?.approvalUrl) await review.stop(record.review.id);
			await notify(record.name, 'stopped', 'Auftrag angehalten.');
			record.status = 'gestoppt';
			delete record.review;
			delete record.candidates;
			delete record.selection;
			await save();
		} else if (args.aktion === 'abschliessen') {
			if (['abgeschlossen', 'geprüft'].includes(record.status) && record.abschlussberichtUrl) return record;
			if (record.status !== 'freigegeben' || !args.bericht?.trim() || Buffer.byteLength(args.bericht) > 480)
				throw new Error('Zum Abschluss einen kurzen Bericht für einen freigegebenen Auftrag angeben.');
			if (record.sequential && record.aenderungsfreigabe?.some(plan => !settledChange(plan)))
				throw new Error('Offene Schreibvorgänge zuerst abschließen oder den Auftrag anhalten.');
			// Give already queued SWS processing another chance to finish without writing the page again.
			const deadline = Date.now() + 5000;
			const plans = [...(record.bearbeiteteFreigaben ?? []).flat(), ...(record.aenderungsfreigabe ?? [])];
			for (const plan of plans) {
				if (Date.now() >= deadline) break;
				const check = plan.argumente?.swsSetCheck;
				if (check && plan.ergebnis?.swsSet?.status === 'unbestaetigt') {
					plan.ergebnis.swsSet = await verifySwsSet(read, check, plan.ergebnis.pageId, plan.argumente.title, plan.ergebnis.revisionId);
				}
			}
			record.bericht = args.bericht.trim();
			record.abschlussbericht = formatOrderReport(record, record.bericht, args.ausgesparteListe);
			if (Buffer.byteLength(record.abschlussbericht) > maxReviewBytes)
				throw new Error('Der Abschlussbericht überschreitet 2 MiB.');
			record.reportToken = randomUUID();
			record.reportNotificationPending = true;
			await start('report', 'abgeschlossen');
		} else if (args.aktion === 'pruefen') {
			if (record.abschlussberichtUrl) return record;
			if (!['abgeschlossen', 'geprüft'].includes(record.status) || !record.bericht)
				throw new Error('Der Auftrag hat keinen Abschlussbericht.');
			await start('report', record.status);
		}
		if (!record.review) return record;

		const publish = async () => {
			const phase = record.review.phase;
			const text = phase === 'draft' ? draftText(record) :
				phase === 'fields' ? fieldReviewText(record, record.candidates) : record.abschlussbericht ?? record.bericht;
			const reply = await review.create(record.review.id, record.name, phase, text,
				phase === 'draft' ? record.begruendungDerAbweichung : undefined);
			if (reply.status === 'blocked') {
				delete record.review;
				delete record.candidates;
				delete record.selection;
				delete record.reportNotificationPending;
				record.status = phase === 'draft' ? 'gestoppt' : 'unterbrochen';
				record.grund = reply.task + ' hat bereits eine offene Auftragsprüfung im Wiki.';
				await save();
				throw Object.assign(new Error(record.grund), {
					code: 'userai-order-in-progress', task: reply.task, approvalUrl: reply.approvalUrl,
				});
			}
			if (phase === 'report' && record.reportNotificationPending) {
				await notify(record.name, 'completed', record.bericht, record.reportToken);
				delete record.reportNotificationPending;
				await save();
			}
			if (phase === 'draft' && reply.status === 'pending') {
				await notify(record.name, 'draft', 'Der Auftragsentwurf liegt im Wiki zur Freigabe vor.', record.review.id);
			}
			if (phase === 'fields' && reply.status === 'pending') {
				await notify(record.name, 'fields', 'Die konkreten Änderungen liegen im Wiki zur Freigabe vor.', record.review.id);
			}
			record.review.approvalUrl = reply.approvalUrl;
			if (phase === 'report') record.abschlussberichtUrl = reply.approvalUrl;
			record.review.expiresAt = reply.expiresAt;
			await save();
			return reply;
		};
		const answer = record.review.approvalUrl ? await review.status(record.review.id) : await publish();
		if (answer.status === 'pending') return record;
		const phase = record.review.phase;
		const approved = answer.status === 'approved' && !answer.feedback;
		if (phase === 'fields' && answer.status === 'expired') {
			const summary = 'Zeitüberschreitung bei der Schreibfreigabe. Dieses Paket wurde nicht gestartet. Änderungen unter derselben Auftrags-ID neu zur Freigabe vorlegen.';
			delete record.review;
			delete record.candidates;
			record.status = 'freigegeben';
			record.hinweis = summary;
			record.freigabeErgebnis = { phase, status: 'abgelaufen' };
			delete record.arbeitsphaseBegonnen;
			delete record.rechercheGemeldet;
			record.freigegebenePhase = 'draft';
			await save();
			await notify(record.name, 'approved', summary).catch(() => {});
			return record;
		}
		if (phase === 'report') {
			if (approved) {
				record.abschlussberichtUrl ??= record.review.approvalUrl;
				record.bannerGeloescht = await clearReport(record.name, record.reportToken, record.bericht);
				record.status = 'geprüft';
			}
			delete record.review;
			await save();
			return record;
		}

		if (answer.feedback) record.korrektur = answer.feedback;
		if (approved && record.allgemein)
			(record.freigabeIds ??= []).push(record.review.id);
		if (approved && phase === 'draft') record.entwurfsfreigabeId = record.review.id;
		if (approved && phase === 'fields') {
			record.paketfreigabeId = record.review.id;
			if (record.allgemein) {
				if (record.aenderungsfreigabe)
					(record.bearbeiteteFreigaben ??= []).push(record.aenderungsfreigabe);
				record.aenderungsfreigabe = record.candidates;
				delete record.lastWrittenRevisions;
				delete record.swsVorbereitung;
				delete record.schreibauftrag;
			}
			else record.targets = record.candidates;
		}
		const selection = approved && phase === 'draft' ? record.selection : undefined;
		if (approved) {
			record.freigegebenePhase = phase;
			record.freigegebenSeit = Date.now();
			delete record.arbeitsphaseBegonnen;
			delete record.rechercheGemeldet;
		} else {
			const expired = answer.status === 'expired';
			record.freigabeErgebnis = { phase, status: expired ? 'abgelaufen' : answer.feedback ? 'zurueckgestellt' : 'abgelehnt' };
			record.grund = expired
				? 'Zeitüberschreitung bei der Auftragsfreigabe. Der Auftrag wurde angehalten. Für einen neuen Versuch den Entwurf erneut vorlegen.'
				: answer.feedback || (phase === 'fields' ? 'Schreibfreigabe abgelehnt. Auftrag angehalten.' : 'Auftragsfreigabe abgelehnt. Auftrag angehalten.');
		}
		delete record.candidates;
		delete record.selection;
		delete record.review;
		record.status = approved ? 'freigegeben' : 'gestoppt';
		await save();
		if (approved) {
			await notify(record.name, 'approved', phase === 'draft'
				? 'Entwurf freigegeben. Die Bearbeitung hat noch nicht begonnen.'
				: 'Schreibfreigabe erteilt. Die Speicherung hat noch nicht begonnen.').catch(() => {});
		} else await notify(record.name, 'stopped', bannerText(record.grund)).catch(() => {});
		if (selection) await fields(selection);
		if (record.review) await publish();
		return record;
	});
}
