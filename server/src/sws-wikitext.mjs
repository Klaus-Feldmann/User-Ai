import { isDeepStrictEqual } from 'node:util';

export const swsWikitextGuide = [
	'Verwende im Wikitext #sws-value zum Anzeigen gespeicherter Werte und #sws-table für Tabellen.',
	'Verwende {{#sws-set:Einordnungsname=Wert}} für eine Seiteneinordnung. Der Aufruf gilt für die Seite, die ihn enthält oder per Vorlage einbindet.',
	'Der Aufruf ist standardmäßig unsichtbar. |show zeigt den Wert gemäß Datentyp, |show|nolink ohne Link.',
	'Lies vorhandene SWS-Seiteneinordnungen und ihre Datentypen mit sws-read-classifications. Eine solche Einordnung braucht keine SWS-Entität. Class-Zuordnungen sind davon unabhängig.',
	'Ab SWS 0.10 kann {{#sws-set-node:Feldname}} ein vorhandenes #sws-set-Feld als Knotenzusatz-Fallback auswählen; der normale #sws-set-Aufruf setzt weiterhin den Wert. Ein leeres Feld erzeugt keinen Zusatz.',
	'Verwende create-page oder update-page an der Wikitext-Quelle. Gib für die Rückleseprüfung swsSetCheck.pairs an. Für eine Vorlage setze title auf eine einbindende Wikiseite.',
].join(' ');

export const swsSetCheckSchema = {
	type: 'object', additionalProperties: false, oneOf: [{ required: ['pairs'] }, { required: ['fields'] }],
	description: 'Rückleseprüfung des SWS-Einordnungsindex über pairs. fields dient älteren SWS-Versionen. Der Wikitext-Schreibstand wird separat bestätigt.',
	properties: {
		title: { type: 'string', minLength: 1, maxLength: 255, description: 'Bei Vorlagen eine einbindende Wikiseite. Ohne Angabe wird die bearbeitete Seite geprüft.' },
		pairs: { type: 'array', minItems: 1, maxItems: 20, uniqueItems: true, items: {
			type: 'object', additionalProperties: false, required: ['name', 'value'],
			properties: {
				name: { type: 'string', minLength: 1, maxLength: 255, description: 'Name der Einordnung.' },
				value: { type: 'string', minLength: 1, maxLength: 4096, description: 'Exakter gespeicherter Rohwert.' },
				present: { type: 'boolean', description: 'Standard true. false prüft die Entfernung dieses Paars.' },
			},
		} },
		fields: { type: 'array', minItems: 1, maxItems: 20, uniqueItems: true, items: {
			type: 'object', additionalProperties: false, required: ['field', 'value'],
			properties: {
				field: { type: 'string', minLength: 1, maxLength: 255, description: 'Exakter SWS-Feldschlüssel.' },
				value: { description: 'Gespeicherter SWS-Wert in API-Form, etwa ["Auswahl-ID"] bei einer Auswahl. Null prüft das Entfernen eines Wikitext-Werts.',
					type: ['array', 'number', 'boolean', 'null'], items: { type: 'string', maxLength: 5000 }, maxItems: 40 },
			},
		} },
	},
};

export function projectSwsFields(data, fields) {
	const project = subjects => Object.fromEntries(Object.entries(subjects ?? {}).map(([id, subject]) => {
		const pick = values => Object.fromEntries(fields.filter(key => Object.hasOwn(values ?? {}, key))
			.map(key => [key, values[key]]));
		return [id, {
			...subject,
			statements: pick(subject.statements),
			...(subject.wikitextStatements === undefined ? {} : { wikitextStatements: pick(subject.wikitextStatements) }),
		}];
	}));
	return { ...data, subjects: project(data.subjects),
		...(data.referencedSubjects === undefined ? {} : { referencedSubjects: project(data.referencedSubjects) }) };
}

export function classificationKey({ name, value }) {
	return JSON.stringify([name.trim().normalize('NFC'), value.trim().normalize('NFC')]);
}

async function verifyClassifications(read, check, pageId, title, revisionId) {
	const target = check.title ? { title: check.title } : { pageId };
	const result = { titel: check.title ?? title };
	let data;
	try {
		data = await read('sws-read-classifications', target);
	} catch {
		return { ...result, status: 'unbestaetigt', grund: 'SWS-Einordnungen konnten nicht gelesen werden.' };
	}
	if (data?.indexStatus !== 'current' || !Array.isArray(data.rows) ||
		(!check.title && revisionId !== undefined && data.revisionId !== revisionId)) {
		return { ...result, status: 'unbestaetigt', grund: 'Einordnungsindex der Zielrevision noch nicht bestätigt.' };
	}
	const indexed = new Set(data.rows.map(classificationKey));
	const paare = check.pairs.map(pair => ({
		name: pair.name, value: pair.value, present: pair.present !== false,
		status: indexed.has(classificationKey(pair)) === (pair.present !== false) ? 'bestaetigt' : 'unbestaetigt',
	}));
	return { ...result, status: paare.every(pair => pair.status === 'bestaetigt') ? 'bestaetigt' : 'unbestaetigt', paare };
}

export async function verifySwsSet(read, check, pageId, title, revisionId) {
	if (check.pairs) return verifyClassifications(read, check, pageId, title, revisionId);
	const target = check.title ? { title: check.title } : { pageId };
	const result = { titel: check.title ?? title };
	let data;
	try {
		data = await read('sws-get-page-subjects', target);
	} catch {
		return { ...result, status: 'unbestaetigt', grund: 'SWS-Hauptentität konnte nicht gelesen werden.' };
	}
	const subject = data?.subjects?.[data.mainSubjectId];
	if (!subject) return { ...result, status: 'unbestaetigt', grund: 'Keine lesbare SWS-Hauptentität.' };
	let definition;
	if (check.fields.some(({ field, value }) => value === null &&
		!Object.hasOwn(subject.statements ?? {}, field) && !Object.hasOwn(subject.wikitextStatements ?? {}, field))) {
		const name = typeof subject.schema === 'string' ? subject.schema : subject.schema?.id ?? subject.schema?.name;
		if (name) {
			try {
				definition = (await read('sws-get-schema', { name })).schema?.propertyDefinitions;
			} catch {
				// Absence can only be verified for a known field.
			}
		}
	}
	const felder = check.fields.map(({ field, value }) => {
		const fromWikitext = Object.hasOwn(subject.wikitextStatements ?? {}, field) ? subject.wikitextStatements[field] : null;
		const manual = Object.hasOwn(subject.statements ?? {}, field) ? subject.statements[field] : null;
		const hasManual = manual != null && !(Array.isArray(manual.value) && manual.value.length === 0);
		const verified = value === null ? fromWikitext === null && (manual !== null || Object.hasOwn(definition ?? {}, field))
			: !hasManual && fromWikitext !== null && isDeepStrictEqual(fromWikitext.value, value);
		return { feld: field, status: verified ? 'bestaetigt' : (hasManual && value !== null ? 'entitaetseditor' : 'unbestaetigt') };
	});
	return { ...result, status: felder.every(field => field.status === 'bestaetigt') ? 'bestaetigt' : 'unbestaetigt', felder };
}

export function swsSetReport(check) {
	if (!check) return [];
	const states = { bestaetigt: 'bestätigt', unbestaetigt: 'noch nicht bestätigt', entitaetseditor: 'Wert aus dem Entitätseditor' };
	const details = check.grund ?? (check.paare
		? check.paare.map(({ name, value, present, status }) =>
			name + ' = ' + value + ' (' + (present ? '' : 'Entfernung ') + states[status] + ')')
		: check.felder.map(({ feld, status }) => feld + ' (' + states[status] + ')')).join(', ');
	return ['  #sws-set · ' + check.titel + ' · ' + details];
}
