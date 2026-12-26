# UserAI 0.6.0-alpha.1

## Installation / Migration

1. Keine laufenden Aufträge: vor dem Austausch alle laufenden Aufträge beenden oder stoppen und gegebenenfalls ausstehende Ergebnisse prüfen. Insbesondere keine Ausführung parallel zur Datenbankmigration.
2. Datenbank und bisheriges Extension-Verzeichnis sichern. Den Webzugriff während des Updates unterbinden.
3. Das bisherige Verzeichnis UserAI vollständig durch dieses Paket ersetzen (nicht darüberkopieren). Die alten Werkzeuglisten native.json und orders.json entfallen.
4. In LocalSettings.php alle eigenen Konfigurationen für die Gruppe `uai-move` auf `uai-editor` umstellen, einschließlich eventuell eigener $wgGroupPermissions, $wgRateLimits, $wgAddGroups und $wgRemoveGroups. Keine zusätzlichen Editierrechte notwendig; vorhandene bewusst eingerichtete Rechte beibehalten, nicht erweitern.
5. Im MediaWiki-Verzeichnis ausführen:
   ```sh
   php maintenance/run.php update
   ```
   Der Updater legt das Vorgangslogbuch und zwei Teilnehmerfelder an, vergibt bei
   Kollisionen neue wikiweit eindeutige Auftragsnummern und setzt den einen
   globalen Zähler auf den höchsten belegten bzw. früher vergebenen Wert.
   UUIDs, Prüftexte, Entscheidungen, Anmerkungen, Ergebnisdaten, Ablage und
   Fortschrittsdaten bleiben erhalten. Umnummerierte historische Bezeichnungen
   stehen im Vorgangslogbuch (ohne erfundenen Benutzer). Bereits eindeutige
   numerische Bezeichnungen bleiben erhalten, soweit möglich; bei Kollisionen
   haben vorhandene Engine-Aufträge Vorrang. Alte per-Benutzer-Zähler entfallen.
   Die Migration löscht keine Aufträge. Sie ist bei vorhandenem globalem
   Eindeutigkeitsindex abgeschlossen. Ein laufender Schreibvorgang mit Status
   executing verhindert die Migration.
6. Über Spezial:Benutzerrechte die gewünschte Person und den jeweiligen
   KI-Benutzer (bei AufEinWort Nikolaos bzw. Sophos) der Gruppe `uai-editor`
   zuweisen. Die bisherige Gruppe `uai-move` bei diesen Benutzern entfernen,
   soweit sie nur für UAI verwendet wurde. UAI ordnet keine Benutzer von sich aus
   einer Gruppe zu. Keine Umgehung von OAuth, Reauthentifizierung oder
   Bearbeitungsrechten; der OAuth-Grant editpage umfasst das neue UAI-Recht.
7. Webzugriff freigeben, ChatGPT App neu starten bzw. MCP-Werkzeuge neu laden.
   Der bestehende dynamische MCP-Adapter verwendet das unveränderte v1-Format.

## Prüfung nach Installation

- Spezial:UserAI-Werkzeuge öffnen. Nur installierte bzw. konfigurierte
  Werkzeuge werden angezeigt, die Auftragswerkzeuge je nach Gruppe aktiv/inaktiv.
- Sophos aus uai-editor entfernen und Werkzeuge neu laden: Lesen/Suchen bleiben,
  Auftragswerkzeuge entfallen. Direkter Aufruf wird mit userai-editor-required
  abgewehrt. get-agent-context mit includeToolCatalog=true zeigt die inaktiven
  Auftragswerkzeuge und benötigte Gruppe.
- Sophos wieder zuweisen; Werkzeuge neu laden. Zentralen Auftrag anlegen,
  Entwurf und konkrete Änderungen wie gewohnt freigeben, bearbeiten, Bericht
  bestätigen. Nummern laufen wikiweit weiter. Jeder Gruppenangehörige kann
  alle Aufträge im Logbuch einsehen, stoppen und wieder aufnehmen.
- Wiederaufnahme per Logbuch für den aktuellen Ausführenden oder order-resume
  für den angemeldeten KI-Benutzer. Die frühere Auftragsnummer, ursprünglicher
  Auftraggeber (zugeordneter UAI-Anwender), ursprünglicher Auftragnehmer,
  Arbeitsstand und Ergebnisse bleiben erhalten. Der neue Ausführende und jede
  Aktion werden erfasst. Eine neue Freigabe ist notwendig. Bei unbestätigtem
  Schreibvorgang ist eine manuelle Prüfung und gegebenenfalls ein neuer
  Auftrag für verbleibende Änderungen erforderlich.
- Historische Entscheidungen erhalten keinen nachträglich erfundenen Auslöser.
  Die ursprünglich erfassten Teilnehmer sind weiterhin sichtbar.

## GitHub

TOOLS.md ist die aus dem einzigen Katalog generierte Übersicht aller in dieser
Version enthaltenen Werkzeuge (einschließlich optionaler Erweiterungen).
Bei Änderungen wird sie mit dem Update neu erzeugt:
`php maintenance/generate-tool-overview.php`.
