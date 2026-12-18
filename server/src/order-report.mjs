import { swsSetReport } from './sws-wikitext.mjs';
import { formatPageIssues } from './page-issues.mjs';

const valueText = value => value == null || value === '' ? '(leer)' : JSON.stringify(value);

function fieldChanges(diff = {}) {
	const changes = [];
	const add = (name, { bisher, vorgesehen }) =>
		changes.push('  ' + name + ' · ' + valueText(bisher) + ' → ' + valueText(vorgesehen));
	for (const [key, entry] of Object.entries(diff.Felder ?? {}))
		add(entry.bezeichnung && entry.bezeichnung !== key ? entry.bezeichnung + ' (' + key + ')' : key,
			{ bisher: entry.bisher?.value, vorgesehen: entry.vorgesehen?.value });
	for (const [key, entry] of Object.entries(diff.Schemafelder ?? {})) {
		const label = entry.vorgesehen?.labels?.de ?? entry.bisher?.labels?.de;
		changes.push('  ' + (label ? label + ' (' + key + ')' : key));
	}
	if (diff.Knotenzusatzfeld) add('Knotenzusatzfeld', diff.Knotenzusatzfeld);
	for (const key of ['Benennung', 'Kurzbeschreibung']) {
		const entry = diff.Vorschau?.[key];
		if (entry && !entry.beibehalten) add(key, entry);
	}
	for (const [key, entry] of Object.entries(diff.Identität ?? {}))
		add(key === 'Bezeichnung' ? 'Benennung' : key, entry);
	for (const [lang, entry] of Object.entries(diff.Beschreibungen ?? {}))
		add('Beschreibung (' + lang + ')', entry);
	for (const key of ['Feldanmerkungen', 'Abhängige Entitäten']) {
		if (diff[key] !== undefined) changes.push('  ' + key + ' · ' + valueText(diff[key]));
	}
	return changes;
}

function writeTitle(plan) {
	const title = plan.titel ?? plan.pageTitles?.join(', ');
	return [title || plan.argumente?.id, plan.werkzeug, plan.titel ? plan.argumente.id : undefined].filter(Boolean).join(' · ');
}

export function formatOrderReport(record, summary, excludedList) {
	const plans = [...(record.bearbeiteteFreigaben ?? []).flat(), ...(record.aenderungsfreigabe ?? [])];
	const confirmed = [];
	const unchanged = [];
	const reported = [];
	for (const plan of plans) {
		if (plan.ergebnis?.status === 'bestaetigt') {
			const { revisionId, unveraendert } = plan.ergebnis;
			const rows = unveraendert ? unchanged : confirmed;
			rows.push(['- ' + writeTitle(plan) + ' · Revision ' + revisionId, ...fieldChanges(plan.diff), ...swsSetReport(plan.ergebnis.swsSet)].join('\n'));
		} else if (plan.ergebnis?.eintraege) {
			for (const item of plan.ergebnis.eintraege) {
				if (['refused', 'not-found', 'not-attempted', 'unconfirmed', 'duplicate'].includes(item.status)) continue;
				reported.push('- ' + [item.titel, item.ziel, plan.werkzeug, item.status].filter(Boolean).join(' · '));
			}
		} else if (plan.ausfuehrung === 'ausgefuehrt') {
			reported.push('- ' + writeTitle(plan));
		}
	}
	const issues = record.abbrueche ?? [];
	const excluded = issues.filter(issue => !issue.unbestaetigt);
	if (excludedList !== undefined) {
		const data = record.rechercheStand?.daten;
		const entries = data && Object.hasOwn(data, excludedList) ? data[excludedList] : undefined;
		if (!Array.isArray(entries)) throw new Error('Die angegebene Liste ausgesparter Seiten fehlt.');
		for (const [index, entry] of entries.entries()) {
			if (typeof entry?.titel !== 'string' || !entry.titel.trim() ||
				typeof entry?.grund !== 'string' || !entry.grund.trim())
				throw new Error('Eintrag ' + (index + 1) + ' der Aussparungsliste benötigt titel und grund.');
			excluded.push({ titel: entry.titel.trim(), schritt: 'Recherche', grund: entry.grund.trim() });
		}
	}
	const pending = issues.filter(issue => issue.unbestaetigt);
	const sections = [summary];
	const add = (heading, details) => { if (details) sections.push(heading + '\n' + details); };
	add('Gespeichert und durch Rücklesen bestätigt', confirmed.join('\n'));
	add('Sollstand bereits vorhanden und durch Rücklesen bestätigt', unchanged.join('\n'));
	add('Vom Werkzeug gemeldete Ausführungen ohne dokumentierten Sollwertvergleich', reported.join('\n'));
	add('Ausgesparte oder abgebrochene Fälle', formatPageIssues(excluded));
	add('Schreibstand durch Rücklesen unbestätigt', formatPageIssues(pending));
	return sections.join('\n\n');
}
