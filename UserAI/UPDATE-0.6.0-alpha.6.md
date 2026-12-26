# UserAI 0.6.0-alpha.6

Neues lesendes Werkzeug **swsbase-get-wikidata-status** zur gezielten Fehlersuche
in SchemaBaseBridge 1.0.0-alpha.1. Die zentrale native API
`action=swsbasewikidatastatus` wird als authentifizierter Benutzer abgefragt.
Das Werkzeug erscheint nur bei geladener Extension SchemaBaseBridge **und**
tatsächlich registrierter Action API. Keine zusätzliche Freigabe durch uai-editor
oder Auftrag; bisherige OAuth-, UAI- und MediaWiki-Leseberechtigungen gelten.

## Aufrufbeispiele

- `{}`: aufgezeichneter Quellenzustand und Aktualisierungseinstellungen.
- `{"title":"Neo4j"}`: Seitenzuordnung, Auflösung und aufgezeichnete Parserbelege.
- `{"pageId":93900,"property":"P348"}`: gespeicherte Aussagen zur Eigenschaft.
- `{"id":"L1-F1","includeEntity":true}`: vorhandenes vollständiges Formobjekt, wenn innerhalb der Größenbegrenzung.

Ein Selektor höchstens, optional entweder eine P-ID oder das gesamte Objekt.
Die Diagnose greift ausschließlich auf die vorhandenen Bridge-Daten zu;
kein HTTP-Abruf, kein Parsing, keine Jobanforderung, keine Seitenänderung.
Nativer Fehlercode und Text bleiben bei MediaWiki-API-Fehlern in
`mediaWikiDiagnostics` erhalten. Keine ungefilterten externen Fehlertexte.

## Installation

Das bisherige Verzeichnis `extensions/UserAI` vollständig ersetzen.
Keine Änderung an Datenbank, LocalSettings, OAuth, SWS, Class oder MCP-Adapter.
Für den dynamischen Werkzeugkatalog die reguläre neue Verbindungsfreigabe
nutzen; App-Neustart nur, falls der Katalog nicht neu geladen wird.
Das Werkzeug ist in Spezial:UserAI-Werkzeuge und im generierten TOOLS.md erfasst.

## Prüfung

22 lokale native Integrationsbedingungen (einschließlich Berechtigungen,
Fehlerweitergabe, Seitenzuordnung, Lexemform, Argumentprüfung, unveränderter
Quell-/Seitenzustand und Spezialseite); 7 Katalogprüfbedingungen, 9 bestehende
Scribunto-Diagnoseprüfungen und PHP-Lint aller 58 PHP-Dateien bestanden.
MediaWiki 1.47, SQLite, SchemaBaseBridge-1.0.0-alpha.1-Arbeitskopie,
simulierte Wikidata-Quelle und lokale OAuth-Testregistrierung (Stub, keine reale
OAuth-Authentifizierung). Produktive MCP/OAuth-Verbindung und wirkliche Wikidata-
Daten werden erst nach Installation in AufEinWort getestet. Keine Veröffentlichung
auf GitHub.
