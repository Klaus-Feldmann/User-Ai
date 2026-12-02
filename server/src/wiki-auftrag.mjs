import { randomUUID } from 'node:crypto';
import { mkdir, writeFile } from 'node:fs/promises';
import { join } from 'node:path';

import { bannerText, draftText, fieldReviewText } from './auftrag.mjs';
import { checkOrderLimits, maxReviewBytes, prepareChanges } from './order-changes.mjs';
import { prepare, withOrder } from './template-order.mjs';
import { abortRelatedChanges, excludeAbortedPages, formatPageIssues, pageAlreadyAborted, recordPageIssue, settledChange } from './page-issues.mjs';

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

export async function wikiAuftrag(args, services) {
	const { directory, allocate, notify, read, clearReport, review, validateWrite, validateProposals, verifyApproval } = services;
	const changes = args.aenderungen ?? args.swsVorschlaege;
	if (args.aenderungen && args.swsVorschlaege) throw new Error('Nur eine Form der Änderungsliste pro Aufruf angeben.');
	if (!directory) throw new Error('Der Auftragsspeicher ist nicht eingerichtet.');
	if (!args.id) {
		const entwurf = args.entwurf?.trim();
		if (!entwurf || args.aktion || args.bericht || changes || args.seitenabbruch || args.waitSeconds !== undefined)
			throw new Error('Vollständigen Auftragsentwurf vorlegen.');
		if (args.feldAenderung && (args.vorlagenauftrag || args.vorlagen || !Object.hasOwn(args.feldAenderung, 'value')))
			throw new Error('Einzelfeldauftrag mit Feldwert separat von einer Vorlagenanreicherung vorlegen.');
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
		await mkdir(directory, { recursive: true, mode: 0o700 });
		await writeFile(join(directory, record.id + '.json'), JSON.stringify(record), { flag: 'wx', mode: 0o600 });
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
		(args.bericht && args.aktion !== 'abschliessen') ||
		(args.seitenabbruch && (args.aktion || args.bericht || args.vorlagen || changes || args.waitSeconds !== undefined))) {
		throw new Error('Auftragsentscheidung separat abrufen.');
	}
	return withOrder(directory, args.id, async (record, save) => {
		const start = async (phase, status) => {
			record.review = { id: randomUUID(), phase };
			record.status = status;
			await save();
		};
		const fields = async (selection, allgemein = false, compact = false, prepared) => {
			await notify(record.name, 'running', 'Die Änderungen werden für die Schreibfreigabe geprüft.');
			record.arbeitsphaseBegonnen = true;
			record.letzteAktivitaet = Date.now();
			await save();
			try {
				const report = issue => recordPageIssue(record, issue);
				record.candidates = prepared ?? (allgemein
					? await prepareChanges(read, validateWrite, selection, report, compact)
					: await prepare(read, selection, report));
			} catch (error) {
				if (error.code === 'userai-connection-required' || error.cause?.code === 'userai-connection-required') throw error;
				record.status = 'unterbrochen';
				record.grund = bannerText(error.message);
				await save();
				await notify(record.name, 'paused', bannerText(error.message));
				throw error;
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
		if (record.review && ((args.aktion && args.aktion !== 'anhalten') || args.vorlagen || changes || args.seitenabbruch))
			throw new Error('Offene Entscheidung im Wiki treffen und unter derselben ID abrufen.');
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
			if (record.status !== 'freigegeben' || !args.bericht?.trim() || Buffer.byteLength(args.bericht) > 480)
				throw new Error('Zum Abschluss einen kurzen Bericht für einen freigegebenen Auftrag angeben.');
			if (record.sequential && record.aenderungsfreigabe?.some(plan => !settledChange(plan)))
				throw new Error('Offene Schreibvorgänge zuerst abschließen oder den Auftrag anhalten.');
			record.bericht = args.bericht.trim();
			const details = formatPageIssues(record.abbrueche);
			record.abschlussbericht = details ? record.bericht + '\n\nAbgebrochene Seiten\n' + details : record.bericht;
			if (Buffer.byteLength(record.abschlussbericht) > maxReviewBytes)
				throw new Error('Der Abschlussbericht überschreitet 2 MiB.');
			record.reportToken = randomUUID();
			record.reportNotificationPending = true;
			await start('report', 'abgeschlossen');
		} else if (args.aktion === 'pruefen') {
			if (record.status === 'geprüft' && record.abschlussberichtUrl) return record;
			if (!['abgeschlossen', 'geprüft'].includes(record.status) || !record.bericht)
				throw new Error('Der Auftrag hat keinen Abschlussbericht.');
			await start('report', record.status);
		}
		if (!record.review) return record;

		const publish = async () => {
			const phase = record.review.phase;
			if (phase === 'report' && record.reportNotificationPending) {
				await notify(record.name, 'completed', record.bericht, record.reportToken);
				delete record.reportNotificationPending;
				await save();
			}
			const text = phase === 'draft' ? draftText(record) :
				phase === 'fields' ? fieldReviewText(record, record.candidates) : record.abschlussbericht ?? record.bericht;
			const reply = await review.create(record.review.id, record.name, phase, text,
				phase === 'draft' ? record.begruendungDerAbweichung : undefined);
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
			const summary = 'Paketfreigabeanfrage abgelaufen. Änderungsliste erneut zur Freigabe vorlegen.';
			await notify(record.name, 'approved', summary);
			delete record.review;
			record.status = 'freigegeben';
			record.hinweis = summary;
			delete record.arbeitsphaseBegonnen;
			delete record.rechercheGemeldet;
			record.freigegebenePhase = 'draft';
			await save();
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
			await notify(record.name, 'stopped', bannerText(record.korrektur ||
				(answer.status === 'expired' ? 'Freigabeanfrage abgelaufen.' : record.entwurf)));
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
		}
		if (selection) await fields(selection);
		if (record.review) await publish();
		return record;
	});
}
