# UAI-MCP-Server 0.4.8 – MediaWiki-Ratenlimits

Ausschließlich MCP-Server-Update auf Basis der installierten 0.4.7. Die MediaWiki-Erweiterung, OAuth-Konfiguration, Auftragsdaten und MediaWiki-Konfiguration werden nicht verändert.

- Ein ausdrücklich gemeldetes `ratelimited` wird bei Sammeloperationen als `refused` mit Fehlercode erfasst. Der Auftrag hält an; die restlichen Einträge des Pakets werden nicht versucht.
- Bei einzelnen Wiki-Aufrufen, Vor- und Rückleseprüfungen wird der Fehler als technischer Halt mit konkretem Hinweis behandelt.
- Die Meldung nennt `$wgRateLimits` in `LocalSettings.php`; bei Verschiebungen werden `move` und `edit` genannt. Der tatsächlich limitierende Eintrag und das Zeitfenster können aus dem API-Code allein nicht bestimmt werden.
- Der Fehlercode bleibt in den gespeicherten Ergebnissen und den Seitenabbrüchen des Sammelpakets erhalten. Keine automatische Wiederholung und keine automatische Änderung der RateLimits.
- Auftrags- und Paketgrenzen unverändert (1.000 betroffene Titel, 1.000 Schreibvorgänge; `move-pages` maximal 25 Einträge pro Paket).

## Installation

ZIP entpacken; im enthaltenen Ordner den bisherigen Updater verwenden:

```sh
./update.sh "$HOME/Applications/UsaerAI/server"
```

Das unveränderte Update-Skript sichert die bisherige Installation, installiert Abhängigkeiten über `npm ci` und tauscht die Serverdateien aus. Anschließend ChatGPT neu starten und `uai-connect` aufrufen. Erwartete Version: `0.4.8`.

## Tests

Lokale Simulation: Nach 90 erfolgreichen Verschiebungen folgt eine MediaWiki-Antwort `ratelimited`. Nur der abgelehnte Eintrag wird als `refused` gespeichert; neun weitere Einträge werden nicht versucht. Keine echten Wiki-Schreibvorgänge in diesen Tests.

Gezielte Tests (Ratenlimit, Verwaltungswerkzeuge, Freigabe und Auftragsgrenzen): 13/13 bestanden. Gesamtsuite: 31/34 bestanden. Die drei bereits in 0.4.7 vorhandenen Fehler (stdio-Freigabefixture sowie Such-/Kategorie-/Revisions- und Weiterleitungs-Paginierungsfixtures) sind unverändert und liegen außerhalb dieses Updates. Basisversion 0.4.7: 26/29 Tests bestanden.
