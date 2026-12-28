# User AI 0.6.6

[English](README.md) · [Releases](https://github.com/Klaus-Feldmann/User-Ai/releases)

User AI (UAI) verbindet einen KI-Assistenten mit einem zugeordneten MediaWiki-Benutzerkonto. Werkzeugkatalog, Auftragsverarbeitung, Rechteprüfung und Arbeitsstand werden im Wiki verwaltet. Der eigenständige MCP-Adapter vermittelt die authentifizierten Werkzeuge, ohne sie selbst zu implementieren.

## Bestandteile und Voraussetzungen

- UAI 0.6.6: MediaWiki 1.47+, OAuth, MySQL/MariaDB. SWS, WikiBaseBridge, Class, ParserProbe und RefreshPageLinks sind optional.
- MCP-Adapter 0.5.0: Node.js ab 22, npm. Der mitgelieferte macOS-Installer verwendet Python ab 3.8 und einen Codex-stdio-Connector. Die Versionsnummern sind unabhängig voneinander.
- [Werkzeugübersicht](UserAI/TOOLS.md), [authentifizierter Katalog](UserAI/catalog/v1.json), [Hilfetexte](UserAI/help/overview.md).

Leser können authentifiziert auf verfügbare Wiki-Inhalte zugreifen. Berechtigte Bearbeiter in `uai-editor` können freigabepflichtige Aufträge ausführen. Die tatsächlichen MediaWiki-Rechte und gegebenenfalls OAuth-Freigaben werden weiterhin geprüft. Der neue Auftragsablauf unterstützt unter anderem revisionsgebundene Seitenänderungen und SWS-Schemaänderungen; Entitätsschreibvorgänge über diesen neuen Auftragsablauf sind nicht Bestandteil dieses Releases.

## Bearbeitungs- und Wartungsaufträge

- Bearbeitungsaufträge umfassen bis zu 500 Seiten, getrennte Wartungsaufträge bis zu 5.000 Seiten. Eine niedrigere Wartungs-Auswahlgrenze ist möglich. Konkrete revisionsgebundene Pläne werden gemeinsam freigegeben und in Paketen von höchstens 100 Operationen verarbeitet.
- Mit optionalem RPL ab 0.4.0 lassen sich aktuelle Seite, Unterseiten, unmittelbare Kategorie- oder Einordnungsmitglieder serverseitig auswählen. Überschreitungen erfordern eine ausdrückliche Teilfreigabe ohne Oberseite; vollständige Pläne aktualisieren die Oberseite zuletzt, sofern sämtliche vorhergehenden Aktualisierungen bestätigt sind.
- Einzelne Seitenfehler werden protokolliert, systemische oder ungewisse Vorgänge halten den Auftrag an. Keine automatische Wiederholung verbrauchter Positionen. Native und später beobachtete Linkaktualisierungen bleiben unterscheidbar.
- Angehaltene Aufträge können endgültig beendet werden. Beendete, berichtsbestätigte und geeignete Altaufträge lassen sich umkehrbar archivieren, auch wenn ein historisches Erstellungsdatum fehlt. Historie, Ergebnisse und Beteiligte bleiben erhalten.
- Die nativen Rechte gelten weiterhin; für beabsichtigte RPL-Aufträge das RPL-Recht und die erforderlichen nativen Rechte sowie die OAuth-Freigabe `editpage` einrichten. Keine automatische Rechteerweiterung.

## Erstinstallation

1. Das vollständige Release-Paket außerhalb des Webverzeichnisses entpacken. Nur das Verzeichnis UserAI nach extensions/UserAI kopieren. Die MediaWiki-Extension OAuth und deren Composer-Abhängigkeiten gemäß ihrer eigenen Anleitung installieren.
2. LocalSettings gemäß [Beispiel](UserAI/LocalSettings.example.php) ergänzen. Tatsächliche numerische Benutzer-IDs für Betreuer und Assistent einsetzen. Für Aufträge berechtigte Benutzer in `uai-editor` aufnehmen. Native Rechte nicht unnötig erweitern.
3. Datenbank sichern und im MediaWiki-Hauptordner ausführen:

   ```sh
   php maintenance/run.php update
   php maintenance/run.php rebuildLocalisationCache --force
   ```

4. OAuth-2.0-Client im Wiki gemäß [Adapter-Anleitung](server/README.md) registrieren. Auf dem lokalen KI-Rechner im entpackten Release-Paket:

   ```sh
   ./install.command --target "$HOME/Applications/UserAI" --connector userai
   ```

   Für die ausdrücklich beabsichtigte Nutzung freigabepflichtiger Schreibaufträge `--allow-page-writes` ergänzen. Ohne diese Option stellt der Connector nur Lesewerkzeuge bereit.
5. KI-App neu starten, UAI verbinden und die Anmeldung mit dem zugeordneten Assistentenkonto durchführen. Die Verbindung im Wiki als Betreuer freigeben. Erst danach wird der tatsächlich verfügbare Werkzeugkatalog geladen.

## Upgrade bestehender Installationen

Die [Upgrade-Anleitung](UPDATE.de.md) beschreibt die bereinigte Neuinstallation ohne Verlust der bisherigen Wiki-Daten. UAI ist auch als optionaler Migrationsassistent für SWS/WBB geeignet: `sws-get-upgrade-status` ermittelt den Ausgangs- und Folgezustand, führt jedoch keine Serverbefehle aus.

Von UAI 0.6.0 bis 0.6.5 genügt der Austausch des Extension-Ordners, Erneuerung des Lokalisierungscaches sowie Neustart dauerhaft laufender PHP-/Job-Prozesse und der KI-App. Kein zusätzliches Datenbankupdate und keine Aktualisierung des unveränderten MCP-Adapters 0.5.0 erforderlich.

Die Erstinstallation und der Datenbankwechsel von der bisherigen öffentlichen UAI 0.3.4-beta wurden in einer isolierten MediaWiki-1.47-/MariaDB-Installation geprüft. Siehe [Veröffentlichungshinweise](RELEASE-NOTES.md).

Softwaredesign: Klaus Feldmann / AufEinWort. Programmierung: ChatGPT / Sophos.
