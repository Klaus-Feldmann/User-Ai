# User AI 0.6.2 – Einzelfehler und verzögerte Wartung

## Ziel

Ein nicht bearbeitbarer oder nicht bestätigter einzelner Datensatz darf nicht
die Bearbeitung anderer freigegebener Seiten des Pakets verhindern. Er bleibt
mit seiner Diagnose im serverseitigen Arbeitsstand und Abschlussbericht
nachvollziehbar. Keine automatische Wiederholung einer bereits verbrauchten
Planposition.

## Verarbeitung

- Vorab erkannter Seiten-/Revisionskonflikt: `skipped`, keine Bearbeitung
  dieser Seite, nächste freigegebene Seite. Gleiches gilt für bekannte
  seitenspezifische Modell-/Lesebedingungen vor dem Schreibaufruf.
- Native seitenspezifische Ablehnung (z. B. Seitenschutz, CSS-Validierung),
  abweichende Rücklesung nach einem erfolgreichen Edit oder anerkannte, aber
  noch nicht beobachtete Linkaktualisierung: `unconfirmed`, genaue Diagnose
  soweit verfügbar, nächste Seite. Ein möglicher Schreibeffekt wird nicht
  als ausgeschlossen behauptet.
- Globale oder nicht eindeutig isolierbare Fehler (Verbindung, Freigabe,
  Ratenlimit, unbekannter interner Fehler) verhindern weitere Schreibvorgänge.
  Eine fehlgeschlagene DB-Commit-/Replikationsbestätigung oder nicht
  protokollierter Claim darf nicht als verbrauchte Planposition gelten.
  Explizite Stopps bleiben wirksam.
- `next` ist der nächste noch nicht verbrauchte Planindex, nicht die
  Anzahl bestätigter Ergebnisse. Paketantworten enthalten
  `confirmedTotal`, `observedLaterTotal`, `exceptionTotal`.
  Der vollständige Bericht enthält auch alle Ausnahmen mit Titel, Status,
  Bearbeitungsstufe und vorhandenen nativen Diagnosen. Keine allgemeine
  Prüfung aller Parser- oder fachlichen Inhaltsfehler nach jeder Bearbeitung;
  dafür stehen die vorhandenen Diagnosewerkzeuge separat zur Verfügung.

## Zeitversetzte Linkaktualisierungen

Vor einer Wiederaufnahme und Erstellung des Abschlussberichts wird eine
anerkannte, aber zunächst unbestätigte Linkaktualisierung erneut **lesend**
geprüft. Nur bei gleicher Seiten-ID und Basisrevision und strikt späterem
primären `page_links_updated`-Zeitstempel kann der Status
`observed-later` mit einem getrennten `followUp`-Nachweis eingetragen werden.
Der ursprüngliche Abschlussnachweis bleibt unverändert false. Die spätere
Aktualisierung kann auch von einem anderen nativen Vorgang stammen; ihre
Zuordnung zum konkreten Auftrag ist nicht nachgewiesen. Ohne Beobachtung
bleibt der Eintrag unbestätigt. Kein zweiter Purge. Auch unabhängige
Extension-Jobs oder Kategoriefehlerfreiheit sind nicht dadurch bestätigt.

Ein zurückgestellter Bericht kann erneut zur Prüfung vorgelegt werden.
Bei `next = planned` gibt es keine weiteren Seitenbearbeitungen.
Der frühere Bericht bleibt in der Prüfungshistorie unverändert.

## Installation und Fortsetzung von Auftrag 179

1. Bestehendes UserAI-Verzeichnis (0.6.1) sichern und durch dieses Paket
   ersetzen. Bestehende LocalSettings unverändert lassen.
2. Keine Datenbankmigration und kein MCP-Server-Update notwendig.
3. Verbindung/Katalog in ChatGPT neu laden.
4. Bestehenden Auftrag 179 nicht beenden oder archivieren. `order-status`
   kontrollieren, dann `order-resume` aufrufen. UAI erkennt die dokumentierte
   0.6.1-Antwort „Native request acknowledged but matching LinksUpdateComplete
   was not observed …“ als abgeschlossene Planposition und prüft auf spätere
   Linkaktualisierung. Bei unverändertem Stand ist der nächste Index 13.
5. Neue Freigabe desselben unveränderten Plans; danach nur die restlichen
   Seiten ausführen. Keine Wiederholung der ersten 13 Operationen.

Bestehende unbekannte, nicht sicher protokollierte oder systemische
Fehlerzustände werden nicht pauschal umklassifiziert. Keine Änderungen an
der produktiven AufEinWort-Datenbank durch diese Lieferung.

## Verifikation

Getrennte MediaWiki-1.47-/MariaDB-Testdatenbank mit synthetischen Fällen:
Paketverarbeitung bei Revisionskonflikt, nativer CSS-/JS-Ablehnung und
abweichender Rücklesung, Auftragsfortsetzung, Stopps und Freigaben,
Wiederholungsschutz, native Linkaktualisierung sowie SWS-/Class-Integration.
Test eines nachgebildeten 0.6.1-Auftrags mit bestätigter, zunächst nicht
beobachteter nativer Anforderung und späterem Zeitstempel; Wiederaufnahme
mit demselben Index und neuer Freigabe. Zusätzlich Prüfung einer
zurückgestellten Abschlussprüfung ohne erneute Schreiboperation.
Vorhandene veraltete Testannahme zum Notizformular eines bestätigten
Abschlussberichts korrigiert, ohne die produktive Berichtsansicht zu ändern.

Die verspätete native Verarbeitung wurde im Fixture gezielt durch
Unterdrückung des ersten LinksUpdate und eine danach separat ausgelöste
native Aktualisierung modelliert. Produktiver End-to-End-Test mit Auftrag 179
steht aus. Keine Veröffentlichung auf GitHub.
