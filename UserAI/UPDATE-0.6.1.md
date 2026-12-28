# User AI 0.6.1 – kontrollierte Linkaktualisierung

Neue Wartungsoperation innerhalb des bestehenden Freigabe- und Auftragsverfahrens.

- Jede vorhandene, lesbare lokale Seite kann unabhängig von Namensraum und
  Inhaltsmodell in einen Wartungsplan aufgenommen werden. Eindeutige Seiten-ID,
  Titel und aktuelle Basisrevision werden freigegeben und erneut geprüft.
- Über order-submit eine separate Liste von maximal 500 expliziten Seiten mit
  action=refresh-page-links, title, pageId, baseRevisionId, summary vorlegen.
  Ohne source oder contentModel; keine Mischung mit Inhaltsbearbeitungen.
- Nach Freigabe aktualisiert refresh-page-links genau die nächste Seite
  (orderId, expectedNext); order-run-package verarbeitet bis zu 100.
- Native API action=purge, forcelinkupdate, keine Rekursion, kein Edit-Aufruf.
  Die normalen Rechte und Ratenlimits von MediaWiki gelten. Der Core besitzt
  separate purge/linkpurge-Limits (Standard 30/60 s für Benutzer).
- Bestätigung erst nach beobachtetem LinksUpdateComplete für dieselbe Seite,
  Revision und nativen Auslöser und unveränderter Identität/Revision beim
  Rücklesen. Kategorien vorher/nachher sind begrenzt erfasste Beobachtungen.
  Bei nicht beobachtetem Abschluss kann ein Job noch ausstehen; keine
  automatische Wiederholung. Unabhängige SWS-/Suchindex-Jobs und künftige
  Revisionen werden ausdrücklich nicht bestätigt.
- Keine direkte Kategorie- oder Linktabellenmanipulation, keine
  Wartungs-Shell, keine Weiterleitungsreparatur oder globalen Löschungen.

Installation: bestehendes UserAI-Verzeichnis aus 0.6.0 ersetzen, vorhandene
LocalSettings unverändert lassen. Keine neue Datenbankmigration und keine
Anpassung des MCP-Adapters erforderlich. Verbindung neu laden, damit der
dynamische Werkzeugkatalog die Wartungsoperation enthält.

## Verifikation dieser Testfassung

Getrennte lokale MediaWiki-1.47-/MariaDB-Testdatenbank mit synthetischen
Seiten: 31 Prüfungen des neuen Werkzeugs im Core, 34 mit SWS 1.0.4 und
Class 0.3.0, 48 Regressionstests der bestehenden Paketverarbeitung.
Geprüft sind insbesondere echte veraltete Kategoriezuordnungen nach
Vorlagenänderung, Class-Einordnungen, Haupt-/Hilfe-/MediaWiki-Namensraum,
Wikitext und JSON, unveränderte Revisionen, getrennte Freigabe,
Wiederholungsschutz, Revisionskonflikt und fehlender Abschlussnachweis.
Die bewusst ausbleibende native Linkaktualisierung wurde durch einen
Test-Hook simuliert; der SWS-interne Worker auf verwalteten Entitätsseiten
und dessen externe Quellaktualisierungen wurden nicht separat getestet.
Produktive AufEinWort- und OAuth-End-to-End-Tests dieser Version stehen
noch aus. Native API-Aufrufe haben keinen atomaren Base-Revision-Parameter
für purge; kurzzeitige konkurrierende Änderungen werden daher durch
Vor-/Rückprüfung erkannt, nicht durch eine globale Bearbeitungssperre
verhindert. Keine Veröffentlichung dieser Testfassung auf GitHub.
