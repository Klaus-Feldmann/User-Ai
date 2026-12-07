import test from 'node:test';
import assert from 'node:assert/strict';
import { fromJsonSchema } from '@modelcontextprotocol/server';
import { formatOrderReport } from '../src/order-report.mjs';
import { projectSwsFields, verifySwsSet } from '../src/sws-wikitext.mjs';
import { wikiPageWriteTools } from '../src/wiki-tools.mjs';

const selection = { propertyType: 'select', value: ['option-id'] };
const subject = {
	schema: { id: 'S11' },
	statements: { title: { propertyType: 'text', value: ['Manual title'] } },
	wikitextStatements: { source: selection, other: selection },
};
const page = { pageId: 7, mainSubjectId: 'E1', subjects: { E1: subject } };
const check = { fields: [{ field: 'source', value: selection.value }] };

test('field projection keeps the origins separate and bounds both maps', () => {
	const projected = projectSwsFields(page, ['source', 'title']);
	assert.deepEqual(projected.subjects.E1.statements, subject.statements);
	assert.deepEqual(projected.subjects.E1.wikitextStatements, { source: selection });
	assert.deepEqual(projectSwsFields(page, []).subjects.E1.wikitextStatements, {});
	assert.equal(projectSwsFields({ subjects: { E1: { statements: {} } } }, []).subjects.E1.wikitextStatements, undefined);
});

test('verification reads the main entity of a direct target or a template caller', async () => {
	for (const [options, target] of [[check, { pageId: 7 }], [{ ...check, title: 'Caller' }, { title: 'Caller' }]]) {
		const result = await verifySwsSet(async (tool, args) => {
			assert.equal(tool, 'sws-get-page-subjects');
			assert.deepEqual(args, target);
			return page;
		}, options, 7, 'Edited page');
		assert.equal(result.status, 'bestaetigt');
		assert.equal(result.titel, options.title ?? 'Edited page');
	}
});

test('manual matches, missing values and read errors leave the field check unconfirmed', async () => {
	const cases = [
		[{ ...subject, statements: { source: selection } }, 'entitaetseditor'],
		[{ ...subject, wikitextStatements: {} }, 'unbestaetigt'],
		[{ ...subject, wikitextStatements: { source: { value: ['previous'] } } }, 'unbestaetigt'],
	];
	for (const [candidate, expected] of cases) {
		const result = await verifySwsSet(async () => ({ ...page, subjects: { E1: candidate } }), check, 7, 'Page');
		assert.equal(result.status, 'unbestaetigt');
		assert.equal(result.felder[0].status, expected);
	}
	const failed = await verifySwsSet(async () => { throw new Error('Pending'); }, check, 7, 'Page');
	assert.equal(failed.status, 'unbestaetigt');
	const report = formatOrderReport({ aenderungsfreigabe: [{ werkzeug: 'update-page', pageTitles: ['Page'],
		ergebnis: { status: 'bestaetigt', revisionId: 12, swsSet: failed } }] }, 'Prüfung');
	assert.match(report, /Revision 12/);
	assert.match(report, /#sws-set.*SWS-Hauptentität konnte nicht gelesen werden/);
});

test('removal requires a known field with no derived value', async () => {
	const read = async name => name === 'sws-get-schema' ? { schema: { propertyDefinitions: { source: {} } } }
		: { ...page, subjects: { E1: { ...subject, wikitextStatements: {} } } };
	const cleared = await verifySwsSet(read, { fields: [{ field: 'source', value: null }] }, 7, 'Page');
	assert.equal(cleared.status, 'bestaetigt');
	const unknown = await verifySwsSet(read, { fields: [{ field: 'mistyped', value: null }] }, 7, 'Page');
	assert.equal(unknown.status, 'unbestaetigt');
});

test('existing page edits and typed field checks validate through the MCP schema', async () => {
	const tool = wikiPageWriteTools().find(({ name }) => name === 'update-page');
	const validate = fromJsonSchema(tool.inputSchema)['~standard'].validate;
	const edit = { title: 'Page', source: '{{#sws-set:source=option-id}}', baseRevisionId: 8, comment: 'Edit' };
	assert.equal((await validate(edit)).issues, undefined);
	for (const value of [null, ['option-id'], false, 0]) {
		assert.equal((await validate({ ...edit, swsSetCheck: { fields: [{ field: 'source', value }] } })).issues, undefined);
	}
	const invalid = await validate({ ...edit, swsSetCheck: { fields: [{ field: 'source', value: {} }] } });
	assert.ok(invalid.issues);
});

test('classification checks read indexed raw pairs without resolving an entity', async () => {
	const options = { pairs: [
		{ name: 'Sprachstufe', value: 'uig.' },
		{ name: 'Sprachstufe', value: 'lat.', present: false },
	] };
	const index = {
		indexStatus: 'current', revisionId: 12,
		rows: [{ name: 'Sprachstufe', value: 'uig.', label: 'Urindogermanisch' }],
	};
	const direct = await verifySwsSet(async (tool, args) => {
		assert.equal(tool, 'sws-read-classifications');
		assert.deepEqual(args, { pageId: 7 });
		return index;
	}, options, 7, 'Page', 12);
	assert.equal(direct.status, 'bestaetigt');
	assert.equal(direct.paare[1].present, false);
	const caller = await verifySwsSet(async (_tool, args) => {
		assert.deepEqual(args, { title: 'Caller' });
		return index;
	}, { ...options, title: 'Caller' }, 7, 'Template', 88);
	assert.equal(caller.status, 'bestaetigt');
	const concurrent = await verifySwsSet(async () => index, options, 7, 'Page', 88);
	assert.equal(concurrent.status, 'unbestaetigt');
	const pending = await verifySwsSet(async () => ({ ...index, indexStatus: 'unconfirmed' }), options, 7, 'Page', 12);
	assert.equal(pending.status, 'unbestaetigt');
	const report = formatOrderReport({ aenderungsfreigabe: [{ werkzeug: 'update-page', pageTitles: ['Page'],
		ergebnis: { status: 'bestaetigt', revisionId: 12, swsSet: direct } }] }, 'Prüfung');
	assert.match(report, /Sprachstufe = uig\. \(bestätigt\)/);
	assert.match(report, /Sprachstufe = lat\. \(Entfernung bestätigt\)/);
});

test('write schema accepts classification pairs and rejects mixing legacy checks', async () => {
	const { inputSchema } = wikiPageWriteTools().find(({ name }) => name === 'update-page');
	const validate = fromJsonSchema(inputSchema)['~standard'].validate;
	const edit = { title: 'Page', source: '{{#sws-set:Bearbeitungsstand=Entwurf}}', baseRevisionId: 8, comment: 'Edit' };
	const pairs = [{ name: 'Bearbeitungsstand', value: 'Entwurf' }];
	assert.equal((await validate({ ...edit, swsSetCheck: { pairs } })).issues, undefined);
	assert.ok((await validate({ ...edit, swsSetCheck: { pairs, fields: check.fields } })).issues);
	assert.ok((await validate({ ...edit, swsSetCheck: { pairs: [{ name: 'Bearbeitungsstand', value: 42 }] } })).issues);
});
