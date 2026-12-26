# UserAI 0.6.0-alpha.5

Neues Lesewerkzeug `get-page-script-errors` für die Fehlersuche bei Auftrag 155.
Nur bei installierter Extension:Scribunto verfügbar. Das Werkzeug ruft die native
MediaWiki-Parse-API für die lesbare, gespeicherte aktuelle Revision auf und gibt
Scribuntos eigene Laufzeitfehlermeldungen und Lua-Aufruflisten in Textform aus.
Es übermittelt keine anderen JS-Konfigurationsdaten und keine vollständige HTML-Seite.
Die Bezeichner sind die nativen Fehler-IDs der Parserausgabe, keine Fehlercodes.
Leere Ergebnisse unterscheiden sich von fehlenden oder unvollständigen Diagnosen.
Kein frei übergebbarer Lua-/Wikitext-Code, keine Seitenänderung. Die normale
Seitenauswertung kann Parsercaches und Hintergrundabrufe beeinflussen.

Beim Update von 0.6.0-alpha.4 das Extension-Verzeichnis UserAI vollständig ersetzen.
Keine Datenbankmigration, keine Konfigurations- oder Berechtigungsänderung, kein
MCP-Adapter-Update. Werkzeugkatalog durch neue Verbindungsfreigabe oder Neustart
neu laden. Auftrag 155 bleibt unverändert offen.
