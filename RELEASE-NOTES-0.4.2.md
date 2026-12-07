## UserAI und MCP-Server 0.4.2

Dieses Release enthält die MediaWiki-Erweiterung und den lokalen MCP-Server in derselben Version. Getestet auf AufEinWort mit MediaWiki 1.47.0 und SemanticWikiSchema 0.8.0. Der MCP-Server benötigt Node.js 22 oder neuer.

- **Ein offener Auftrag pro Wiki-Konto.** Ein weiterer Entwurf verweist auf den laufenden Auftrag, auch nach Chatwechsel oder Neustart. Das Wiki schützt Freigaben und Fortschrittsanzeige auch bei mehreren MCP-Installationen für dasselbe Konto.
- **Freigaben wiederverwenden.** Eine ausstehende Verbindungsfreigabe bleibt über ihren Wiki-Link erreichbar. Wiederholte Aufrufe greifen auf die laufende Prüfung zu. Abschlussberichte behalten ihre Adresse.
- **Suche und Rückleseprüfung.** UAI kann SWS-Einordnungen lesen. Wenn die Titelsuche in MediaWiki deaktiviert ist, verwendet UAI den CirrusSearch-Titelfilter. Beim Rücklesen von gespeicherten Wikitextänderungen vergleicht UAI Seiten- und Revisions-ID und berücksichtigt von MediaWiki vereinheitlichte Zeilenenden.

### Upgrade

Die MediaWiki-Erweiterung `UserAI` und den MCP-Server gemeinsam aktualisieren. Die Datei `UPDATE.md` im Upgrade-Paket enthält die Schritte. Für ein Upgrade von 0.4.0, 0.4.1 oder einer Installation mit bereits aktualisierten UAI-Tabellen ist kein Datenbank-Update nötig. Nach dem Wechsel den Chat-Client neu starten.
