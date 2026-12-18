# UAI-MCP-Server 0.4.9 – Seitenpakete und Recherchezwischenstand

Nur MCP-Server, auf Basis von 0.4.8. MediaWiki-Erweiterung, OAuth, Freigaben,
Ratenlimits, Auftragsdaten und Ablauf der serverseitigen Schreibausführung bleiben unverändert.

- `delete-pages`, `move-pages`, `undelete-pages`: jeweils maximal 100 statt 25
  Einträge; der Wert steht im Werkzeugtext und JSON-Schema.
- Allgemeine Änderungsvorschläge mit größeren Seitenlisten werden vor der
  gemeinsamen Schreibfreigabe in Pakete zu maximal 100 aufgeteilt. Die gesamte
  Liste wird zuvor inklusive Eindeutigkeit, Titel und sonstiger Argumente
  geprüft. Überlappende Verschiebungen innerhalb einer großen Liste bleiben
  unzulässig. Einzelaufrufe der Schreibwerkzeuge sind weiterhin strikt auf
  100 Einträge beschränkt.
- Auftragsgrenzen bleiben 1.000 verschiedene Seitentitel und 1.000 einzelne
  Schreibvorgänge (Verschiebung: zwei Titel, ein Vorgang).
- Vorbereitungsabbrüche werden unmittelbar in Auftrag und Auftragsstatus
  zurückgegeben: Gesamtzahl und bis zu zehn konkrete Fehler. Der vollständige
  Abschlussbericht bleibt unverändert.
- `uai-save-progress`: bei gemeinsamer Angabe von `fortsetzung` und `paket`
  werden die Fortsetzungsfelder aktualisiert und bestehende Listen erhalten.
  Lücken, divergierende Wiederholungen und gleichzeitiges Ersetzen der
  anzuhängenden Liste bleiben unzulässig. Ohne Paket bleibt die bisherige
  Ersetzungssemantik bestehen.
- Dateioperationen bleiben auf 25 Einträge pro Aufruf begrenzt; SWS-Vorbereitung,
  früherer Einzelpaketaufruf und Warteintervalle bleiben unverändert.

## Installation

ZIP entpacken; im enthaltenen Ordner den bisherigen Updater ausführen:

```sh
./update.sh "$HOME/Applications/UsaerAI/server"
```

Der Updater sichert die bisherige Installation, installiert Abhängigkeiten über
`npm ci` und tauscht die Serverdateien aus. Anschließend ChatGPT neu starten
und `uai-connect` aufrufen. Erwartete Version: 0.4.9.

## Tests

Lokale Regressionen, keine tatsächlichen Wiki-Schreibvorgänge:
- MCP-Toolkatalog weist maximal 100 Einträge aus.
- Auftrag 139 nachgestellt: 10 Löschpakete zu 100 Titeln werden vorbereitet,
  Summe 1.000 Seitentitel/Schreibvorgänge.
- 201 Einträge werden in 100/100/1 zerlegt. 501 Verschiebungen überschreiten
  unverändert die Auftragsgrenze. Ungültige Titel, Dopplungen, überlappende
  Verschiebungen und Listen mit 1.001 Einträgen werden abgewiesen.
- Listenfortsetzung plus Cursor, Wiederholung, Lücken und Konflikte geprüft.
- Konkrete Vorbereitungsfehler im Auftragsstatus geprüft.

Gesamtsuite: 37/40 bestanden (Baseline 0.4.8: 31/34). Drei bereits vorhandene
Fixture-Fehler unverändert: stdio-Freigabefixture, Such-/Kategorie-/Revisions-
Paginierung und Weiterleitungs-Paginierung. Die sechs neuen Tests und der
erweiterte MCP-Katalog-/Freigabetest sind bestanden. Ein produktiver Durchlauf
folgt erst nach Installation und Freigabe auf AufEinWort.
