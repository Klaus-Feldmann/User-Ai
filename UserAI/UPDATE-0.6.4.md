# UserAI 0.6.4 – Endgültiges Beenden und RPL-Auswahlgrenze

## Auftragslogbuch

Ein angehaltener Auftrag (stopped) bietet zwei voneinander unabhängige
Möglichkeiten: „Wieder aufnehmen (erneute Freigabe)“, sofern der Arbeitsstand
sicher fortsetzbar ist, und „Auftrag endgültig beenden“. Die zweite Schaltfläche
ist auch dann verfügbar, wenn eine Wiederaufnahme nicht möglich ist.

- Endgültiges Beenden ist nur nach dem Anhalten möglich. Ein laufender oder
  noch ungeklärter Schreibvorgang (executing, stop-requested) wird dadurch
  nicht abgeschlossen.
- Der Auftrag erhält den Zustand closed, ohne dass ein Abschlussbericht
  als bestätigt ausgegeben wird. Es ist keine erneute Freigabe oder
  Wiederaufnahme möglich.
- Bestehende Pläne, Ergebnisse, Freigabeentscheidungen und Vorgänge bleiben
  erhalten. Der neue Vorgang close protokolliert den ausführenden Benutzer.
  Erneute Aufrufe sind idempotent.
- Der Browser verwendet ein eigenes POST-Formular mit auf Auftragsnummer
  und Aktion beschränktem CSRF-Token. Die bestehenden UAI-Rechte gelten.
- Das Werkzeug order-close erlaubt die gleiche Funktion für uai-editor
  über UAI, nur nach ausdrücklichem Auftrag des Betreuers. Der Status und
  das Logbuch melden canClose getrennt von canResume.

## RPL-Wartungsaufträge

Das Werkzeug order-submit-rpl erhält den optionalen Parameter selectionLimit
(1–5000, Standard 5000). Die allgemeine Grenze von 5000 Wartungsseiten und
500 Inhaltsbearbeitungen bleibt unverändert. Bei Überschreitung der gewählten
Grenze wird zunächst die Entscheidung des Betreuers eingeholt. Mit
zustimmendem allowPartial=true entsteht ein begrenzter Plan ohne Oberseite.
Anschließend ist die konkrete Schreibfreigabe weiterhin erforderlich.

## Installation

Nur UserAI auf 0.6.4 aktualisieren. RPL 0.4.0, MCP und Datenbankschema bleiben
unverändert. Nach dem Austausch die App neu starten, damit der neue
Werkzeugkatalog geladen wird.

## Prüfung

Isolierte MediaWiki-1.47.0-/MariaDB-Integration, PHP-Syntax und bestehende
Lebenszyklustests. Geprüft: RPL-Teilplan mit niedriger individueller Grenze,
Auftragszustände, Abweisung des Endens eines aktiven Auftrags, gerenderte
Logbuch-POST-Schaltflächen, Rechteprojektion, unveränderte Historie und
Plan/Ergebnisse, keine Auftragswiederaufnahme nach dem Enden sowie keine
doppelte Protokollierung. Die tatsächliche Bedienung in AufEinWort und ein
Wartungsauftrag mit 2000 Seiten stehen noch aus.
