# UserAI 0.6.0-alpha.2

Korrektur für MediaWiki 1.47: Die Spezialseiten UserAIOrderLog und
UserAIOrderReview deklarieren das unveränderte Recht userai-manage-orders
nun mit getRestriction() statt über den entfernten Konstruktorparameter.
Die zusätzliche zentrale Gruppenprüfung bleibt unverändert.

Beim Update von 0.6.0-alpha.1 das Verzeichnis UserAI vollständig ersetzen.
Keine Datenbankänderung, keine Änderungen an LocalSettings.php, OAuth oder
der Gruppenzuordnung. Kein Neustart des MCP-Adapters erforderlich.
Bei Installation von einer älteren Version zusätzlich die Migrationsanleitung
UPDATE-0.6.0-alpha.1.md befolgen.
