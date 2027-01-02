# Upgrade auf User AI 0.6.18

[English](UPDATE.md)

Die bisher öffentliche Version 0.3.4-beta verwaltet den Auftragsablauf teilweise lokal. Seit der grundlegenden Umstellung auf UAI 0.5 erfolgt dies im Wiki. Daher empfehlen wir eine **bereinigte Neuinstallation der Software unter Erhaltung der vorhandenen Daten**.

## Von UAI 0.6.x (einschließlich der öffentlichen 0.6.6)

1. Laufende Aufträge sicher abschließen oder anhalten, ungewisse Schreibvorgänge prüfen. Datenbank, Konfiguration, Extension und Adapter sichern. KI-App beenden.
2. Extension-Verzeichnis durch UserAI 0.6.18 ersetzen, `php maintenance/run.php rebuildLocalisationCache --force` ausführen und dauerhaft laufende PHP-/Job-Prozesse neu starten. Seit 0.6.6 keine zusätzliche UAI-Schemamigration.
3. Bei einem MCP-Adapter älter als 0.5.2 diesen gemeinsam mit der Extension aus dem entpackten Release aktualisieren:

   ```sh
   bash server/update.sh "/Pfad/zum/installierten/server"
   ```

   Den tatsächlich installierten Adapterordner einsetzen. Das Skript sichert die bisherigen Dateien, installiert Code und npm-Abhängigkeiten und lässt private Verbindungseinstellungen unverändert.
4. KI-App neu starten und neu verbinden; gegebenenfalls im Wiki freigeben. Eine ausstehende Freigabe ist kein Fehler. Bei tatsächlichen Fehlern kein Ersatzweg und keine automatische Wiederholung.
5. Optionales RPL gemäß dessen eigener Upgrade-Anleitung installieren. Ab RPL 0.6.0 die beabsichtigten Rechte `refreshpagelinks` und `refreshpagelinks-batch` sowie OAuth-Freigaben prüfen. Ab RPL 0.6.3 sind Familienabhängigkeiten verfügbar. Keine pauschale Rechteerweiterung.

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
   ./install.command --target "$HOME/Applications/UserAI-0.6.18" \
      --previous "$HOME/Applications/UserAI" --connector userai --replace-connector
   ```

   Die tatsächlichen Pfade und den Namen des bestehenden Connectors einsetzen. Gegebenenfalls `--allow-page-writes` ergänzen. Der Installer übernimmt nur bekannte OAuth-Verbindungseinstellungen aus der ausdrücklich ausgewählten alten private/connection.json. Alte Programme, Token, Verbindungsfreigaben, lokale Auftragsdateien und alte direkte Schreibschalter werden nicht übernommen. Die alte Installation bleibt unverändert. Bei einem eigenen Launcher ohne JSON-Konfiguration die Neuinstallation mit manueller Eingabe der Werte verwenden.
6. PHP/Jobrunner und KI-App neu starten. Neu authentifizieren, Verbindung im Wiki bestätigen, Werkzeugkatalog und Auftragsverfahren an einem kleinen freigegebenen Auftrag prüfen. Erst danach die alte Installation weiterhin als Archiv behalten oder nach eigener Prüfung entsorgen.

Bei einem Fehler nach Datenbankänderungen die zusammengehörige Sicherung aus Datenbank, Einstellungen und altem Code wiederherstellen, nicht nur ältere Extension-Dateien laden.

## Von 0.6.0-alpha.14

Die oben beschriebenen Schritte für 0.6.x einschließlich Adapter-Update auf 0.5.2 ausführen. Für genau diesen historischen Ausgangsstand wurde der Schemawechsel bis 0.6.6 ohne zusätzliche Datenbankänderungen geprüft.

## Geprüfter Stand

Der tatsächliche bisher öffentliche UAI-SQL-/Datenpfad wurde auf MediaWiki 1.47 und isolierter MariaDB 13.1.2 einschließlich kollidierender Auftragsnummern, Erhaltung der bestätigten Berichte und erneuter Ausführung des Updaters überprüft. Die historische Versionsanforderung `>= 1.47.0-wmf.24` mußte im alten Testmanifest für die stabile MediaWiki 1.47.0 korrigiert werden; altes PHP und SQL blieben unverändert. Beide lokalen Installationswege wurden mit synthetischen Verbindungsdaten und echter npm-Installation/stdio-Initialisierung geprüft. Keine neue echte Browser-OAuth-Freigabe im Testfixture.
