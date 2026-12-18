import { splitPageBatch } from './page-batches.mjs';
import { isDeepStrictEqual } from 'node:util';
import { localPageReason, PageIssue, settledChange } from './page-issues.mjs';
import { mergeSchemaFields, readSchemaRevision, schemaUpdateTool } from './sws-schema-write.mjs';

export const maxOrderPages = 1000;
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
			label: { type: 'string', description: 'Neue SWS-Benennung. Weglassen, um den bisherigen Wert zu erhalten.' },
			beleg: { type: 'string', description: 'Beleg für die Änderung in der Schreibvorschau.' },
			descriptions: { type: 'object', additionalProperties: { type: 'string' } },
			felder: { type: 'object', additionalProperties: {
				type: 'object', additionalProperties: false, required: ['propertyType', 'value'],
				properties: { propertyType: { type: 'string', minLength: 1 }, value: {} },
			} },
		},
	},
};

export function duplicateSwsIds(proposals) {
	const seen = new Set();
	const duplicates = new Set();
	for (const { id } of proposals.filter(item => typeof item?.id === 'string' && item.id.trim())) {
		if (seen.has(id)) duplicates.add(id);
		seen.add(id);
	}
	return duplicates;
}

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
	if (pages.size > maxOrderPages) throw new Error('Ein Änderungsauftrag darf höchstens ' + maxOrderPages.toLocaleString('de-DE') + ' unterschiedliche Seiten ändern.');
	return { pages: pages.size, writes };
}

export async function prepareChanges(read, validateWrite, changes, onPageIssue, compact = false, schemas = new Map()) {
	const plans = [];
	const seen = [];
	const readSchema = async name => {
		if (!schemas.has(name)) schemas.set(name, (await read('sws-get-schema', { name })).schema);
		return schemas.get(name);
	};
	const duplicates = duplicateSwsIds(compact ? changes : changes
		.filter(entry => entry.werkzeug === 'sws-update-subject').map(entry => entry.argumente));
	for (const [index, entry] of changes.entries()) {
		const werkzeug = compact ? 'sws-update-subject' : entry.werkzeug;
		let args;
		try {
			args = compact ? entry : await validateWrite(werkzeug, entry.argumente, { prepareBatch: true });
		} catch (error) {
			const target = [entry.argumente.title, entry.argumente.id].find(value => typeof value === 'string' && value.trim());
			const grund = localPageReason(error);
			if (!onPageIssue || !grund) throw error;
			onPageIssue({ titel: target ?? 'Vorschlag ' + (index + 1), schritt: 'Vorbereitung · ' + werkzeug, grund });
			continue;
		}
		if (werkzeug === 'sws-update-subject' && duplicates.has(args.id)) {
			const grund = 'Mehrere Vorschläge für dieselbe Entitäts-ID. Einen gemeinsamen Vorschlag vorlegen.';
			if (!onPageIssue) throw new PageIssue(grund);
			onPageIssue({ titel: args.id, schritt: 'Vorbereitung · ' + werkzeug, grund });
			continue;
		}
		const parts = splitPageBatch(werkzeug, args);
		for (const part of parts) {
			if (seen.some(plan => plan.werkzeug === werkzeug && isDeepStrictEqual(plan.argumente, part)))
				throw new Error('Denselben Schreibvorgang nur einmal pro Freigabe vorlegen.');
			seen.push({ werkzeug, argumente: part });
		}
		if (werkzeug !== 'sws-update-subject') {
			try {
				if (werkzeug === schemaUpdateTool) {
					const page = await read('get-page', { title: args.title, metadataOnly: true });
					if (page.title !== args.title || page.revision?.revisionId !== args.baseRevisionId)
						throw new PageIssue('Schematitel oder Ausgangsrevision weicht ab.');
					const base = await read('get-revision', { revisionId: args.baseRevisionId });
					if (base.pageId !== page.pageId) throw new PageIssue('Die Ausgangsrevision gehört nicht zur Schemaseite.');
					const current = readSchemaRevision(base.revision);
					const updated = mergeSchemaFields(current, args.propertyDefinitions, args.nodeField);
					plans.push({ werkzeug, argumente: args, pageTitles: [page.title], schemaPageId: page.pageId, url: page.url,
						writeCount: 1, diff: { Schema: page.title, Ausgangsrevision: args.baseRevisionId,
							Schemafelder: fieldDiff(current.propertyDefinitions, updated.propertyDefinitions),
							...(args.nodeField !== undefined ? { Knotenzusatzfeld: { bisher: current.nodeField ?? null,
								vorgesehen: updated.nodeField ?? null } } : {}),
							Bearbeitungskommentar: args.comment } });
					continue;
				}
				for (const part of parts) {
					const pageTitles = await targets(read, werkzeug, part);
					const writeCount = part.moves?.length ?? part.titles?.length ?? part.files?.length ?? 1;
					plans.push({ werkzeug, argumente: part, pageTitles, writeCount });
				}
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
			const page = await read('get-page-by-id', { pageId: current.pageId });
			url = page.url;
			if (compact) {
				const { id, baseRevisionId, comment, descriptions, felder, label } = entry;
				if (label === undefined && !Object.keys(descriptions ?? {}).length && !Object.keys(felder ?? {}).length)
					throw new PageIssue('Keine Änderung an Benennung, Feldern oder Beschreibungen angegeben.');
				args = await validateWrite(werkzeug, {
					id, baseRevisionId, ...(comment === undefined ? {} : { comment }),
					fieldKeyVersion: current.fieldKeyVersion, label: label ?? current.label ?? '',
					statements: { ...current.statements, ...felder },
					...(descriptions ? { descriptions: { ...current.descriptions, ...descriptions } } : {}),
				});
			}
			const plan = await prepareEntityChange(read, readSchema, werkzeug, args, current, page);
			if (compact) {
				const before = current.label || current.displayName || current.pageTitle;
				plan.diff.Vorschau = {
					Benennung: {
						bisher: before,
						vorgesehen: args.label || (current.label ? current.pageTitle : before),
						beibehalten: (current.label ?? '') === args.label,
					},
				};
				delete plan.diff.Identität.Bezeichnung;
				if (plan.schema === 'S11') {
					delete plan.diff.Felder.FK2;
					const bisher = current.statements.FK2?.value ?? null;
					const vorgesehen = args.statements.FK2?.value ?? null;
					plan.diff.Vorschau.Kurzbeschreibung = { bisher, vorgesehen, beibehalten: isDeepStrictEqual(bisher, vorgesehen) };
				}
				if (entry.beleg) plan.diff.Vorschau.Beleg = entry.beleg;
			}
			plans.push(plan);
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

function subjectDifferences(saved, expected, before = {}) {
	const compared = [
		['statements', saved.statements, expected.statements],
		['descriptions', saved.descriptions ?? {}, expected.descriptions ?? before.descriptions],
		['labels', saved.labels ?? {}, expected.labels],
		['fieldNotes', saved.fieldNotes ?? {}, expected.fieldNotes ?? before.fieldNotes],
		['identityLanguage', saved.identityLanguage, expected.identityLanguage ?? before.identityLanguage],
	];
	return compared.flatMap(([key, actual, wanted]) => {
		if (wanted === undefined || isDeepStrictEqual(actual, wanted)) return [];
		if (actual && wanted && typeof actual === 'object' && typeof wanted === 'object')
			return Object.keys(fieldDiff(actual, wanted)).map(field => key + '.' + field);
		return [key];
	});
}

export async function verifyPageWrite(read, saved, args) {
	const revisionId = saved?.revisionId ?? (saved?.noChange ? args.baseRevisionId : undefined);
	if (!Number.isSafeInteger(revisionId)) throw new PageIssue('Das Wiki hat keine gespeicherte Revision gemeldet.');
	const { pageId, revision } = await read('get-revision', { revisionId });
	// Mirror MediaWiki TextContent::normalizeLineEndings, including PHP rtrim's ASCII characters.
	const expectedSource = args.source.replace(/[ \t\n\r\v\0]+$/, '').replace(/\r\n?/g, '\n');
	if (pageId !== saved.pageId || revision?.revisionId !== revisionId ||
		(revision.source !== args.source && revision.source !== expectedSource))
		throw new PageIssue('Die zurückgelesene Seitenrevision oder ihr Wikitext weicht ab.');
	return { pageId, revisionId };
}

export async function verifySchemaWrite(read, saved, plan) {
	const args = plan.argumente;
	const revisionId = saved?.revisionId ?? (saved?.noChange ? args.baseRevisionId : undefined);
	if (!Number.isSafeInteger(revisionId) || saved.pageId !== plan.schemaPageId)
		throw new PageIssue('Das Wiki hat keine gespeicherte Schemarevision gemeldet.');
	const base = await read('get-revision', { revisionId: args.baseRevisionId });
	const current = await read('get-revision', { revisionId });
	if (base.pageId !== plan.schemaPageId || current.pageId !== plan.schemaPageId ||
		current.revision?.revisionId !== revisionId ||
		(revisionId !== args.baseRevisionId && current.revision.parentId !== args.baseRevisionId))
		throw new PageIssue('Die zurückgelesene Schemarevision folgt nicht auf die freigegebene Ausgangsrevision.');
	const expected = mergeSchemaFields(readSchemaRevision(base.revision), args.propertyDefinitions, args.nodeField);
	if (!isDeepStrictEqual(readSchemaRevision(current.revision), expected))
		throw new PageIssue('Die gespeicherten Schemafelder weichen von der Freigabe ab.');
	return { status: 'bestaetigt', revisionId, ...(revisionId === args.baseRevisionId ? { unveraendert: true } : {}) };
}

export async function verifyEntityWrite(read, plan, page, saved) {
	const args = plan.argumente;
	if (!saved || saved.id !== args.id || saved.pageId !== plan.pageId || page.pageId !== plan.pageId ||
		page.title !== plan.titel || saved.schema?.id !== plan.schema)
		throw new PageIssue('Seite, Entität oder Schema weicht von der Freigabe ab.');
	const differences = subjectDifferences(saved, args, plan.beforeSubject);
	if ((saved.label ?? '') !== (args.label ?? '')) differences.push('label');
	for (const expected of args.dependentSubjects ?? []) {
		const { subjects } = await read('sws-get-subject', { id: expected.id, latest: true });
		const child = subjects?.[expected.id];
		if (!child || child.pageId !== plan.pageId) differences.push('dependentSubjects.' + expected.id);
		else differences.push(...subjectDifferences(child, expected).map(key => 'dependentSubjects.' + expected.id + '.' + key));
	}
	if (differences.length) throw new PageIssue('Abweichende Werte: ' + differences.join(', ') + '.');
	const { revisionId, parentId } = page.revision;
	const expectedRevision = plan.erwarteteRevision;
	if (!Number.isSafeInteger(revisionId) || (revisionId !== expectedRevision && parentId !== expectedRevision))
		throw new PageIssue('Die zurückgelesene Revision folgt nicht auf die freigegebene Ausgangsrevision.');
	return { status: 'bestaetigt', revisionId, ...(revisionId === expectedRevision ? { unveraendert: true } : {}) };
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
