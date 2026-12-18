import { test } from 'node:test';
import assert from 'node:assert/strict';
import { mkdtemp, rm } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { prepare, validateReplacement } from '../src/template-order.mjs';
import { auftrag } from '../src/auftrag.mjs';

const item = { titel: 'Vorlage:Beispiel', beschreibung: 'Die Vorlage verlinkt einen Eintrag.' };
const page = { title: item.titel, pageId: 123, revision: { source: '[[Eintrag]]', revisionId: 45 } };
const statements = { FQ1: { value: ['dewiki'] }, FU1: { value: ['https://de.wikipedia.org/'] } };
const subject = { id: 'E1', fieldKeyVersion: 1, schema: { id: 'S11' }, pageId: 123, statements, descriptions: {} };
const read = async name => ({
	'get-page': page, 'get-category-members': { members: [page] },
	'sws-get-schema': { schema: { propertyDefinitions: { FQ1: { options: [{ label: 'Wikipedia (de)', id: 'dewiki' }] } } } },
	'sws-get-page-subjects': { mainSubjectId: 'E1' }, 'sws-get-subject': { subjects: { E1: subject } },
})[name];
test('Bindung an Auswahl, Quelle, Revision, Felder und Freigabe', async () => {
	const order = { targets: await prepare(read, [item]), status: 'freigegeben' };
	const args = { id: 'E1', statements, descriptions: { de: item.beschreibung }, baseRevisionId: 45, fieldKeyVersion: 1 };
	validateReplacement(order, args, page, subject);
	assert.throws(() => validateReplacement(order, { ...args, id: 'E3' }, page, subject));
	assert.throws(() => validateReplacement(order, { ...args, statements: { ...statements, FU1: { value: ['fremd'] } } }, page, subject));
	assert.throws(() => validateReplacement({ ...order, status: 'gestoppt' }, args, page, subject));
	assert.throws(() => validateReplacement(order, { ...args, baseRevisionId: 44 }, page, subject));
	await assert.rejects(prepare(read, [item,item,item]));
	await assert.rejects(prepare(async (name,args) => name === 'get-page' ? { ...page, pageId: 124 } : read(name,args), [item]));
});
test('Abschlussbericht bleibt bei Abbruch; Prüfung schont neuere Meldung', async t => {
	const directory = await mkdtemp(join(tmpdir(), 'uai-review-'));
	t.after(() => rm(directory, { recursive: true, force: true }));
	let banner, decision = { action: 'accept', content: { entscheidung: 'Freigeben' } };
	const services = { directory, read, allocate: async () => ({ number: 1, user: 'Sophos' }),
		ask: async () => decision, notify: async (task,status,summary,token) => { banner = { task,token }; },
		clearReport: async (task,token) => { if (banner.task === task && banner.token === token) banner = null; } };
	const { id } = await auftrag({ entwurf: 'Beispiel', vorlagen: [item] }, services);
	decision = { action: 'cancel' };
	const record = await auftrag({ id, aktion: 'abschliessen', bericht: 'Eine Seite geprüft.' }, services);
	assert.equal(record.status, 'abgeschlossen');
	assert.equal(banner.token, record.reportToken);
	banner = { task: record.name, token: 'neu' };
	decision = { action: 'accept', content: { geprueft: true } };
	assert.equal((await auftrag({ id, aktion: 'pruefen' }, services)).status, 'geprüft');
	assert.equal(banner.token, 'neu');
	assert.equal((await auftrag({ id }, services)).bericht, 'Eine Seite geprüft.');
});

test('Zehnerauftrag bindet genau die zehn vorgelegten Entitäten', async () => {
	const items = Array.from({ length: 10 }, (_, i) => ({ ...item, titel: 'Vorlage:Test' + (i + 1) }));
	const members = items.map((x, i) => ({ title: x.titel, pageId: i + 1 }));
	const targets = await prepare(async (name, args) => {
		if (name === 'get-category-members') return { members };
		if (name === 'get-page') return { ...page, ...members.find(m => m.title === args.title) };
		if (name === 'sws-get-page-subjects') return { mainSubjectId: 'E' + args.pageId };
		if (name === 'sws-get-subject') return { subjects: { [args.id]: { ...subject, id: args.id, pageId: Number(args.id.slice(1)) } } };
		return read(name, args);
	}, items);
	assert.deepEqual(targets.map(t => t.id), members.map(m => 'E' + m.pageId));
	assert.throws(() => validateReplacement({ targets, status: 'freigegeben' }, { id: 'E11' }, page, subject));
});
