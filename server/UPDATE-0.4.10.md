# UAI-MCP-Server 0.4.10 – Class und SWS-Knotenzusätze

## Installation

Wie bei 0.4.9: ZIP entpacken, im enthaltenen Ordner den bisherigen Updater ausführen.

```sh
./update.sh "$HOME/Applications/UsaerAI/server"
```

Danach ChatGPT neu starten und über `uai-connect` verbinden. Erwartete Version: 0.4.10. Die MediaWiki-Erweiterung UserAI, OAuth, Freigaben, Auftragsdaten, Ratenlimits und Auftragsgrenzen bleiben unverändert. Für die neuen Class-Lesewerkzeuge zusätzlich Class 0.2.0-alpha.9 durch Ersetzen des Ordners `extensions/Class` installieren. Die bereits installierte SWS-Fassung 0.10.0-beta.1 bleibt unverändert. Keine Datenbankmigration und kein allgemeines refreshLinks erforderlich. Die Erweiterungen bleiben eigenständig.

## Werkzeuge

- `class-read-assignments`: direkte, alphabetisch gelistete Class-Einordnungen einer Seite, `title` oder `pageId`, begrenzte Abfrage mit `offset`, `limit`, `nextOffset`.
- `class-read-hierarchy`: Oberordnungen (`type=class` oder `category`), strukturierter Graph mit Elternschlüsseln, Knotenzusatzwerten und Links, Grenzen (`complete`, `graphComplete`) und Fehlerstatus (`supplementFailed`). `includeHtml=true` liefert zusätzlich die unveränderte HTML-Ansicht.
- `class-read-members`: direkte Untereinordnungen, zugeordnete Seiten und Dateien. Gruppen und Fortsetzungscursor bleiben unabhängig; `includeHtml=true` liefert die tatsächliche aufklappbare Branch-Ansicht.
- `sws-update-schema`: `nodeField` als exakter Feldname setzt/ersetzt die Feldwahl; `nodeField:null` entfernt sie. Weglassen lässt sie unverändert. `propertyDefinitions` ist für eine reine Knotenzusatzänderung nicht erforderlich. Der bisherige und vorgesehene Wert werden zur Schreibfreigabe vorgelegt; Ausgangsrevision und vollständiges Schema werden beim Schreiben und beim Rücklesen geprüft. Leere Feldwerte sind zulässig; die Auswahl betrifft nicht den Feldwert selbst.

Die Class-Werkzeuge werden nur bei verfügbarer Class-API mit den entsprechenden Datenformaten angeboten. Keine Namensraum-ID oder deutschsprachige Benennung hardkodiert. Ausfall der optionalen Werkzeugerkennung sperrt UAI nicht. Lesewerkzeuge verwenden immer die bestehende autorisierte UAI-Verbindung; eine Schemaänderung erfordert wie zuvor einen freigegebenen allgemeinen Auftrag.

## Lokale Tests

- Alle acht neuen automatisierten Tests bestanden; Gesamtsuite 45/48 (0.4.9 erneut geprüft: 37/40; exakt dieselben drei bereits bekannten Fixture-Fehler).
- Authentifizierter Transport wurde in den UAI-Tests simuliert; tatsächliche Class- und SWS-API im lokalen MediaWiki 1.47.0 zusätzlich geprüft: direkte Zuweisungen mit Fortsetzung, beide Hierarchien, Mitgliedergruppen, Fallback/Leerwert, echte Feldverlinkung, Vorrang der Schemaauswahl und unveränderte HTML-Ausgabe.
- Parsoid mit `/wiki/$1` wie AufEinWort getestet. Produktionsinstallation und neue OAuth-Auftragsausführung noch nicht geprüft.
