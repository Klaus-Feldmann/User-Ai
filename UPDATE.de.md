# Upgrade auf User AI 0.6.6

[English](UPDATE.md)

Die bisher öffentliche Version 0.3.4-beta verwaltet den Auftragsablauf teilweise lokal. Seit der grundlegenden Umstellung auf UAI 0.5 erfolgt dies im Wiki. Daher empfehlen wir eine **bereinigte Neuinstallation der Software unter Erhaltung der vorhandenen Daten**.

## Von 0.6.0–0.6.5

Offene Aufträge sicher anhalten und Datenbank sowie Konfiguration sichern. UserAI-Verzeichnis durch 0.6.6 ersetzen, `php maintenance/run.php rebuildLocalisationCache --force` ausführen, dauerhaft laufende PHP-/Job-Prozesse und die KI-App neu starten und neu verbinden. Kein zusätzliches UAI-Datenbankupdate, keine Konfigurationsänderung und kein MCP-Update erforderlich. Optionales RPL getrennt gemäß dessen eigener Upgrade-Anleitung installieren und die beabsichtigten Rechte sowie OAuth-Freigabe `editpage` einrichten. Der Adapter 0.5.0 bleibt unverändert.

## Wechsel von der bisherigen öffentlichen Version

1. Alle laufenden Aufträge abschließen oder anhalten und ungewisse Schreibvorgänge prüfen. KI-App und alten MCP-Server beenden. Datenbank, LocalSettings, alte Extension, lokale Installation einschließlich privater Konfiguration und Auftragsdateien sowie Connector-Konfiguration sichern. Bei zugleich anstehendem SWS/WBB-Upgrade den alten UnlinkedWikibase-Cache vor jedem Datenbankupdate sichern.
2. Während der Wartung das bisherige UserAI-Verzeichnis aus dem Webverzeichnis herausnehmen und durch das vollständige neue ersetzen. Nicht darüberkopieren, keine UAI-Tabellen löschen. Vorhandene Benutzerkonten, Zuordnungen, OAuth-Client und eigens angelegte Profile erhalten.
3. LocalSettings prüfen. Nur die für UAI verwendeten vorhandenen Einstellungen und Zuordnungen zu `uai-move` auf `uai-editor` umstellen, einschließlich eigener Rechte und RateLimits. Alte `uai-reader`-Zuordnungen entfallen, soweit sie keine unabhängige Funktion erfüllen. Die neue Bearbeitergruppe bewußt zuweisen. Die für geplante Schreibaufträge nötige native Berechtigung und OAuth-Freigabe (editpage) müssen vorhanden sein.
4. Im MediaWiki-Hauptordner:

   ```sh
   php maintenance/run.php update
   php maintenance/run.php rebuildLocalisationCache --force
   ```

   Der Updater legt die neuen Auftrags-, Archiv- und Ereignistabellen und zusätzliche Felder an. Vorhandene Wiki-Prüfberichte, UUIDs, Texte, Status, Fortschritts- und Verbindungsdaten bleiben erhalten. Bei Nummernkollisionen werden eindeutige Auftragsnummern mit einem Logbucheintrag vergeben; der gemeinsame Auftragszähler setzt oberhalb der höchsten bisherigen Vergabe fort. Fehlende historische Zeitstempel werden nicht nachträglich erfunden. Alte lokale Auftragspläne werden **nicht** als neue ausführbare Aufträge übernommen. Bei Fehlern abbrechen. Für eine ursprüngliche SAI-Installation mit physischen `sai_*`-Tabellen gilt der gesonderte historische Migrationspfad, nicht eine blinde Ausführung von Migration-SAI-UAI.sql bei vorhandener UAI.
5. Den neuen MCP-Adapter auf dem KI-Rechner in einem unbenutzten Verzeichnis installieren:

   ```sh
   ./install.command --target "$HOME/Applications/UserAI-0.6.6" \
      --previous "$HOME/Applications/UserAI" --connector userai --replace-connector
   ```

   Die tatsächlichen Pfade und den Namen des bestehenden Connectors einsetzen. Gegebenenfalls `--allow-page-writes` ergänzen. Der Installer übernimmt nur bekannte OAuth-Verbindungseinstellungen aus der ausdrücklich ausgewählten alten private/connection.json. Alte Programme, Token, Verbindungsfreigaben, lokale Auftragsdateien und alte direkte Schreibschalter werden nicht übernommen. Die alte Installation bleibt unverändert. Bei einem eigenen Launcher ohne JSON-Konfiguration die Neuinstallation mit manueller Eingabe der Werte verwenden.
6. PHP/Jobrunner und KI-App neu starten. Neu authentifizieren, Verbindung im Wiki bestätigen, Werkzeugkatalog und Auftragsverfahren an einem kleinen freigegebenen Auftrag prüfen. Erst danach die alte Installation weiterhin als Archiv behalten oder nach eigener Prüfung entsorgen.

Bei einem Fehler nach Datenbankänderungen die zusammengehörige Sicherung aus Datenbank, Einstellungen und altem Code wiederherstellen, nicht nur ältere Extension-Dateien laden.

## AufEinWort bzw. bestehende 0.6.0-alpha.14-Installation

Der Versionswechsel von 0.6.0-alpha.14 auf 0.6.6 erfordert nur den Austausch des Extension-Verzeichnisses. Die vorhandene Datenbank und Einstellungen bleiben unverändert. Der generische Adapter 0.5.0-alpha.1 ist bereits kompatibel; um den regulären Adapter 0.5.0 zu installieren, bei beendeter KI-App:

```sh
bash server/update.sh "/Pfad/zum/installierten/server"
```

Der vorhandene private Launcher bleibt erhalten, die Adapterdateien werden mit Sicherung ersetzt. App neu starten.

## Geprüfter Stand

Der tatsächliche bisher öffentliche UAI-SQL-/Datenpfad wurde auf MediaWiki 1.47 und isolierter MariaDB 13.1.2 einschließlich kollidierender Auftragsnummern, Erhaltung der bestätigten Berichte und erneuter Ausführung des Updaters überprüft. Die historische Versionsanforderung `>= 1.47.0-wmf.24` mußte im alten Testmanifest für die stabile MediaWiki 1.47.0 korrigiert werden; altes PHP und SQL blieben unverändert. Beide lokalen Installationswege wurden mit synthetischen Verbindungsdaten und echter npm-Installation/stdio-Initialisierung geprüft. Keine neue echte Browser-OAuth-Freigabe im Testfixture.
