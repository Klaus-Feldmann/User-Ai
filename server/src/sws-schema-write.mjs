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

export function mergeSchemaFields(schema, fields, nodeField) {
	if (fields === undefined && nodeField === undefined)
		throw new PageIssue('Keine Schemaänderung angegeben.');
	const updated = { ...schema, propertyDefinitions: { ...schema.propertyDefinitions, ...fields } };
	if (nodeField === null) delete updated.nodeField;
	else if (nodeField !== undefined) {
		if (typeof nodeField !== 'string' || !Object.hasOwn(updated.propertyDefinitions, nodeField))
			throw new PageIssue('Knotenzusatzfeld ist im Schema nicht vorhanden.');
		updated.nodeField = nodeField;
	}
	// A field definition change can invalidate a previously selected field as well.
	// Never silently clear it in a UAI order: the author must explicitly approve that change.
	if (updated.nodeField != null) {
		const key = updated.nodeField;
		if (typeof key !== 'string' || !Object.hasOwn(updated.propertyDefinitions, key))
			throw new PageIssue('Knotenzusatzfeld ist im Schema nicht vorhanden.');
		const type = updated.propertyDefinitions[key]?.type;
		if (typeof type !== 'string' || ['wikitext', 'wikitextValue', 'image', 'relation'].includes(type))
			throw new PageIssue('Für den Knotenzusatz ist dieser Feldtyp unzulässig. Wähle ein geeignetes Feld oder entferne nodeField ausdrücklich mit null.');
	}
	return updated;
}
