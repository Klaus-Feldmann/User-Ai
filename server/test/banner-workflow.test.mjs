import assert from 'node:assert/strict';
import { mkdtemp, rm } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { test } from 'node:test';
import { withOrder } from '../src/template-order.mjs';
import { noteResearchActivity, wikiAuftrag } from '../src/wiki-auftrag.mjs';

test('Research activity refreshes the banner at bounded intervals and preserves a checkpoint', async () => {
	const record = { name: 'Sophos · Auftrag 53' };
	const notices = [];
	let saved = 0;
	const save = async () => { saved++; };
	const notify = async (...args) => { notices.push(args); };
	await noteResearchActivity(record, save, notify, 1000);
	await noteResearchActivity(record, save, notify, 30999);
	assert.deepEqual(notices, [[record.name, 'running', 'Seiten und Daten werden ermittelt und geprüft.']]);
	record.rechercheZwischenstand = '50 von 200 Vorlagen ermittelt.';
	await noteResearchActivity(record, save, notify, 31000);
	assert.deepEqual(notices[1], [record.name, 'running', record.rechercheZwischenstand]);
	assert.equal(saved, 2);
});

test('Only a published write review triggers the approval state, and completion gets its own review', async t => {
	const directory = await mkdtemp(join(tmpdir(), 'uai-banner-'));
	t.after(() => rm(directory, { recursive: true, force: true }));
	const reviews = new Map();
	const events = [];
	const services = {
		directory,
		allocate: async () => ({ number: 53, user: 'Sophos' }),
		notify: async (...args) => { events.push(args.slice(1)); },
		read: async (_name, { title }) => ({ title }),
		validateWrite: async (_name, args) => args,
		verifyApproval: async () => true,
		clearReport: async (name, token) => {
			events.push(['cleared', name, token]);
			return true;
		},
		review: {
			create: async (id, _task, phase, text) => {
				events.push(['review', phase]);
				const row = { status: 'pending', approvalUrl: '/review/' + id, expiresAt: phase === 'report' ? null : 1, text };
				reviews.set(id, row);
				return row;
			},
			status: async id => reviews.get(id),
		},
	};
	const call = args => wikiAuftrag(args, services);
	const draft = await call({ entwurf: 'Eine Vorlage prüfen und schreiben.' });
	assert.deepEqual(events.at(-1), ['draft', 'Der Auftragsentwurf liegt im Wiki zur Freigabe vor.', draft.review.id]);
	reviews.get(draft.review.id).status = 'approved';
	await call({ id: draft.id });
	const fields = await call({
		id: draft.id,
		aenderungen: [{ werkzeug: 'create-page', argumente: { title: 'Vorlage:Test', source: 'Text' } }],
	});
	assert.deepEqual(events.slice(-3).map(event => event[0]), ['running', 'review', 'fields']);
	reviews.get(fields.review.id).status = 'approved';
	const order = await call({ id: draft.id });
	assert.equal(order.status, 'freigegeben');
	await withOrder(directory, draft.id, async (record, save) => {
		record.aenderungsfreigabe[0].ausfuehrung = 'ausgefuehrt';
		await save();
	});
	await call({ id: draft.id, seitenabbruch: { titel: 'Vorlage:Tutorials/Doku', schritt: 'Vorlage lesen', grund: 'Antwort zu groß.' } });
	const summary = 'Nicht bearbeitete Vorlagen';
	const report = await call({ id: draft.id, aktion: 'abschliessen', bericht: summary });
	assert.equal(report.status, 'abgeschlossen');
	assert.equal(report.review.phase, 'report');
	assert.equal(report.abschlussberichtUrl, report.review.approvalUrl);
	assert.equal(reviews.get(report.review.id).text,
		summary + '\n\nVom Werkzeug gemeldete Ausführungen ohne dokumentierten Sollwertvergleich' +
		'\n- Vorlage:Test · create-page\n\nAusgesparte oder abgebrochene Fälle' +
		'\n- Vorlage:Tutorials/Doku · Vorlage lesen · Antwort zu groß.');
	assert.notEqual(report.review.id, fields.review.id);
	assert.deepEqual(events.slice(-2), [['review', 'report'], ['completed', summary, report.reportToken]]);
	reviews.get(report.review.id).status = 'approved';
	const reviewed = await call({ id: draft.id });
	assert.equal(reviewed.status, 'geprüft');
	assert.equal(reviewed.bannerGeloescht, true);
	assert.equal(reviewed.abschlussberichtUrl, report.review.approvalUrl);
	const reopened = await call({ id: draft.id, aktion: 'pruefen' });
	assert.equal(reopened.status, 'geprüft');
	assert.equal(reopened.abschlussberichtUrl, report.review.approvalUrl);
	assert.equal(reopened.review, undefined);
	assert.deepEqual(events.at(-1), ['cleared', draft.name, report.reportToken]);
});
