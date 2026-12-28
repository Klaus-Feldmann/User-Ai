# UserAI 0.6.5 – Archivierung im zentralen Auftragslogbuch

Die bisher nur für Altaufträge verfügbare Archivierung ist wieder für
Aufträge des aktuellen Auftragsmotors verfügbar.

- Endgültig beendete Aufträge (closed) ohne bestätigten Bericht und
  abgeschlossene Aufträge mit bestätigtem Bericht (confirmed) können
  archiviert werden, sobald keine Freigaben mehr offen sind.
- Angehaltene, noch fortsetzbare, laufende und ungeklärte Aufträge sowie
  Aufträge mit ausstehender Berichtbestätigung dürfen nicht archiviert werden.
- Im Auftragslogbuch führt „Archivieren“ zur Ablage unter „Abgelegte
  Aufträge“. „Aus dem Archiv zurückholen“ stellt den Eintrag wieder in der
  Hauptliste dar. Die Funktion ist reversibel; sie ändert weder Zustand,
  Plan, Ergebnisse noch Freigaben und löscht keine Auftragshistorie.
- Originale Auftraggeber/Auftragnehmer bleiben auch bei einem Wechsel der
  ausführenden Identität erhalten. Die Ereignisse archive/restore
  protokollieren den tatsächlich handelnden Benutzer. Wiederholte Anfragen
  erzeugen keinen doppelten Archiveintrag und kein doppeltes Ereignis.
- Die bestehende Logbuchberechtigung und POST-/CSRF-Prüfung gelten
  unverändert. Die Archivierung ist eine Anwenderfunktion im zentralen
  Auftragslogbuch; get-order-log liefert canArchive und canRestore.
  Kein zusätzliches schreibendes UAI-Werkzeug.

## Installation

Nur UserAI auf 0.6.5 aktualisieren. Die vorhandene Tabelle
uai_order_archive wird weiterverwendet; kein Datenbankupdate und keine
Änderung an RPL 0.4.0 oder am MCP-Server erforderlich.

## Prüfung

Isolierte MediaWiki-1.47.0-/MariaDB-Prüfung:
tests/local-order-log.php (beendete und bestätigte Aufträge, Wechsel des
Ausführenden, Archiv-/Hauptliste, Wiederherstellung, unveränderte
Auftragsdaten, gerenderte Schaltflächen, Rechteprojektion, Idempotenz,
Abweisung nicht archivierungsfähiger Zustände);
tests/local-legacy-close.php (Altaufträge);
tests/local-rpl-scope.php (RPL und endgültiges Beenden unverändert).
Die praktische Prüfung der neuen Schaltflächen auf AufEinWort steht aus.
