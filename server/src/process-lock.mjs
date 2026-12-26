import { readlink, symlink, unlink } from 'node:fs/promises';
import { randomUUID } from 'node:crypto';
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
