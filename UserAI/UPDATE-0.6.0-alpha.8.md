# UserAI 0.6.0-alpha.8 – eigenständige WikiBaseBridge

Für WBB 1.0.0-alpha.1 und SWS 1.0.3. Beide Extensions bleiben optional.

| Werkzeug bisher | Werkzeug neu | Voraussetzungen |
|---|---|---|
| swsbase-get-wikidata-status | wbb-get-wikidata-status | WBB, action=wbbwikidatastatus |
| swsbase-get-data-view | sws-get-data-view | SWS und WBB, action=swsbasedataview |
| sws-get-processing-status | unverändert | SWS, action=swsprocessingstatus |

Die neue Zuordnung steht im einzigen Werkzeugkatalog, in Spezial:UserAI-Werkzeuge und in der daraus generierten TOOLS.md. Ohne WBB erscheint die Wikidata-Diagnose nicht. Ohne SWS erscheint die SWS-Datenansicht nicht; die WBB-Diagnose funktioniert eigenständig. Die alten Namen werden nicht als zusätzliche Werkzeuge beibehalten. Die SWS-interne Action-API für die Datenansicht bleibt unverändert. Die früheren SMW-Schreibnachweise wurden in SWS 1.0.2/1.0.3 entfernt; UAI bietet sie nicht mehr in seinen aktuellen Beschreibungen und Hilfetexten an. Historische Release-Notizen und Referenzkataloge bleiben unverändert.

Die WBB-Diagnose arbeitet wie bisher ausschließlich mit gespeicherten Daten. Keine zusätzlichen Abfragen an Wikidata, Parserläufe, Hintergrundjobs oder Schreibvorgänge; die Paketgrenzen und Snapshot-Prüfung bleiben unverändert. Die SWS-Datenansicht kann hingegen externe Werte auflösen. Native MediaWiki-Fehlercodes und öffentliche Meldungen bleiben auch bei dieser Datenansicht erhalten.

## Installation

Nach Installation der neuen Extensions das Verzeichnis extensions/UserAI vollständig durch die neue Ausgabe ersetzen. Kein Datenbankupdate, keine Änderungen der LocalSettings, kein Update des MCP-Adapters. Werkzeugkatalog über die reguläre neue Verbindungsfreigabe nachladen; App-Neustart nur bei Bedarf. OAuth, die Zuordnung der Konten, uai-editor und alle Aufträge bleiben unverändert.

## Migrationen und Anpassungen

UAI kann zur Untersuchung, Planung und Auftragsbearbeitung individueller Wiki-Migrationen genutzt werden. Das gilt auch für vorhandene lokale Wikibase-Installationen. Die lokale Wikibase-Anbindung in WBB und SWS bleibt bestehen, ist in dieser Ausgabe aber nicht praktisch mit aktivem Wikibase Repository/Client getestet. UAI ist kein universeller automatischer Konverter: Erst Bestand und verfügbare Werkzeuge prüfen, dann konkrete Änderungen freigeben, durchführen und verifizieren. Native MediaWiki-Rechte und Auftragsschutzmechanismen gelten auch bei Migrationen. Datenbank- und Extension-Updates gehören weiterhin zur Administration.

## Test

MediaWiki 1.47, SQLite, WBB 1.0.0-alpha.1, SWS 1.0.3; lokaler, isolierter Testbestand. 22 Katalogprüfbedingungen, 38 native Prüfbedingungen in vier Installationsvarianten (beide Extensions, nur WBB, nur SWS, keine von beiden), 39 native Diagnoseprüfbedingungen einschließlich Berechtigungsprüfung, aller 246 Aussagen in sieben Paketen, Snapshot-Wechsel, Lexemform und Erhalt nativer Fehlercodes. Zusätzlich PHP-Syntaxprüfung. Die native API wurde unter dem zugeordneten lokalen Konto mit installiertem OAuth getestet; kein laufender OAuth/MCP-Transporttest. Keine Produktionsdaten oder externen Wikidata-Abfragen. Produktive UAI-Verbindung und Werkzeuge werden anschließend in AufEinWort geprüft.
