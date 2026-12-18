// Page management operations are sequential, not a bulk MediaWiki API request.
export const maxPageBatch = 100;
export const pageBatchKey = name => name === 'move-pages' ? 'moves' :
	['delete-pages', 'undelete-pages'].includes(name) ? 'titles' : undefined;

// Only order preparation may validate a larger list as a whole; every other
// argument constraint (including uniqueItems) remains in force.
export function pageBatchPreparationSchema(name, schema, args, maxOrderWrites) {
	const key = pageBatchKey(name);
	if (!key || !Array.isArray(args[key]) || args[key].length <= maxPageBatch) return schema;
	return { ...schema, properties: { ...schema.properties,
		[key]: { ...schema.properties[key], maxItems: maxOrderWrites } } };
}

export function overlappingMoves(moves) {
	const titles = moves.flatMap(({ from, to }) => [from, to]).map(title => title.replaceAll('_', ' ').trim());
	return new Set(titles).size !== titles.length;
}

export function splitPageBatch(name, args) {
	const key = pageBatchKey(name);
	if (!key || args[key].length <= maxPageBatch) return [args];
	const parts = [];
	for (let offset = 0; offset < args[key].length; offset += maxPageBatch)
		parts.push({ ...args, [key]: args[key].slice(offset, offset + maxPageBatch) });
	return parts;
}
