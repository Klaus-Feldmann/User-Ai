import { isDeepStrictEqual } from 'node:util';

export const checkpointLimit = 256 * 1024;
const pageLimit = 48 * 1024;
export const listKey = { type: 'string', minLength: 1, maxLength: 120 };
export const checkpointPacket = {
	type: 'object', additionalProperties: false, required: ['liste', 'offset', 'eintraege'],
	properties: {
		liste: listKey,
		offset: { type: 'integer', minimum: 0 },
		eintraege: { type: 'array', minItems: 1, maxItems: 100,
			items: { anyOf: [
				{ type: 'object', additionalProperties: true },
				...['string', 'number', 'boolean', 'array', 'null'].map(type => ({ type })),
			] } },
	},
};

export function updateCheckpoint(previous, replacement, packet) {
	// A combined update must append to the confirmed list rather than replace it.
	const data = packet ? { ...previous, ...replacement } : replacement ?? previous ?? {};
	if (packet && replacement && Object.hasOwn(replacement, packet.liste))
		throw new Error('Die Arbeitsliste beim Speichern eines Pakets nicht gleichzeitig ersetzen.');
	if (!packet) return data;
	const { liste, offset, eintraege } = packet;
	const current = Object.hasOwn(data, liste) ? data[liste] : [];
	if (!Array.isArray(current)) throw new Error('Das bezeichnete Feld ist keine Arbeitsliste.');
	if (offset > current.length) throw new Error('Das Paket beginnt hinter dem Ende der Arbeitsliste.');
	const overlap = Math.min(eintraege.length, current.length - offset);
	if (!isDeepStrictEqual(current.slice(offset, offset + overlap), eintraege.slice(0, overlap)))
		throw new Error('Das Paket weicht von bereits gespeicherten Einträgen ab.');
	return { ...data, [liste]: [...current, ...eintraege.slice(overlap)] };
}

export function checkpointSummary(stand) {
	if (!stand) return undefined;
	const { daten, ...summary } = stand;
	return { ...summary, listen: Object.entries(daten ?? {}).filter(([, value]) => Array.isArray(value))
		.map(([name, value]) => ({ name, anzahl: value.length })),
		felder: Object.entries(daten ?? {}).filter(([, value]) => !Array.isArray(value)).map(([name]) => name) };
}

export function checkpointPage(stand, key, offset, limit) {
	const data = stand?.daten;
	if (!data || !Object.hasOwn(data, key)) throw new Error('Dieses Feld fehlt im gespeicherten Arbeitsstand.');
	const value = data[key];
	if (!Array.isArray(value)) {
		if (offset !== 0 || Buffer.byteLength(JSON.stringify(value)) > pageLimit)
			throw new Error('Das Feld ist für diesen Abruf zu groß oder kein Listenfeld.');
		return { feld: key, wert: value };
	}
	if (offset > value.length) throw new Error('Der Abruf beginnt hinter dem Ende der Arbeitsliste.');
	const eintraege = [];
	let bytes = 0;
	for (const item of value.slice(offset, offset + limit)) {
		bytes += Buffer.byteLength(JSON.stringify(item)) + 1;
		if (bytes > pageLimit) break;
		eintraege.push(item);
	}
	if (!eintraege.length && offset < value.length) throw new Error('Ein einzelner Listeneintrag überschreitet das Abruflimit.');
	const end = offset + eintraege.length;
	return { liste: key, anzahl: value.length, offset, eintraege, naechsterOffset: end < value.length ? end : null };
}
