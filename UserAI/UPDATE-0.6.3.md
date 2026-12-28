# UserAI 0.6.3 – RPL-Wartungsaufträge

- Bearbeitungsaufträge (Inhalt erstellen/ändern): höchstens 500 eindeutige Seiten.
- Wartungsaufträge (Seitenverknüpfungen aktualisieren): höchstens 5.000 eindeutige Seiten; keine Vermischung mit Inhaltsbearbeitungen.
- Mit installiertem RPL 0.4.0 wird `order-submit-rpl` angeboten. Nach Entwurfsfreigabe genügt der Seitentitel und die Auswahl `current`, `subpages`, `category` oder `class`. Die Kategorie-/Einordnungsauswahl ist unmittelbar, nicht rekursiv. Unterseiten werden tiefste zuerst verarbeitet.
- Bei mehr als 5.000 Seiten bleibt der Auftrag in der Recherchephase; `partialSelectionAvailable=true` verlangt eine Entscheidung. Nur nach ausdrücklicher Zustimmung mit `allowPartial=true` erneut vorlegen. Dann werden 5.000 zugehörige Seiten ohne Oberseite ausgewählt. Keine automatische Folgeauswahl oder Wiederholung. Eine vollständige Auswahl enthält die Oberseite als letzte Position.
- Der konkrete unveränderliche Plan mit IDs und Revisionen benötigt weiterhin Schreibfreigabe. Die Ausführung erfolgt über `order-run-package` in Paketen von bis zu 100 unter derselben Freigabe. UAI ruft die tatsächliche RPL-API auf; keine ersatzweise native Purge-Operation. Oberseite nur nach bestätigten vorangehenden Aktualisierungen. Keine Inhaltsrevision.
- Große Ergebnislisten bleiben gespeichert; `order-status` liefert Summen und Seiten zu höchstens 100 Ergebnissen (`resultOffset`, `resultLimit`, `nextResultOffset`). Große Berichte sind kompakt gespeichert; Kategorienamen und Diagnosetexte werden begrenzt und Auslassungen kenntlich gemacht.
- Plan-Größenlimits: 2 MiB für Inhalt, 4 MiB für Wartung. Bestehende Datenbankfelder bleiben unverändert.

## Installation

Beide Extension-Verzeichnisse ersetzen. Kein Datenbankupdate und kein MCP-Serverupdate nötig. RPL bleibt optional; bisherige explizite UAI-Wartungsaufträge funktionieren auch ohne RPL. UAI stellt das neue Werkzeug nur bei installiertem kompatiblem RPL bereit.

Benötigt der UAI-Ausführende das RPL-Recht noch, dieses für die gewünschte Gruppe freigeben, beispielsweise:

```php
$wgGroupPermissions['uai-editor']['refreshpagelinks'] = true;
```

Die nativen Rechte und UAI-Freigaben werden weiterhin geprüft. Keine automatische Rechteerweiterung.

## Prüfung

Isolierte MediaWiki-1.47.0-/MariaDB-Integration: `tests/local-rpl-scope.php`. Teilselection bei kleiner Testgrenze, exakte Grenze, tatsächlicher RPL-Aufruf, Revisionsidentität, Oberseiten-Schutz bei Konflikt, Inhaltsgrenze und Ergebnisprojektion mit 5.000 Einträgen. Ein echter 5.000-Seiten-Durchlauf auf AufEinWort steht noch aus.
