export class PageIssue extends Error {}

export function localPageReason(error) {
	if (error instanceof PageIssue) return error.message;
	if (['editconflict', 'articleexists', 'pagedeleted', 'protectedpage', 'cantcreate',
		'missingtitle', 'nosuchpageid', 'cantdelete', 'userai-base-revision-conflict'].includes(error?.code) ||
		[404, 409, 422].includes(error?.status)) {
		return error.code || 'HTTP ' + error.status;
	}
}

export const settledChange = plan => ['ausgefuehrt', 'abgebrochen', 'unbestaetigt'].includes(plan.ausfuehrung);

const titleKey = title => title.normalize('NFC').trim().replace(/[ _]+/g, ' ');
export const pageAlreadyAborted = (record, title) =>
	(record.abbrueche ?? []).some(issue => titleKey(issue.titel) === titleKey(title));

export function abortRelatedChanges(record, issue) {
	const target = titleKey(issue.titel);
	for (const plan of record.aenderungsfreigabe ?? []) {
		if (!plan.ausfuehrung && plan.pageTitles?.some(title => titleKey(title) === target)) {
			plan.ausfuehrung = 'abgebrochen';
			recordSkippedChanges(record, plan, issue);
		}
	}
}

export function recordSkippedChanges(record, plan, issue) {
	for (const titel of plan.pageTitles ?? [])
		recordPageIssue(record, { titel, url: plan.url, schritt: plan.werkzeug,
			grund: 'Nicht ausgeführt nach Seitenabbruch bei ' + issue.titel + '.' });
}

export function excludeAbortedPages(record, plans) {
	const issues = new Map((record.abbrueche ?? []).map(issue => [titleKey(issue.titel), issue]));
	return plans.filter(plan => {
		const issue = plan.pageTitles?.map(title => issues.get(titleKey(title))).find(Boolean);
		if (issue) recordSkippedChanges(record, plan, issue);
		return !issue;
	});
}

export function recordPageIssue(record, { titel, schritt, grund, url, unbestaetigt }) {
	const entry = { titel, schritt, grund, ...(url ? { url } : {}), ...(unbestaetigt ? { unbestaetigt: true } : {}) };
	const entries = record.abbrueche ??= [];
	if (!entries.some(existing => existing.titel === titel && existing.schritt === schritt && existing.grund === grund))
		entries.push(entry);
	return entry;
}

export function formatPageIssues(entries = []) {
	return entries.map(({ titel, schritt, grund, url }) =>
		'- ' + titel + ' · ' + schritt + ' · ' + grund + (url ? '\n  ' + url : '')).join('\n');
}
