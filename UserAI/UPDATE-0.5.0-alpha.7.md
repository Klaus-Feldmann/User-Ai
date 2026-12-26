# UserAI 0.5.0-alpha.7 – SWS-Schemata im Auftragsmotor

## Installation

Voraussetzung Alpha.6, MediaWiki 1.47 und für die Schema-Schreibfunktionen SWS 1.0.0.
Extension und Datenbank sichern, das Verzeichnis UserAI vollständig in
extensions/UserAI übernehmen. Keine Datenbankmigration und keine neuen
LocalSettings-Einstellungen. MCP-Adapter 0.5.0-alpha.1 und SWS 1.0.0 bleiben
unverändert. App neu starten bzw. neu verbinden, damit der Katalog neu geladen
wird.

## Funktion

`order-submit` akzeptiert zusätzlich pro Änderung das optionale Feld
`contentModel` (`wikitext` oder `SWSSchema`). Ohne Angabe ist nur Wikitext
zulässig. Bestehende Seiten und Namensraumvorgaben müssen zum Modell passen;
keine Inhaltsmodellkonvertierung. SWS-Schemata werden als vollständiger
JSON-Quelltext geändert, nicht anhand der normalisierten Schema-Ansicht.
Bei Updates werden Titel und genaue Basisrevision wie bisher geprüft.
Für Neuanlagen muss die genehmigte S-ID im Titel mit `id` (`formatVersion: 2`)
übereinstimmen. SWS vergibt die Identität über die eigene Registry erst nach
der konkreten Schreibfreigabe. Ist die zugewiesene S-ID nicht die genehmigte,
wird keine Seite angelegt; das Ergebnis nennt die reservierte Kennung. Dabei
kann eine ungenutzte ID-Reservierung verbleiben, entsprechend der SWS-Regel,
Identitäten niemals erneut zu verwenden. Keine automatische Wiederholung.

Native Rechte, Edit-Filter, SWS-Validierung und Rate Limits bleiben wirksam.
Die Rücklesung prüft Inhaltsmodell, Revision und vollständiges JSON (reine
Formatierungsunterschiede zulässig; Reihenfolge von Feldern/Listen bleibt
relevant). Wikitext wird weiter bytegenau verglichen. Das Abschlussprotokoll
und die Paketlogik bleiben erhalten. Die SWS-Sicht ist zusätzlich mit
`sws-get-schema` zu überprüfen. Der Katalog behält dieselben Werkzeugnamen.

Dies stellt Schema-Anlage und Schema-Änderung wieder bereit. Entitätsanlagen
und Entitätsfeldänderungen benötigen später eine eigene Übernahme aus 0.4.x
in den Auftragsmotor (SWS-Entitäts-API, Revisionsbindung und Ergebnisprüfung).
Es werden keine SWS- oder MCP-Dateien mitgeliefert oder verändert.

## Lokale Funktionsprüfung

Isoliertes MediaWiki 1.47.0/SQLite mit tatsächlichem SWS-1.0.0-ContentHandler
und SWS-Identitätsregistry. Die Testidentität wurde nur im Wegwerfwiki
injiziert; produktive OAuth-Prüfung bleibt unverändert.

- Keine Schemaanlage ohne Entwurfs- und konkrete Schreibfreigabe.
- Falsches Inhaltsmodell, ungültiges JSON, abweichende Titel-ID abgewiesen.
- Schema angelegt und per nativer Revisionsabfrage sowie SWS-Schema-Lookup
  verifiziert; danach Schema geändert und zweites Schema im selben Paket
  angelegt. Beide Änderungen bestätigt.
- Unverändertes Schema als No-change-Update anhand seiner Basisrevision bestätigt.
- Abweichende S-ID im SWS-Reservierungstest erzeugt keine Seite; reservierte
  Kennung protokolliert.
- Wikitext-Sammelaufträge: Paketfreigabe, Stopp, Basisrevision, veralteter
  Fortschrittsindex, Rücklesung und Abschlussbericht erneut getestet.

Die produktive Installation, OAuth, MariaDB sowie S13/S14 stehen als reale
AufEinWort-Funktionstests noch aus. Keine Wiki-Testseiten auf AufEinWort.
