import { PageIssue } from './page-issues.mjs';

export const schemaContentModel = 'SWSSchema';
export const schemaUpdateTool = 'sws-update-schema';

const isObject = value => value !== null && typeof value === 'object' && !Array.isArray(value);

export function readSchemaRevision(revision) {
	if (revision?.contentModel !== schemaContentModel || typeof revision.source !== 'string')
		throw new PageIssue('Die Seite ist keine bearbeitbare SWSSchema-Revision.');
	let schema;
	try {
		schema = JSON.parse(revision.source);
	} catch {
		throw new PageIssue('Die Ausgangsrevision enthält kein gültiges Schema-JSON.');
	}
	if (!isObject(schema) || !isObject(schema.propertyDefinitions))
		throw new PageIssue('Die Ausgangsrevision enthält keine gültigen Felddefinitionen.');
	return schema;
}

export function mergeSchemaFields(schema, fields) {
	return { ...schema, propertyDefinitions: { ...schema.propertyDefinitions, ...fields } };
}
