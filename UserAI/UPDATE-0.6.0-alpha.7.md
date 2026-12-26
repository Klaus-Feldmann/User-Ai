# UserAI 0.6.0-alpha.7

Das bestehende Werkzeug swsbase-get-wikidata-status unterstützt die paketweise Abfrage von P-ID-Aussagen der SchemaBaseBridge 1.0.0-alpha.2. Keine zusätzlichen Werkzeuge oder Rechte.

Beispiel: {"title":"Neo4j","property":"P348","limit":50}. Für Folgepakete die gelieferten Werte nextOffset als offset und snapshot als snapshot mitsenden. Die Bridge begrenzt das Paket auf 200.000 JSON-Byte und höchstens 100 vollständige Aussagen. Der gespeicherte Aussagebestand bleibt unverändert. Ein geänderter Bestand muss erneut von Offset 0 abgefragt werden. Ein einzelner zu großer Eintrag wird ausdrücklich als blockiert gemeldet; keine automatische Auslassung.

Die optionalen Parameter offset, limit und snapshot sind nur zusammen mit property zulässig. Keine Änderung der Berechtigungen oder des Verbindungsprotokolls. Nativer Fehlercode und Text werden weiterhin übermittelt.

Installation: nach SchemaBaseBridge 1.0.0-alpha.2 das Verzeichnis extensions/UserAI vollständig ersetzen. Kein Datenbankupdate, keine Konfigurationsänderung, kein MCP-Adapter-Update. Werkzeugkatalog über reguläre neue Verbindungsfreigabe nachladen, App-Neustart nur bei Bedarf.

Gemeinsamer nativer MediaWiki-1.47-/SQLite-Test: 39 Prüfbedingungen (einschließlich sieben Paketen mit allen 246 synthetischen Aussagen, Bestandswechsel, Argumenten und Rechten); sieben Katalogprüfbedingungen. OAuth-Testregistrierung lokal (Stub); produktive Verbindung und Neo4j werden nach Installation geprüft. Keine Netzabfrage an Wikidata.
