# UAI-MCP-Server 0.4.12

## Installation

ZIP entpacken und im enthaltenen Ordner den bisherigen Updater ausführen:

```sh
./update.sh "$HOME/Applications/UsaerAI/server"
```

ChatGPT neu starten und über UAI verbinden. Erwartete Serverversion: 0.4.12. Keine Änderung an OAuth, Auftragsdaten, MediaWiki oder der UserAI-Wiki-Extension notwendig.

## Werkzeugergänzungen

- `get-category-members`: optional `group` (all/subcategories/pages/files), `includeCounts` für die tatsächliche, direkte Mitgliederanzahl aus allen Continuation-Seiten; `includeChildCounts` für die gelisteten Unterkategorien. Die Zählung ist unabhängig vom Filter der gerade angezeigten Mitglieder, zählt höchstens 20.000 Mitglieder pro Abfrage insgesamt und endet bei Erreichen der Zeitgrenze. Nicht vollständig ermittelte Zählungen ergeben null, nicht 0. Native API-Sichtbarkeit; keine rekursive Zählung.
- `includeStoredCounts` liest den von MediaWiki gespeicherten categoryinfo-Zähler getrennt als storedMemberCounts zum Vergleich. Keine Veränderung der MediaWiki-Zähler.
- `class-read-members`: bei nachgewiesener API-Unterstützung zusätzlich `type: "category"`. Strukturiert gruppierte direkte Mitglieder, lesbare direkte Anzahl (memberCounts; null bei unvollständiger Zählung), SWS-Knotenzusätze soweit ein Anbieter verfügbar ist; keine native CategoryTree-HTML-Ausgabe. Älteres Class bleibt kompatibel. Native Kategorieabfragen sind ohne Class weiterhin verfügbar.
- `sws-update-schema`: bei Auftragsvorbereitung und Ausführung wird die Zulässigkeit des Knotenzusatzfeldes geprüft. Wikitext/Vorlage, Bild und Relation sind ausgeschlossen. Wenn eine Feldtypänderung die Auswahl ungültig machen würde, muss ausdrücklich ein anderes Feld oder nodeField: null beauftragt werden.

## Prüfung

Lokale MediaWiki-1.47-Testinstallation: native direkte Mitgliederanzahl und Class-Zählung, strukturierte Kategorien/Einordnungen mit optionalen Ergänzungen, API-Erkennung und Gruppierung erfolgreich geprüft. In der Testkategorie unterschieden sich gespeicherter Zähler (4) und tatsächliche Unterkategorien (2); keine Zähler verändert.

19 gezielte Werkzeugtests bestanden. Die Gesamtsuite enthält einen bekannten alten stdio-Test mit einer überholten Werkzeugliste (bereits vor diesem Update fehlgeschlagen); 55 von 56 Tests bestanden, zwei veraltete Cursor-Fixtures wurden auf den tatsächlichen Continue-Vertrag aktualisiert. Für die Veröffentlichung wurden der alte Stdio-Test und seine Fixtures an die aktuellen Auftragsregeln angepasst und frühere veröffentlichte Tests wieder eingebunden: 105 von 105 Tests bestanden. Die produktive Serverimplementierung blieb unverändert. Die Installation und Verbindung in AufEinWort sowie Class-Abfragen wurden bestätigt.
