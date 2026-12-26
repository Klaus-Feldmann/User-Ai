# UserAI 0.5.0-alpha.9 – Inhaltsmodelle in der Schreibfreigabe

Voraussetzung Alpha.8 und MediaWiki 1.47. Extension und Datenbank sichern;
Verzeichnis UserAI vollständig in extensions/UserAI ersetzen. Keine
Datenbankmigration, keine LocalSettings-Änderung, kein neuer MCP-Adapter.
Für den anschließenden Verbindungstest die ChatGPT-App neu starten.

In Spezial:UserAI-Auftragsprüfung wird oberhalb des scrollbaren konkreten
Schreibplans (Phase fields) die Zeile „Inhaltsmodelle:“ mit Modellbezeichnungen
und Seitenzahlen angezeigt. Quelle ist ausschließlich der unverändert
gespeicherte Prüfdokument-Quelltext, der exakt dem genehmigten Schreibplan
entspricht. Fehlende Modellangabe bedeutet wie im Motor wikitext.
Ältere freitextbasierte Freigaben werden nicht interpretiert; Entwürfe und
Abschlussberichte erhalten bewusst keine solche Planübersicht. Die
Übersicht bleibt nach der Schreibfreigabe sichtbar.

Wikitext neutral, JS/Lua mit destruktivem Aufmerksamkeitshintergrund,
CSS/sanitized-css mit Warnhintergrund, JSON/SWSSchema mit progressivem
Hintergrund – ausschließlich MediaWiki-Farbvariablen. Die Farben sind
keine Aussage über die Sicherheit eines individuellen Quelltexts. Die
ursprüngliche Vorschau, die tatsächlichen Freigaben, der Auftragsmotor,
Inhaltsmodelle, Prüfrechte sowie OAuth bleiben unverändert.

Der lokale Test der Spezialseite bestätigt die korrekte Zählung aller
Alpha.8-Modelle, den Wikitext-Standard, die Lage oberhalb der Vorschau,
Escaping, die Sichtbarkeit nach Freigabe und die Nichtanzeige bei
Entwürfen, Berichten und Altdaten. Bestehende Tests für Zugangskontrolle,
CSRF, Entscheidungen und Freigabeentzug laufen unverändert weiter.
Die produktive Darstellung ist im nächsten Auftrag zu prüfen.
