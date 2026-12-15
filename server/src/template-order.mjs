import { isDeepStrictEqual } from 'node:util';
import { mkdir, readFile, readlink, rename, symlink, unlink, writeFile } from 'node:fs/promises';
import { join } from 'node:path';
import { randomUUID } from 'node:crypto';
import { localPageReason, PageIssue } from './page-issues.mjs';

export const idPattern = '^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$';
export const selectionSchema = {
	type: 'array', minItems: 1,
	items: { type: 'object', additionalProperties: false, required: ['titel', 'beschreibung'],
		properties: {
			titel: { type: 'string', minLength: 1, maxLength: 255 },
			beschreibung: { type: 'string', minLength: 1, maxLength: 2000 },
			kurzbeschreibung: { type: 'string', minLength: 1, maxLength: 240 },
			klasse: { type: 'string', minLength: 1, maxLength: 120 },
		} },
};

export async function prepare(read, selection, onPageIssue) {
	if (!selection.length || new Set(selection.map(x => x.titel)).size !== selection.length)
		throw new Error('Mindestens eine Vorlage angeben. Jeder Titel darf nur einmal vorkommen.');
	const targets = [];
	for (const item of selection) {
		try {
			targets.push(await prepareTemplate(read, item));
		} catch (error) {
			const grund = localPageReason(error);
			if (!onPageIssue || !grund) throw error;
			onPageIssue({ titel: item.titel, schritt: 'Vorbereitung · Vorlagenauswahl', grund });
		}
	}
	return targets;
}

async function prepareTemplate(read, item) {
	const page = await read('get-page', { title: item.titel });
	if (page.title !== item.titel) throw new PageIssue('Seitenidentität stimmt nicht: ' + item.titel);
	const { mainSubjectId: id } = await read('sws-get-page-subjects', { pageId: page.pageId });
	if (!id) throw new PageIssue('Keine Hauptentität gefunden.');
	const subject = (await read('sws-get-subject', { id, latest: true })).subjects[id];
	if (!subject || subject.pageId !== page.pageId) throw new PageIssue('Entität nicht geeignet: ' + item.titel);
	const schema = (await read('sws-get-schema', { name: subject.schema.id })).schema.propertyDefinitions;
	const classId = item.klasse && schema.FK1?.options?.find(x => x.label === item.klasse)?.id;
	if (item.klasse && !classId) throw new PageIssue('Klasse fehlt im Schema.');
	if (item.kurzbeschreibung !== undefined && schema.FK2?.type !== 'text')
		throw new PageIssue('Kurzbeschreibung fehlt im Schema. Beliebige Felder mit aenderungen vorlegen.');
	return { ...item, id, schema: subject.schema.id, pageId: page.pageId, revision: page.revision.revisionId, classId };
}

export function validateReplacement(record, args, page, current) {
	if (record.status !== 'freigegeben') throw new Error('Auftrag ist nicht zur Bearbeitung freigegeben.');
	const target = record.targets?.find(x => x.id === args.id);
	if (!target || !current || current.id !== target.id || current.pageId !== target.pageId || page.pageId !== target.pageId ||
		page.title !== target.titel || (target.schema
			? current.schema.id !== target.schema
			: current.schema.id !== 'S11' || current.descriptions?.de ||
				!isDeepStrictEqual(current.statements.FQ1?.value, [target.source]))) throw new PageIssue('Ziel außerhalb des Auftrags.');
	if (target.revision !== page.revision.revisionId || args.baseRevisionId !== target.revision)
		throw new PageIssue('Die vorgelegte Revision hat sich geändert.');
	const statements = structuredClone(current.statements);
	if (target.kurzbeschreibung) statements.FK2 = { propertyType: 'text', value: [target.kurzbeschreibung] };
	if (target.classId) statements.FK1 = { propertyType: 'select', value: [target.classId] };
	if (!isDeepStrictEqual(args.statements, statements) || !isDeepStrictEqual(args.descriptions, { ...current.descriptions, de: target.beschreibung }) ||
		args.dependentSubjects !== undefined || args.fieldNotes !== undefined ||
		(args.label || '') !== (current.label || '') || (args.labels && !isDeepStrictEqual(args.labels, current.labels)) ||
		(args.identityLanguage && args.identityLanguage !== current.identityLanguage) || args.fieldKeyVersion !== current.fieldKeyVersion)
		throw new Error('Änderungen außerhalb der freigegebenen Feldwerte.');
}

export async function withAccountWork(directory, action) {
	await mkdir(directory, { recursive: true, mode: 0o700 });
	return withProcessLock(join(directory, '.work.lock'), 'Ein UAI-Arbeitsaufruf läuft bereits.', action);
}

export async function accountWorkIsActive(directory, owner) {
	const pid = owner?.match(/^([1-9]\d*)-[0-9a-f-]{36}$/)?.[1];
	return Boolean(pid && await lockOwner(join(directory, '.work.lock')) === owner && processExists(Number(pid)));
}

function orderPath(directory, id) {
	if (!new RegExp(idPattern).test(id)) throw new Error('Ungültige Auftrags-ID.');
	return join(directory, id + '.json');
}

export async function readOrderSnapshot(directory, id) {
	return JSON.parse(await readFile(orderPath(directory, id), 'utf8'));
}

export async function withOrder(directory, id, action) {
	const path = orderPath(directory, id);
	return withProcessLock(path + '.lock', 'Auftrag ist gesperrt. Laufenden Vorgang prüfen.', async () => {
		const record = JSON.parse(await readFile(path, 'utf8'));
		const save = async () => {
			const temp = path + '.' + randomUUID();
			await writeFile(temp, JSON.stringify(record), { flag: 'wx', mode: 0o600 });
			await rename(temp, path);
		};
		return await action(record, save);
	});
}

export async function withProcessLock(path, busy, action) {
	const owner = process.pid + '-' + randomUUID();
	for (;;) {
		try {
			await symlink(owner, path);
			break;
		} catch (error) {
			if (error.code !== 'EEXIST') throw error;
		}
		const previous = await lockOwner(path);
		if (!previous) continue;
		const pid = previous.match(/^([1-9]\d*)-[0-9a-f-]{36}$/)?.[1];
		if (!pid || processExists(Number(pid))) throw new Error(busy);
		// Serialize removal of this exact abandoned lock, even if another process starts between reads.
		await withProcessLock(path + '.reclaim-' + previous, busy, async () => {
			if (await lockOwner(path) === previous) await unlink(path);
		});
	}
	try { return await action(owner); }
	finally { await unlink(path); }
}

async function lockOwner(path) {
	try { return await readlink(path); }
	catch (error) {
		if (error.code === 'ENOENT') return null;
		if (error.code === 'EINVAL') return 'legacy-lock';
		throw error;
	}
}

function processExists(pid) {
	try { process.kill(pid, 0); return true; }
	catch (error) {
		if (error.code === 'ESRCH') return false;
		if (error.code === 'EPERM') return true;
		throw error;
	}
}
