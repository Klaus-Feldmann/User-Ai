import assert from 'node:assert/strict';
import { mkdtemp, rm, writeFile } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import test from 'node:test';
import { supervisorApprovalCache, supervisorSession } from '../src/supervisor.mjs';
import { wikiAuftrag } from '../src/wiki-auftrag.mjs';
import { orderStatus } from '../src/server.mjs';

async function temporary(t) {
	const directory = await mkdtemp(join(tmpdir(), 'uai-approval-test-'));
	t.after(() => rm(directory, { recursive: true, force: true }));
	return directory;
}

test('independent MCP sessions reuse one pending and then active wiki connection', async t => {
	const path = join(await temporary(t), 'approval');
	const wikiUrl = 'https://wiki.example/api.php';
	const approvalUrl = 'https://wiki.example/wiki/Special:UserAIConnection/test';
	const proof = '0'.repeat(32) + '.' + '1'.repeat(64);
	const expiresAt = Math.floor(Date.now() / 1000) + 60;
	let requests = 0;
	let approved = false;
	const actionFor = secret => async ({ operation }) => {
		if (operation === 'connection-request') {
			requests++;
			return { userai: { version: 1, connectionProof: proof, approvalUrl, expiresAt, code: '00000000' } };
		}
		assert.equal(secret, proof);
		return { userai: { version: 1, status: approved ? 'active' : 'pending', expiresAt } };
	};
	const session = () => supervisorSession({ wikiUrl, actionFor, approvalCache: supervisorApprovalCache(path) });
	const first = session();
	const second = session();
	const results = await Promise.all([first.connect(), second.connect({ fresh: true })]);
	assert.deepEqual(results.map(result => result.approvalUrl), [approvalUrl, approvalUrl]);
	assert.equal(requests, 1);
	approved = true;
	assert.equal((await second.connect()).approval, 'new');
	assert.equal((await first.connect()).approval, 'reused');
	assert.equal((await session().connect()).status, 'active');
	assert.equal(requests, 1);
});

test('retrying a draft in a new session keeps the existing order and review IDs', async t => {
	const directory = await temporary(t);
	let allocations = 0;
	let publications = 0;
	const review = {
		create: async id => {
			publications++;
			return { status: 'pending', approvalUrl: 'https://wiki.example/' + id, expiresAt: Math.floor(Date.now() / 1000) + 60 };
		},
		status: async () => ({ status: 'pending' }),
	};
	const services = () => ({
		directory, review, allocate: async () => ({ number: ++allocations, user: 'Sophos' }),
		notify: async () => {},
	});
	const args = { entwurf: 'Testseiten prüfen.' };
	const initial = await wikiAuftrag(args, services());
	const retry = await wikiAuftrag(args, services());
	assert.equal(retry.id, initial.id);
	assert.equal(retry.review.id, initial.review.id);
	assert.equal(publications, 1);
	assert.equal(allocations, 1);
});

test('a repeated order action retrieves the current review and a completed report stays closed', async t => {
	const directory = await temporary(t);
	const id = 'a4d460fe-e23b-4ce7-b893-a8f1662beecd';
	const reviewId = 'c0e0cb48-0a47-4fd8-86c1-8d3e42d2e046';
	const approvalUrl = 'https://wiki.example/review/' + reviewId;
	const record = { id, name: 'Sophos · Auftrag 93', status: 'abgeschlossen', bericht: 'Fertig.',
		abschlussberichtUrl: approvalUrl, review: { id: reviewId, phase: 'report', approvalUrl } };
	await writeFile(join(directory, id + '.json'), JSON.stringify(record));
	let status = 'pending';
	const services = {
		directory,
		review: { status: async actual => {
			assert.equal(actual, reviewId);
			return { status };
		} },
		clearReport: async () => true,
	};
	const waiting = await wikiAuftrag({ id, aktion: 'pruefen' }, services);
	assert.equal(waiting.review.approvalUrl, approvalUrl);
	status = 'approved';
	const approved = await wikiAuftrag({ id, aktion: 'pruefen' }, services);
	assert.equal(approved.status, 'geprüft');
	const retried = await wikiAuftrag({ id, aktion: 'abschliessen', bericht: 'Fertig.' }, services);
	assert.equal(retried.abschlussberichtUrl, approvalUrl);
	assert.equal(retried.review, undefined);
});

test('a timed-out review closes without advancing to work or saving', async t => {
	const directory = await temporary(t);
	const id = 'a4d460fe-e23b-4ce7-b893-a8f1662beecd';
	for (const phase of ['draft', 'fields']) {
		const record = {
			id, name: 'Sophos · Auftrag 93', status: phase === 'draft' ? 'ausstehend' : 'feldfreigabe-ausstehend',
			review: { id, phase, approvalUrl: 'https://wiki.example/review/' + id }, candidates: [{}],
		};
		await writeFile(join(directory, id + '.json'), JSON.stringify(record));
		let outcome = 'pending';
		const services = {
			directory,
			verifyApproval: async () => true,
			review: { status: async () => ({ status: outcome }) },
			notify: async () => {},
		};
		const pending = await wikiAuftrag({ id }, services);
		assert.equal(pending.review.approvalUrl, record.review.approvalUrl);
		outcome = 'expired';
		const expired = await wikiAuftrag({ id }, services);
		assert.equal(expired.review, undefined);
		assert.equal(expired.candidates, undefined);
		assert.equal(expired.aenderungsfreigabe, undefined);
		assert.deepEqual(orderStatus(expired).freigabeErgebnis, { phase, status: 'abgelaufen' });
		const next = orderStatus(expired).naechsterSchritt;
		assert.equal(next.aktion, phase === 'draft' ? 'entwurf_erneut_vorlegen' : 'schreibfreigabe_erneut_vorlegen');
		assert.match(next.hinweis, /Zeitüberschreitung/u);
	}
});

test('a denied write approval closes the review and stops the order', async t => {
	const directory = await temporary(t);
	const id = 'a4d460fe-e23b-4ce7-b893-a8f1662beecd';
	await writeFile(join(directory, id + '.json'), JSON.stringify({
		id, name: 'Sophos · Auftrag 93', status: 'feldfreigabe-ausstehend',
		review: { id, phase: 'fields', approvalUrl: 'https://wiki.example/review/' + id }, candidates: [{}],
	}));
	const result = await wikiAuftrag({ id }, {
		directory,
		verifyApproval: async () => true,
		review: { status: async () => ({ status: 'stopped' }) },
		notify: async () => {},
	});
	assert.equal(result.status, 'gestoppt');
	assert.equal(result.review, undefined);
	assert.equal(result.aenderungsfreigabe, undefined);
	assert.match(result.grund, /Schreibfreigabe abgelehnt/u);
});
