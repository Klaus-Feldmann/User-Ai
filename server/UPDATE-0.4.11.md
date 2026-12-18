# UAI-MCP-Server 0.4.11 – Seiteneigenschaften

## Installation

ZIP entpacken und im enthaltenen Ordner den bisherigen Updater ausführen:

```sh
./update.sh "$HOME/Applications/UsaerAI/server"
```

ChatGPT neu starten und über `uai-connect` verbinden. Erwartete Version: 0.4.11. Keine Änderungen an MediaWiki, der UserAI-Extension, Class, SWS, OAuth oder Auftragsdaten nötig.

## Neues Lesewerkzeug

`get-page-properties` verwendet die MediaWiki-API `action=query&prop=info|pageprops` mit der vorhandenen autorisierten UAI-Verbindung. `title` oder `pageId` bezeichnet eine Seite ohne Weiterleitungsverfolgung. `prefix` filtert nach einem wörtlichen Präfix, `propertyNames` nach exakten Eigenschaftsnamen. Rückgabe: Seitentitel, Seiten-ID, URL, aktuelle Revision und gespeicherte Eigenschaften als Namen/Wert-Paare. Lesezugriff muss bestätigt sein; fehlende Berechtigung und unvollständige Antworten werden nicht als leere Eigenschaften ausgegeben.

Für SWS: `prefix: "sws-"` liefert Einordnungen, Revisionsstempel und Knotenzusatz-Selektoren gemeinsam. Den Revisionsstempel mit `revisionId` vergleichen. Die API enthält keinen Rohzugriff auf die Datenbank oder Sortierschlüssel. Der Revisionsstempel allein garantiert nicht, dass alle Parser-Metadaten vollständig gespeichert wurden.

## Prüfung

Vier neue isolierte API-Werkzeugtests bestanden; Gesamtsuite 49/52. Dieselben drei bekannten Fixture-Fehler wie unter 0.4.10 (Werkzeugliste im stdio-Test und zwei veraltete Cursor-Fixtures). Die tatsächliche neue API-Abfrage in AufEinWort ist nach Installation zu prüfen.
