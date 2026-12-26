# UserAI 0.5.0-alpha.8 – Inhaltsmodelle im Auftragsmotor

## Installation

Alpha.7 als Ausgangspunkt; MediaWiki 1.47. Extension und Datenbank sichern.
Das Verzeichnis UserAI vollständig in extensions/UserAI übernehmen.
Keine Migration, keine neuen LocalSettings-Einstellungen, keine Änderungen
an SWS oder dem MCP-Adapter 0.5.0-alpha.1. ChatGPT neu starten bzw. erneut
verbinden, damit der dynamische Werkzeugkatalog neu geladen wird.

## Funktion

order-submit akzeptiert als contentModel pro Änderung:
wikitext (Standardwert), javascript, css, sanitized-css, json, Scribunto
und SWSSchema. Bei Updates ist das exakte Inhaltsmodell aus get-pages
zu übernehmen, ebenso die exakte Basisrevision. Für Anlagen wird das native
Standardmodell des Titels verlangt. Keine Inhaltsmodelländerung.

TemplateStyles und Scribunto müssen für ihre jeweiligen Modelle installiert
sein. Bestehende Gadget-CSS kann sanitized-css sein, auch wenn andere
MediaWiki-CSS-Seiten css verwenden. Vollständigen Quelltext übermitteln.
Die normale SWS-Schema-Prüfung bleibt erhalten. Bei JSON sind abweichende
Formatierung und String-Escapes zulässig; verlustbehaftete native
Normalisierung (z. B. doppelte Schlüssel, Präzisionsverlust, auch eine
abweichende Zahlendarstellung wie 1.0 -> 1) wird vorsorglich abgewiesen.
Wikitext, JS, CSS, sanitized-css und Lua werden exakt rückgelesen.

Native Rechte, Edit-Filter, OAuth-Grants, Seitenschutz, Reauthentifizierung
und Rate Limits bleiben wirksam. Für MediaWiki-JS/CSS sind insbesondere
editinterface und editsitejs bzw. editsitecss erforderlich; für JSON im
MediaWiki-Namensraum editsitejson. MediaWiki 1.47 kann für JS/CSS zusätzliche
Reauthentifizierung verlangen; daraus folgt keine automatische Freigabe durch
UAI. Keine Rechteerweiterung oder Abschwächung von Reauthentifizierung
im Produktivsystem durch dieses Update.

## Lokale Prüfung

Isoliertes MediaWiki 1.47 mit SQLite und nativen ContentHandlern.
Die Testidentität wurde nur im Wegwerfwiki injiziert, OAuth dort nicht
installiert. Ohne die erforderlichen Rechte bzw. frische Authentifizierung
wurden JS-Anlagen dort von MediaWiki tatsächlich abgelehnt. Für die
anschließenden CLI-Tests wurden lokale Testrechte gesetzt und die JS/CSS-
Reauthentifizierung nur in der Testkonfiguration deaktiviert.

- Anlage und Änderung von JavaScript, CSS, sanitized-css/TemplateStyles
  und JSON jeweils per Freigabe, Paket und exakter Revisionsrücklesung bestätigt.
- Vorhandenes Gadget im MediaWiki-Namensraum mit sanitized-css geändert,
  Modellkonvertierung css abgewiesen; unzulässige CSS durch nativen Sanitizer
  abgewiesen, Revision unverändert.
- Keine Ausführung ohne Entwurfs- und konkrete Schreibfreigabe; falsche
  Modelle, fehlendes Modell für Code, falsche Basisrevision, ungültiges
  oder verlustbehaftetes JSON abgewiesen.
- Scribunto-Modell erkannt; native Lua-Anlage lokal nicht bestätigt:
  der mitgelieferte Intel-Lua-Interpreter konnte auf ARM nicht ausgeführt
  werden (Exit 126). Produktiver Test erforderlich.
- SWS-Schema- und Wikitext-Pakettests erneut bestanden.
- Produktive OAuth-Rechte und Reauthentifizierung sind noch zu testen.

Keine Testseiten auf AufEinWort. Änderungen an CategoryAboveAll sind nicht
Teil dieses Updates.
