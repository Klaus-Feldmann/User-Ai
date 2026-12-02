# UAI 0.3.4-beta · SPARQL-Feldsuche

## Installation

1. Auf dem MediaWiki-Server den installierten Ordner `extensions/UserAI` sichern und durch `UserAI` aus diesem Paket ersetzen. Die Erweiterung meldet Version `0.3.4-beta`. Eine Datenbankmigration oder Neuindexierung ist für dieses Update nicht erforderlich.
2. Auf dem Rechner des MCP-Servers `./server/update.sh "/Pfad/zum/installierten/server"` aus dem entpackten Paket ausführen. Das Skript sichert die bisherige Serverversion. Danach ChatGPT neu starten.

## Live-Test

- Für den Vergleich `sws-query-entities` im Vorlagenschema nach `Kurzbeschreibung contains Hinweisbaustein` erst mit `strategy: graph` und dann mit `strategy: scan` aufrufen. Bei `scan` bis zum letzten Cursor fortsetzen und die gefundenen Entitätskennungen vergleichen. `inspected` und `elapsedMs` je Aufruf erfassen.
- Dasselbe Verfahren mit einem Textfeld eines anderen Schemas prüfen. Auf AufEinWort eignet sich `Geburtsort contains Kues` im Personenschema.
- Einen beliebigen Suchbegriff prüfen, der im gewählten Feld fehlt. Ein leeres Graphergebnis belegt nur, dass der Graph keine überprüfbaren Kandidaten geliefert hat. Eine vollständige Aussage setzt den Schema-Durchlauf voraus.
- Einen bestehenden, kürzlich geänderten Feldwert über beide Wege vergleichen. Der Graph kann Änderungen verzögert enthalten. UAI prüft jeden zurückgegebenen Kandidaten am veröffentlichten Wert.
