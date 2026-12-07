import { randomUUID } from 'node:crypto';
import { readFile, readdir, rename, writeFile } from 'node:fs/promises';
import { join } from 'node:path';

import { idPattern } from './template-order.mjs';

const orderId = new RegExp(idPattern);

export function holdsOrderSlot(record) {
	return Boolean(record && (record.review ||
		['ausstehend', 'freigegeben', 'feldfreigabe-ausstehend', 'unterbrochen'].includes(record.status)));
}

export async function rememberCurrentOrder(directory, id) {
	const current = join(directory, '.current-order');
	const temporary = current + '.' + randomUUID();
	await writeFile(temporary, id, { mode: 0o600, flag: 'wx' });
	await rename(temporary, current);
}

async function readOrder(directory, id) {
	return JSON.parse(await readFile(join(directory, id + '.json'), 'utf8'));
}

// All callers hold the account work lock, including the first start after an update.
export async function currentOrder(directory) {
	let id;
	try {
		id = await readFile(join(directory, '.current-order'), 'utf8');
	} catch (error) {
		if (error.code !== 'ENOENT') throw error;
	}
	if (id !== undefined) {
		if (!orderId.test(id)) throw new Error('Die gespeicherte aktuelle Auftrags-ID ist ungültig.');
		return readOrder(directory, id);
	}

	// 0.4.1 kept an account-wide sequence but no record of the current order.
	let latest;
	let highest = 0;
	for (const file of await readdir(directory)) {
		const candidate = file.slice(0, -5);
		if (!file.endsWith('.json') || !orderId.test(candidate)) continue;
		const record = await readOrder(directory, candidate);
		const number = Number(record.name?.match(/ · Auftrag (\d+)$/u)?.[1]);
		if (Number.isSafeInteger(number) && number > highest) {
			highest = number;
			latest = record;
		}
	}
	if (latest) await rememberCurrentOrder(directory, latest.id);
	return latest;
}
