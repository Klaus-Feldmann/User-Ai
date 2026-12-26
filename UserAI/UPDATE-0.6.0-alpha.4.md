# UserAI 0.6.0-alpha.4

Auftrag 154: MediaWiki speicherte den freigegebenen Wikitext ohne den
abschließenden Zeilenumbruch, UAI meldete ihn fälschlich als unbestätigt.
Die Rücklesung akzeptiert bei textbasierten Inhaltsmodellen ausschließlich
exakte Übereinstimmung oder die native MediaWiki-Normalisierung des
freigegebenen Quelltextes (`TextContent::normalizeLineEndings`).
Revisions-ID, Inhaltsmodell, JSON-Prüfungen, tatsächliche Inhaltsabweichungen,
Berechtigungen und Freigaben bleiben unverändert streng geprüft.

Beim Update von 0.6.0-alpha.3 das Extension-Verzeichnis UserAI vollständig
ersetzen. Keine Datenbankmigration, keine Konfigurations- oder
Berechtigungsänderung, kein Update des MCP-Adapters erforderlich.
Historische Auftragsprotokolle werden nicht nachträglich geändert.
