import { randomBytes } from 'node:crypto';
import { constants } from 'node:fs';
import { mkdir, open as openFile, rename, rm, writeFile } from 'node:fs/promises';
import { dirname } from 'node:path';
import { setTimeout as sleep } from 'node:timers/promises';
import { BrowserLoginRequiredError } from './oauth.mjs';
import { withProcessLock } from './process-lock.mjs';

export async function handshake(action, operation) {
	const raw = await action({ action: 'userai', operation, formatversion: 2 });
	const code = raw.error?.code ?? raw.errors?.[0]?.code;
	if (code === 'mwoauth-invalid-authorization') throw new BrowserLoginRequiredError();
	if (code || raw.userai?.version !== 1) {
		throw Object.assign(new Error('Das Wiki hat die UAI-Verbindungsanfrage abgewiesen. Prüfe Kontozuordnung und UAI-Version.'), { code });
	}
	return raw.userai;
}

const proofPattern = /^[a-f0-9]{32}\.[a-f0-9]{64}$/;

export function supervisorApprovalCache(path) {
	const busy = 'Eine andere UAI-Sitzung prüft die Verbindungsfreigabe.';
	return {
		async coordinate(action, signal) {
			await mkdir(dirname(path), { recursive: true, mode: 0o700 });
			const deadline = Date.now() + 25000;
			for (;;) {
				signal?.throwIfAborted();
				try {
					return await withProcessLock(path + '.lock', busy, action);
				} catch (error) {
					if (error.message !== busy || Date.now() >= deadline) throw error;
				}
				await sleep(150, undefined, { signal });
			}
		},
		async read() {
			const file = await openFile(path, constants.O_RDONLY | constants.O_NOFOLLOW | constants.O_NONBLOCK);
			try {
				const info = await file.stat();
				if (!info.isFile() || info.size > 4096 || (info.mode & 0o077) !== 0 ||
					(typeof process.getuid === 'function' && info.uid !== process.getuid())) return;
				return JSON.parse(await file.readFile('utf8'));
			} finally {
				await file.close();
			}
		},
		async write(approval) {
			await mkdir(dirname(path), { recursive: true, mode: 0o700 });
			const temporary = path + '.' + randomBytes(8).toString('hex');
			try {
				await writeFile(temporary, JSON.stringify(approval), { mode: 0o600, flag: 'wx' });
				await rename(temporary, path);
			} finally {
				await rm(temporary, { force: true });
			}
		},
	};
}

export function supervisorSession({ wikiUrl, actionFor, approvalCache, now = Date.now, pause = sleep }) {
	const base = new URL(wikiUrl);
	let pending;
	let active;
	let running;
	let failure = 'connection-required';

	const validExpiration = expiresAt => Number.isSafeInteger(expiresAt) && expiresAt * 1000 > now();
	const validLink = href => {
		try {
			const url = new URL(href);
			return base.protocol === 'https:' && url.origin === base.origin && !url.username && !url.password;
		} catch {
			return false;
		}
	};
	const save = value => approvalCache?.write(value);

	async function isActive() {
		const approval = active;
		if (!approval) return false;
		if (!validExpiration(approval.expiresAt)) {
			failure = 'approval-expired'; active = undefined; return false;
		}
		const status = await handshake(actionFor(approval.proof), 'connection-claim');
		if (active !== approval) return false;
		if (status.status === 'active') {
			approval.expiresAt = status.expiresAt;
			if (!validExpiration(approval.expiresAt)) { failure = 'approval-expired'; active = undefined; return false; }
			failure = 'connection-required';
			return true;
		}
		failure = 'approval-required';
		active = undefined;
		return false;
	}

	async function check({ renew, locale }) {
		const saved = await approvalCache?.read().catch(() => undefined);
		if (typeof saved?.proof === 'string' && proofPattern.test(saved.proof) && Number.isSafeInteger(saved.expiresAt)) {
			if (saved.display?.status === 'pending' && validLink(saved.display.approvalUrl) &&
				saved.display.expiresAt === saved.expiresAt && saved.display.code === saved.proof.slice(24, 32)) {
				pending = saved;
			} else if (!saved.display && validExpiration(saved.expiresAt)) {
				active = saved;
				pending = undefined;
			}
		}
		if (pending) {
			const claim = await handshake(actionFor(pending.proof), 'connection-claim');
			if (claim.status === 'active') {
				active = { proof: pending.proof, expiresAt: claim.expiresAt };
				await save(active);
				pending = undefined;
				return { status: 'active', ...active, approval: 'new' };
			}
			if (claim.status === 'pending') {
				if (Number.isSafeInteger(claim.expiresAt) && validExpiration(claim.expiresAt)) {
					pending.expiresAt = claim.expiresAt; pending.display.expiresAt = claim.expiresAt; await save(pending);
				}
				if (validExpiration(pending.expiresAt)) return pending.display;
			}
			const expired = !validExpiration(pending.expiresAt);
			pending = undefined;
			await save({});
			return { status: expired ? 'expired' : 'closed' };
		}
		if (!renew && await isActive()) return { status: 'active', ...active, approval: 'reused' };
		active = undefined;

		const fresh = await handshake(actionFor(), 'connection-request');
		if (!validLink(fresh.approvalUrl) ||
			!(typeof fresh.connectionProof === 'string' && proofPattern.test(fresh.connectionProof)) ||
			!validExpiration(fresh.expiresAt) || fresh.code !== fresh.connectionProof.slice(24, 32)) {
			throw new Error('Das Wiki hat keine gültige Freigabeadresse oder Prüfdaten bereitgestellt.');
		}
		const language = String(locale || 'en').toLowerCase().split(/[-_]/)[0];
		const notices = {
			de: 'Die OAuth-Anmeldung ist gültig. Bitte die Verbindung über den Link oder das UAI-Banner im Wiki freigeben.',
			en: 'OAuth sign-in is valid. Approve the connection using the link or the UAI banner in the wiki.',
			fr: 'La connexion OAuth est valide. Autorisez la connexion avec le lien ou le bandeau UAI du wiki.',
			es: 'La sesión OAuth es válida. Autoriza la conexión con el enlace o el aviso de UAI en el wiki.',
		};
		pending = {
			proof: fresh.connectionProof,
			expiresAt: fresh.expiresAt,
			display: { status: 'pending', approvalUrl: new URL(fresh.approvalUrl).href,
				expiresAt: fresh.expiresAt, code: fresh.code, notice: Object.hasOwn(notices, language) ? notices[language] : notices.en },
		};
		await save(pending);
		return pending.display;
	}

	return {
		isActive,
		failureReason: () => failure,
		async connect({ waitSeconds = 0, signal, fresh: renew = false, locale } = {}) {
			const deadline = now() + waitSeconds * 1000;
			for (;;) {
				signal?.throwIfAborted();
				const action = () => check({ renew, locale });
				running ??= (approvalCache?.coordinate ? approvalCache.coordinate(action, signal) : action())
					.finally(() => { running = undefined; });
				const result = await running;
				if (result.status !== 'pending') return result;
				const remaining = Math.min(deadline, result.expiresAt * 1000) - now();
				if (remaining <= 0) return result;
				renew = false;
				await pause(Math.min(2000, remaining), undefined, { signal });
			}
		},
	};
}
