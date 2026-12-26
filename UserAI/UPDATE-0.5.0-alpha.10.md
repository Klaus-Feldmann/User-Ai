# UserAI 0.5.0-alpha.10 – Auftragsabschluss und MediaWiki-Diagnostik

Voraussetzung: UserAI 0.5.0-alpha.9 und MediaWiki 1.47.
Extension und Datenbank sichern, extensions/UserAI vollständig ersetzen.
Keine Datenbankmigration, keine LocalSettings-Änderung, kein neuer MCP-Adapter.
Für den Verbindungstest ChatGPT-App neu starten.

- Abschlussprüfung: optionales Anmerkungsfeld. Die Bestätigung bestätigt
  die Prüfung, nicht den Erfolg aller Änderungen. Anmerkung bleibt
  in Abschlussbericht, order-status und Auftragslogbuch erhalten.
  Bei Zurückstellen bleibt die bisherige Entscheidungslogik erhalten.
- Native API-Fehler und Warnungen: öffentlicher Fehlercode und Meldung
  werden unter mediaWikiDiagnostics im Ergebnis gespeichert. stage
  kennzeichnet preflight, edit oder readback. Auch bei einem vorzeitigen
  Halt sind die gespeicherten Fehler im Auftragslogbuch nachlesbar.
  Unerwartete interne Fehler bleiben allgemein; keine Stacktraces und
  keine vollständigen API-Antworten im Auftragslogbuch.
- Unveränderte Freigaben, Rechte, OAuth, Reauthentifizierung, native
  Inhaltsvalidierung und Schutz vor Wiederholung eines unbestätigten
  Schreibvorgangs. Die bereits verlorenen Fehlermeldungen früherer
  Aufträge lassen sich nicht rekonstruieren.

Geprüft im isolierten MediaWiki-1.47-Testsystem: native Erlaubnisverweigerung
für JavaScript (protectednamespace-interface, sitejsprotected,
permissiondenied), native TemplateStyles-Sanitizer-Ablehnung,
keine neue Revision bei Ablehnung; Erhalt der Diagnose und Abschlussnotiz
nach Bestätigung; erfolgreiche Code- und JSON-Schreibvorgänge.
Produktiver OAuth-Fall muss im neuen Auftrag geprüft werden.
