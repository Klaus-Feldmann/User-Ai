// MediaWiki explicitly rejected an API request due to a rate limit.
// Do not infer the limiting bucket, group or time window from the error code.
export const rateLimitCode = 'ratelimited';

export function rateLimitNotice(tool) {
	const action = tool === 'move-pages' ? ' (bei Verschiebungen move und edit prüfen)'
		: ['create-page', 'update-page'].includes(tool) ? ' (edit prüfen)' : '';
	return 'MediaWiki meldet ratelimited: Ratenlimit erreicht. Warte bis zum Ablauf des Zeitfensters. '
		+ 'Die Wiki-Administration kann $wgRateLimits in LocalSettings.php für die betroffene Benutzergruppe prüfen und bei Bedarf anpassen'
		+ action + '. Vor Fortsetzung Speicherstand prüfen; kein automatischer Wiederholungsversuch.';
}

export function batchStopReason(tool, batch) {
	if (batch.results?.some(item => item.code === rateLimitCode)) return rateLimitNotice(tool);
	return 'Die Wiki-Antwort zum Schreibpaket weist auf einen technischen Halt hin.';
}
