# Wikitext und SWS

Verwende #sws-value zum Anzeigen gespeicherter Werte und #sws-table für Tabellen.
Verwende {{#sws-set:Einordnungsname=Wert}} für eine Seiteneinordnung.
Der Aufruf gilt für die Seite, die ihn enthält oder per Vorlage einbindet.
Der Aufruf ist standardmäßig unsichtbar; |show zeigt den Wert gemäß Datentyp,
|show|nolink ohne Link. Class-Zuordnungen sind davon unabhängig.
Lies bestehende SWS-Seiteneinordnungen und ihre Datentypen mit
sws-read-classifications, sofern verfügbar. Ab SWS 0.10 kann
{{#sws-set-node:Feldname}} ein vorhandenes #sws-set-Feld als Knotenzusatz-Fallback
auswählen. Der normale #sws-set-Aufruf setzt weiterhin den Wert.
Wikitextänderungen erfolgen im neuen serverseitigen Auftragsablauf.
Die spezialisierte SWS-Rückleseprüfung wird separat migriert.
