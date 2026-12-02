import { isDeepStrictEqual } from 'node:util';
import { localPageReason, PageIssue, settledChange } from './page-issues.mjs';

export const maxOrderPages = 500;
export const maxOrderWrites = 1000;
export const maxReviewBytes = 2 * 1024 * 1024;

export const orderChangesSchema = {
	type: 'array', minItems: 1, maxItems: maxOrderWrites,
	items: {
		type: 'object', additionalProperties: false, required: ['werkzeug', 'argumente'],
		properties: {
			werkzeug: { type: 'string', minLength: 1, maxLength: 120 },
			argumente: { type: 'object', additionalProperties: true },
		},
	},
};

export const swsProposalsSchema = {
	type: 'array', minItems: 1, maxItems: maxOrderWrites,
	items: {
		type: 'object', additionalProperties: false, required: ['id', 'baseRevisionId'],
		properties: {
			id: { type: 'string', minLength: 1 },
			baseRevisionId: { type: 'integer', minimum: 1 },
			comment: { type: 'string' },
			descriptions: { type: 'object', additionalProperties: { type: 'string' } },
			felder: { type: 'object', additionalProperties: {
				type: 'object', additionalProperties: false, required: ['propertyType', 'value'],
				properties: { propertyType: { type: 'string', minLength: 1 }, value: {} },
			} },
		},
	},
};

function fieldDiff(before, after) {
	return Object.fromEntries([...new Set([...Object.keys(before), ...Object.keys(after)])]
		.filter(key => !isDeepStrictEqual(before[key], after[key]))
		.map(key => [key, { bisher: before[key] ?? null, vorgesehen: after[key] ?? null }]));
}

function normalizedTitle(title) {
	const text = title.normalize('NFC').trim().replace(/[ _]+/g, ' ');
	return text.slice(0, 1).toUpperCase() + text.slice(1);
}

async function targets(read, name, args) {
	const page = async title => {
		try {
			const resolved = await read('get-page', { title, metadataOnly: true });
			return normalizedTitle(resolved.title);
		} catch (error) {
			if (error.status !== 404) throw error;
			return normalizedTitle(title);
		}
	};
	if (['sws-create-subject', 'sws-set-main-subject'].includes(name)) {
		if (args.title) return [await page(args.title)];
		const resolved = await read('get-page-by-id', { pageId: args.pageId });
		return [normalizedTitle(resolved.title)];
	}
	if (name === 'sws-delete-subject') {
		const { subjects } = await read('sws-get-subject', { id: args.id, latest: true });
		const current = subjects[args.id];
		if (!current) throw new Error('Entität nicht gefunden: ' + args.id);
		return [normalizedTitle(current.pageTitle)];
	}
	const titles = args.moves?.flatMap(move => [move.from, move.to]) ?? args.titles ??
		(args.title ? [args.title] : undefined) ??
		(name === 'upload-files' ? args.files.map(file => 'File:' + file.localName) : []);
	const result = [];
	for (const title of titles) result.push(await page(title));
	return result;
}

export function checkOrderLimits(previous, pending = []) {
	const changes = [...previous, ...pending];
	const writes = changes.reduce((sum, plan) => sum + (plan.writeCount ?? 1), 0);
	if (writes > maxOrderWrites) throw new Error('Ein Auftrag erlaubt höchstens 1.000 Schreibvorgänge.');
	const pages = new Set(changes.flatMap(plan => plan.pageTitles ?? (plan.titel ? [normalizedTitle(plan.titel)] : [])));
	if (pages.size > maxOrderPages) throw new Error('Ein Änderungsauftrag darf höchstens 500 unterschiedliche Seiten ändern.');
	return { pages: pages.size, writes };
}

export async function prepareChanges(read, validateWrite, changes, onPageIssue, compact = false, schemas = new Map()) {
	const plans = [];
	const seen = [];
	const readSchema = async name => {
		if (!schemas.has(name)) schemas.set(name, (await read('sws-get-schema', { name })).schema);
		return schemas.get(name);
	};
	if (compact && new Set(changes.map(item => item.id)).size !== changes.length)
		throw new Error('Dieselbe Entität nur einmal pro Freigabe vorlegen.');
	for (const entry of changes) {
		const werkzeug = compact ? 'sws-update-subject' : entry.werkzeug;
		let args = compact ? entry : await validateWrite(werkzeug, entry.argumente);
		if (seen.some(plan => plan.werkzeug === werkzeug && (isDeepStrictEqual(plan.argumente, args) ||
			(werkzeug === 'sws-update-subject' && plan.argumente.id === args.id)))) {
			throw new Error('Denselben Schreibvorgang oder dieselbe Entität nur einmal pro Freigabe vorlegen.');
		}
		seen.push({ werkzeug, argumente: args });
		if (werkzeug !== 'sws-update-subject') {
			try {
				const pageTitles = await targets(read, werkzeug, args);
				const writeCount = args.moves?.length ?? args.titles?.length ?? args.files?.length ?? 1;
				plans.push({ werkzeug, argumente: args, pageTitles, writeCount });
			} catch (error) {
				const grund = localPageReason(error);
				const titel = args.title ?? args.id ?? (args.pageId ? 'Seiten-ID ' + args.pageId : undefined);
				if (!onPageIssue || !titel || !grund) throw error;
				onPageIssue({ titel, schritt: 'Vorbereitung · ' + werkzeug, grund });
			}
			continue;
		}
		let titel = args.id;
		let url;
		try {
			const { subjects } = await read('sws-get-subject', { id: args.id, latest: true });
			const current = subjects[args.id];
			if (!current) throw new PageIssue('Entität nicht gefunden: ' + args.id);
			titel = current.pageTitle;
			const page = await read('get-page', { title: titel, metadataOnly: true });
			url = page.url;
			if (compact) {
				const { id, baseRevisionId, comment, descriptions, felder } = entry;
				if (!Object.keys(descriptions ?? {}).length && !Object.keys(felder ?? {}).length)
					throw new PageIssue('Keine Änderung an Feldern oder Beschreibungen angegeben.');
				args = await validateWrite(werkzeug, {
					id, baseRevisionId, ...(comment === undefined ? {} : { comment }),
					fieldKeyVersion: current.fieldKeyVersion, label: current.label ?? '',
					statements: { ...current.statements, ...felder },
					...(descriptions ? { descriptions: { ...current.descriptions, ...descriptions } } : {}),
				});
			}
			plans.push(await prepareEntityChange(read, readSchema, werkzeug, args, current, page));
		} catch (error) {
			const grund = localPageReason(error);
			if (!onPageIssue || !grund) throw error;
			onPageIssue({ titel, url, schritt: 'Vorbereitung · ' + werkzeug, grund });
		}
	}
	return plans;
}

async function prepareEntityChange(read, readSchema, werkzeug, args, current, page) {
	const plan = { werkzeug, argumente: args, titel: page.title, url: page.url, pageId: page.pageId, schema: current.schema.id,
		pageTitles: [normalizedTitle(page.title)], writeCount: 1, beforeSubject: subjectValues(current) };
	checkEntityChange(plan, page, current);
	const schema = await readSchema(plan.schema);
	const fields = fieldDiff(current.statements, args.statements);
	for (const [key, entry] of Object.entries(fields)) {
		const field = Object.hasOwn(schema.propertyDefinitions, key) ? schema.propertyDefinitions[key] : undefined;
		if (entry.vorgesehen && field?.type !== entry.vorgesehen.propertyType)
			throw new PageIssue('Feld fehlt im Schema oder hat einen anderen Typ: ' + key);
		entry.bezeichnung = field?.labels?.de ?? key;
	}
	const validation = await read('sws-validate-subject', { id: args.id, statements: args.statements });
	const errors = validation.violations.filter(issue => issue.severity === 'error');
	if (errors.length) throw new PageIssue(args.id + ': ' + errors.map(issue => [issue.propertyName, issue.code].filter(Boolean).join(' ')).join(', '));
	plan.diff = {
		Felder: fields,
		Beschreibungen: fieldDiff(current.descriptions ?? {}, args.descriptions ?? current.descriptions ?? {}),
		Identität: fieldDiff(
			{ Bezeichnung: current.label ?? '', Sprachen: current.labels ?? {}, Standardsprache: current.identityLanguage },
			{ Bezeichnung: args.label ?? '', Sprachen: args.labels ?? current.labels ?? {},
				Standardsprache: args.identityLanguage ?? current.identityLanguage }),
	};
	if (args.fieldNotes !== undefined) plan.diff.Feldanmerkungen = args.fieldNotes;
	if (args.dependentSubjects !== undefined) plan.diff['Abhängige Entitäten'] = args.dependentSubjects;
	if (args.comment) plan.diff.Bearbeitungskommentar = args.comment;
	return plan;
}

export function subjectValues(subject) {
	return { statements: subject.statements, descriptions: subject.descriptions ?? {}, label: subject.label ?? '',
		labels: subject.labels ?? {}, identityLanguage: subject.identityLanguage, fieldNotes: subject.fieldNotes ?? {} };
}

export function checkEntityChange(plan, page, current, expectedRevision = plan.argumente.baseRevisionId) {
	const { argumente: args } = plan;
	if (!current || current.id !== args.id || current.pageId !== plan.pageId ||
		page.pageId !== plan.pageId || page.title !== plan.titel || current.schema.id !== plan.schema)
		throw new PageIssue('Seite, Entität oder Schema weicht von der Feldfreigabe ab.');
	if (expectedRevision !== page.revision.revisionId || args.fieldKeyVersion !== current.fieldKeyVersion ||
		(expectedRevision !== args.baseRevisionId && !isDeepStrictEqual(plan.beforeSubject, subjectValues(current))))
		throw new PageIssue('Seitenrevision oder Feldstand hat sich geändert: ' + plan.titel);
}

export function changeReviewText(plan) {
	const title = plan.titel
		? plan.titel + ' · ' + plan.argumente.id + ' · ' + plan.schema + ' · Revision ' + plan.argumente.baseRevisionId
		: plan.werkzeug;
	return title + '\n' + JSON.stringify(plan.diff ?? plan.argumente, null, 2);
}

export function approvedChange(record, name, args) {
	if (record.status !== 'freigegeben') throw new Error('Auftrag ist nicht zur Bearbeitung freigegeben.');
	const plan = record.aenderungsfreigabe?.find(entry =>
		entry.werkzeug === name && isDeepStrictEqual(entry.argumente, args));
	if (!plan) throw new Error('Schreibvorgang weicht von der konkreten Auftragsfreigabe ab.');
	if (plan.ausfuehrung) throw new Error('Dieser Schreibvorgang wurde bereits begonnen. Ergebnis zuerst prüfen.');
	if (record.sequential && record.aenderungsfreigabe.find(entry => !settledChange(entry)) !== plan)
		throw new Error('Zuerst den vorhergehenden freigegebenen Schreibvorgang abschließen.');
	return plan;
}
