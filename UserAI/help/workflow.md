# UserAI-Auftragsablauf (0.6.0-alpha.1)

Reine Leseanfragen benötigen nur eine UAI-Verbindungsfreigabe. Bei gewünschten
Änderungen den vollständigen Entwurf mit order-create vorlegen. Keine weiteren
Aufträge anlegen, solange ein Auftrag offen ist. order-status zeigt den Stand
und den Link zur gegebenenfalls erforderlichen Freigabe. Freigabelink einmalig
im laufenden Turn anzeigen und anschließend mindestens 20 Sekunden bis zur
nächsten Statusabfrage warten. Solange eine Freigabe aussteht, denselben
Auftrag wiederholt abfragen, statt den Turn zu beenden und einen zusätzlichen
Chat-Prompt zu verlangen. Bei Ablehnung, Ablauf oder Stopp nicht fortfahren.
Der Zustand research
bezeichnet einen freigegebenen Entwurf. order-status mit orderId liefert
den Entwurf und review.phase, review.status, review.decision sowie
review.feedback, auch nach einem Verbindungswechsel. Eine Anmerkung beim
Freigeben des Entwurfs ist verbindlich und erfordert keine erneute Freigabe
des Entwurfs, sofern sie unverändert übernommen wird. Bei Unklarheit oder
beabsichtigter Abweichung kann order-revise mit derselben orderId und einem
vollständigen überarbeiteten Entwurf eine neue Entwurfsprüfung einleiten,
sofern canRevise true ist. Ein mit Änderungswunsch gestoppter Entwurf oder
Schreibplan kann ebenso neu vorgelegt werden, solange kein Schreibversuch
stattfand. Alte Prüfungen bleiben im Logbuch; Plan und Checkpoint werden
verworfen. Ein Änderungswunsch zum konkreten Schreibplan gibt diesen nicht
frei. Widerrufene, abgelaufene, teilweise verarbeitete oder ungeklärte
Aufträge dürfen nicht auf diese Weise reaktiviert werden.
Arbeitsstände mit order-checkpoint
serverseitig ablegen. get-pages liest bis zu 50 aktuelle Quelltexte mit
Revisionsnummern in einer nativen Abfrage; nur status ok ist ein gültiger
Ausgangspunkt. Bei deferred kleinere Lesepakete anfordern. list-pages
unterstützt native Titelpräfixe; list-pages und list-page-usage liefern bis
zu 500 kompakte Einträge pro Aufruf. order-submit enthält die vollständigen konkreten
Seitenanlagen/Änderungen einschließlich der Basisrevision bei Änderungen.
Die Liste wird auf dem Wiki unveränderlich gespeichert und zur gemeinsamen
Schreibfreigabe vorgelegt. Erst state ready gestattet order-run-package oder order-run.
order-run-package nimmt dieselbe orderId, expectedNext (den zuletzt gespeicherten
serverseitigen next-Index) und optional limit (1–100, Standard 100). Jede
Änderung wird einzeln beansprucht, dauerhaft festgeschrieben, ausgeführt,
rückgelesen und ihr Ergebnis vor der nächsten Änderung festgeschrieben.
Nach 8 Sekunden Laufzeit wird keine weitere Änderung begonnen, auch wenn
das Paketlimit noch nicht erreicht ist. Ein einzelner langsamer Vorgang
kann länger dauern. Die Antwort enthält processedInPackage, confirmedTotal, observedLaterTotal, exceptionTotal,
next und nur die Ergebnisse dieses Pakets; order-status liefert weiterhin
alle Einzelergebnisse. Nur bei ready und mit dem neuen next fortfahren.
Falls kein Fortschritt erzielt wurde, zuerst order-status auslesen.
Bei Abbruch oder Zeitüberschreitung keinen Paketaufruf blind wiederholen.
Der ältere Einzelaufruf order-run bleibt verfügbar. Bei executing ist die Ausführung
oder das Ergebnis unsicher und darf nicht wiederholt werden. order-status zeigt
nach der letzten Ausführung den Abschlussbericht (state report). Diesen zur
Bestätigung als Textlink vorlegen. Keine weiteren Änderungen einschieben.
Mit order-stop einen Auftrag anhalten; alternativ im Auftragslogbuch durch jedes Mitglied von uai-editor. Bei einem laufenden oder ungeklärten Schreibvorgang zeigt stop-requested an, dass keine weiteren Änderungen begonnen werden dürfen. Ein bestätigtes Ergebnis des bereits begonnenen Vorgangs wird weiterhin eingetragen. Ohne Ergebnis bleibt der Zustand ungeklärt.

Ab Alpha.7 unterstützt order-submit zusätzlich Schema-Anlagen und -Änderungen:
contentModel: SWSSchema, vollständiger Schema-JSON-Quelltext (nicht die
normalisierte Ausgabe von sws-get-schema), Titel Schema:S…, bei Änderungen
exakte Basisrevision aus get-pages. Unbetroffene Felddefinitionen, Metadaten,
Identität und Feldschlüsselgeschichte erhalten. Die konkrete Freigabe erfasst
auch das Inhaltsmodell. Fehlt es, ist ausschließlich wikitext erlaubt.
Keine Inhaltsmodellkonvertierung. SWS muss installiert sein. SWS prüft das
Schema beim Speichern selbst. Die Rücklesung prüft Revision, Inhaltsmodell
und JSON-Inhalt einschließlich Feldreihenfolge; Formatierung darf abweichen.
Für Neuanlagen sind formatVersion 2, die zum Titel passende S-ID, Sprache und
Label erforderlich. Erst nach Freigabe reserviert SWS die Identität; falls die
vergebene ID von der genehmigten abweicht, erfolgt keine Seitenanlage, das
Ergebnis nennt die reservierte ID. Die Reservierung kann eine Nummer belegen;
nie automatisch erneut reservieren oder abweichende Titel anlegen.
Danach direkt mit sws-get-schema die SWS-Sicht prüfen. Entitäts-Schreibvorgänge,
Löschungen, Verschiebungen und autonome Hintergrundläufe sind weiterhin nicht
unterstützt. Keine Umgehung durch direkte native Schreibzugriffe.

## Weitere Inhaltsmodelle (Alpha.8)

order-submit unterstützt zusätzlich javascript, css, sanitized-css, json und
Scribunto. Bei Änderungen das exakte contentModel aus get-pages und dessen
revisionId als baseRevisionId übernehmen; bei Anlagen muss das angegebene
Modell dem von MediaWiki für den Titel bestimmten Standardmodell entsprechen.
TemplateStyles verwendet sanitized-css, Lua-Module Scribunto. Eine bestehende
Gadget-CSS kann sanitized-css statt css sein. Keine Modellkonvertierung.
Für die Freigabe den vollständigen Quelltext übermitteln, keine Ausschnitte.
JavaScript, CSS, Lua und Wikitext werden bei der Rücklesung exakt mit dem
freigegebenen Quelltext oder dessen nativer MediaWiki-Zeilenendennormalisierung
verglichen (CRLF/CR zu LF, nachgestellte Leerzeichen entfernt). Andere
Quelltextabweichungen bleiben unbestätigt.
JSON darf durch den nativen Handler neu formatiert werden, aber nicht
inhaltlich verändert werden; verlustbehaftete Normalisierung, doppelte
Schlüssel oder geänderte Zahlendarstellung werden vor Freigabe abgewiesen.
TemplateStyles und Scribunto müssen installiert sein. MediaWiki prüft die
native Syntax bzw. den Sanitizer beim Speichern wie bei einem gewöhnlichen
Edit. Die Rechte der autorisierten Identität, OAuth-Grants und eventuelle
Reauthentifizierung für seitenweites JS/CSS bleiben erforderlich.
Bei unbestätigter Bearbeitung den tatsächlichen Seitenstand prüfen,
nicht erneut ausführen.

## Auftragslogbuch

get-order-log liest die zentrale Historie ohne Auftragserstellung. Mit
scope=current, archived oder all lassen sich auch alte Aufträge und
abgelegte Einträge prüfen. Freigabestatus und ursprüngliche Entscheidung
sind getrennte Angaben. Seit 0.6.5 können berechtigte uai-editor-Mitglieder
endgültig beendete und bestätigte Aufträge sowie geeignete Altaufträge
im zentralen Logbuch archivieren und wieder zurückholen. Ein lediglich
angehaltener, laufender oder noch unbestätigter Auftrag kann nicht
archiviert werden. Die Ablage ist reversibel und verändert weder den
Auftragszustand noch den Abschlussbericht. canArchive und canRestore
werden im lesenden get-order-log zurückgegeben.


## Zentrale Auftragsbearbeitung
Auftragswerkzeuge setzen die Gruppe uai-editor voraus. Alle Mitglieder können
jeden Auftrag anhand der zentralen Nummer einsehen und stoppen. Ein gestoppter oder sicher fortsetzbarer angehaltener
Auftrag kann mit order-resume unter derselben Nummer wieder aufgenommen werden,
wenn alle verbrauchten Indizes dauerhaft protokollierte, einzeln abschließbare
Ergebnisse haben. Er erhält eine neue Freigabe; bereits protokollierte
Vorgänge werden nicht wiederholt. Andere Ausführende können
den Auftrag so übernehmen, ohne den ursprünglichen Auftraggeber oder
Auftragnehmer zu überschreiben. Chatverläufe werden nicht übertragen. Der
Arbeitsstand ist im Auftrag und die Zuständigkeit im Logbuch erfasst.

Fehlt ein Werkzeug im aktiven Katalog, get-agent-context mit
includeToolCatalog=true aufrufen. Ist ein installiertes Auftragswerkzeug inaktiv,
den Benutzer auf die benötigte Gruppe uai-editor hinweisen.

For migrations and adjustments, begin with read-only inventory and check the installed tool catalog. Plan concrete operations, obtain the applicable research/write approvals, verify each result and record failures. Do not assume a universal source-to-target mapping or remove source data before verification. Database/extension updates remain administrative work.

Seit 0.6.1: Linkaktualisierung als eigenständiger Wartungsauftrag (keine Mischung mit Inhaltsbearbeitung). order-submit erhält je Seite action=refresh-page-links, title, pageId, baseRevisionId und summary, ohne source/contentModel. Nach Freigabe mit refresh-page-links genau eine oder mit order-run-package bis zu 100 Seiten ausführen. Die Seitenauswahl erfolgt vorher lesend; keine rekursive Verarbeitung. Eine bestätigte native Linkaktualisierung setzt LinksUpdateComplete der freigegebenen Revision und unveränderte Seitenidentität bei der Rückprüfung voraus. Aufträge mit unbestätigter Aktualisierung nicht automatisch wiederholen; erst Ursache und Jobstand prüfen. Andere Extension-Jobs gelten nicht als bestätigt. Kategorieänderungen sind begrenzte Beobachtungen, keine universelle Fehlerdiagnose.


Seit 0.6.2: Ein isolierter Seitenfehler (z. B. Revisionskonflikt, seitenspezifische
native Ablehnung, abweichende Rücklesung nach erfolgreichem Edit oder noch
nicht beobachteter Abschluss einer anerkannten Linkaktualisierung) verbraucht
seinen Index. Die nächste freigegebene Seite darf bearbeitet werden, solange
state ready ist; keine Wiederholung einer bereits protokollierten Operation.
Nicht bearbeitete, unbestätigte und abweichende Einzelvorgänge im Abschlussbericht
aufführen. Globale Fehler (z. B. Ratenlimit, abgelaufene Verbindung, fehlende
Freigabe, nicht bestätigter DB-Commit, unbekannter interner Fehler) und
ungeklärte Claims stoppen weiterhin. Ein gestoppter bzw. sicher fortsetzbarer
alter halted-Auftrag erhält über order-resume eine neue Freigabe am
unveränderten nächsten Index. Auf Wunsch des Betreuers anhalten.

Vor Wiederaufnahme und Erzeugung des Abschlussberichts werden anerkannte, aber
noch nicht beobachtete Linkaktualisierungen lesend erneut geprüft. Bei derselben
Seiten-ID und Basisrevision und einem strikt späteren primären
page_links_updated-Zeitstempel erscheint status observed-later samt followUp;
das ist ein Nachweis einer späteren Linkaktualisierung, keine nachträgliche
Behauptung, dass der konkrete LinksUpdateComplete-Hook beobachtet wurde.
Ursprung des Updates bleibt ungeklärt; weder Kategoriefehlerfreiheit noch
unabhängige Extension-Jobs werden automatisch bestätigt. Ohne späteren
Nachweis bleibt der Vorgang unconfirmed. Kein erneuter Purge. Ein bereits
erzeugter Abschlussbericht bleibt unverändert.

Ist zum Abschlussbericht noch ein nativer Wartungsvorgang ausstehend, kann
der Betreuer den Bericht zurückstellen und den Auftrag erneut zur Berichtprüfung
aufnehmen; bei next = planned werden dabei keine Seiten erneut verarbeitet.


### Endgültiges Beenden eines angehaltenen Auftrags (0.6.4)

Ein angehaltener Auftrag kann im UAI-Auftragslogbuch über „Auftrag endgültig
beenden“ oder durch das Werkzeug order-close endgültig beendet werden.
Ein Auftrag im Zustand stopped kann andernfalls weiterhin mit neuer Freigabe
wieder aufgenommen werden, sofern sein Arbeitsstand dies zulässt.
Das endgültige Beenden bewahrt alle Ergebnisse und Freigabeentscheidungen
und erzeugt keinen bestätigten Abschlussbericht. Laufende oder ungeklärte
Schreibvorgänge (executing/stop-requested) dürfen dadurch nicht geschlossen
werden. Nur uai-editor-Mitglieder können den Auftrag beenden.

Bei order-submit-rpl kann selectionLimit die Auswahlgrenze für einen
einzelnen Wartungsauftrag auf 1 bis 5000 Seiten setzen (Standard 5000).
Bei einer Überschreitung bleibt der Auftrag in der Recherchephase; erst nach
ausdrücklicher Zustimmung zur Teilverarbeitung darf allowPartial=true
gesetzt werden. Dann wird die Oberseite nicht ausgewählt. Die konkrete
Schreibfreigabe bleibt erforderlich.
