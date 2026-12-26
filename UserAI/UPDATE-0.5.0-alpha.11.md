# UserAI 0.5.0-alpha.11 – Seitenstatus und Wartungslisten

Voraussetzung: UserAI 0.5.0-alpha.10 und MediaWiki 1.47.
Extension sichern und extensions/UserAI vollständig ersetzen. Keine
Datenbankmigration, keine LocalSettings-Änderung, kein neuer MCP-Adapter.
Für den Verbindungstest ChatGPT-App neu starten bzw. den Werkzeugkatalog neu laden.

## Änderungen

- get-page nach Titel: status ok (bisherige native Seitendaten plus Status),
  missing (berechtigter Titel ohne aktuelle lokale Seite), not-readable
  (keine Bestätigung der Existenz und keine Seitendaten). Ungültige Argumente
  und technische Fehler bleiben Werkzeugfehler. missing bedeutet nicht
  notwendigerweise, dass eine Seite früher existierte.
- list-maintenance-pages: Die zulässigen kanonischen Namen werden aus den
  registrierten QueryPages und Spezialseiten des installierten MediaWiki
  abzüglich APIUselessQueryPages ermittelt. Katalog und serverseitige Prüfung
  verwenden dieselbe Logik. Class 0.3.0-alpha.3 stellt Wantedclasses und
  Unusedclasses ohne weitere UAI-Konfiguration bereit. API-Rechte und
  Cache-/Größenbeschränkungen bleiben maßgeblich.
- Native Fehler dieser beiden Werkzeuge behalten öffentliche MediaWiki-
  Diagnoseinformationen als mediaWikiDiagnostics im API-Fehler. Bei einem
  fehlgeschlagenen Rücklesen nach einer Auftragsänderung wird der Schreibvorgang
  nicht als bestätigt gewertet.

Keine Werkzeuge für archivierte oder gelöschte Inhalte hinzugefügt.

## Test

Auf einer vorhandenen, einer gelöschten bzw. fehlenden und einer nicht
lesbaren Seite get-page prüfen. UAI darf bei fehlendem Leserecht die Existenz
nicht bestätigen. Wartungslisten Wantedcategories, Wantedclasses und
Unusedclasses lesen und die Seitennavigation testen. Bei Class-Deaktivierung
dürfen die beiden Class-Namen im Werkzeugkatalog nicht erscheinen.
