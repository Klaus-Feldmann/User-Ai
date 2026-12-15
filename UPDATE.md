# UserAI und UAI-MCP-Server 0.4.5

UserAI und MCP-Server gemeinsam aktualisieren. Die Kombination mit SemanticWikiSchema 0.9.0 stellt gespeicherte Tabellenseiten für UAI bereit.

1. Den Ordner `extensions/UserAI` im MediaWiki durch den Paketordner `UserAI` ersetzen. Im MediaWiki-Hauptordner `php maintenance/run.php update` ausführen.
2. ChatGPT auf dem Rechner des MCP-Servers beenden. Im entpackten Paket den folgenden Befehl ausführen und ChatGPT danach neu starten.

   ```sh
   ./server/update.sh "/Pfad/zum/installierten/UAI-MCP-Server"
   ```

3. Über UAI verbinden und prüfen, ob der Server `0.4.5` meldet.

Beim Upgrade von 0.4.2 bleiben Aufträge und Freigaben erhalten. Der MediaWiki-Updater ergänzt Zeitstempel und Entscheidungen für das Auftragslogbuch. Bei einer Erstinstallation die [Installationsanleitung](README.md#installation) befolgen.

Nach der Schreibfreigabe startet UAI einen allgemeinen Schreibauftrag einmal über `uai-schreibauftrag-starten`. Der MCP-Server arbeitet die Liste mit Rückleseprüfung ab. Das Wiki zeigt Fortschritt und Abschlussbericht. Die Bestätigung des Abschlussberichts entfernt die letzte Meldung aus dem Banner. Unter `Spezial:UserAI-Auftragslogbuch` können Betreuer erfasste Aufträge, Freigaben und Berichte erneut öffnen.
