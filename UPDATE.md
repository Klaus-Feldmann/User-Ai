# UserAI und UAI-MCP-Server 0.4.2

Für AufEinWort mit MediaWiki 1.47.0 und SemanticWikiSchema 0.8.0. UserAI und MCP-Server gemeinsam aktualisieren.

1. Am Wiki-Server den Ordner `/Library/WebServer/Documents/mediawiki/extensions/UserAI` durch den Paketordner `UserAI` ersetzen.
2. ChatGPT auf dem Rechner des MCP-Servers vollständig beenden. Im entpackten Paket den folgenden Befehl ausführen und ChatGPT danach neu starten.

   ```bash
   ./server/update.sh "/Pfad/zum/installierten/UAI-MCP-Server"
   ```

3. In einem neuen Chat über UAI verbinden. Der MCP-Server meldet `0.4.2`.

Ein neuer Auftrag wird erst angelegt, wenn der bisherige Auftrag abgeschlossen oder angehalten ist. Ein offener Abschlussbericht kann dazu im Wiki bestätigt oder zurückgestellt werden. Nach einem Chatwechsel zeigt `auftrag` ohne Argumente den aktuellen Auftrag. Alte Abschlussberichte bleiben über ihren bisherigen Link erreichbar. Das Wiki schützt den Auftragsablauf und die Fortschrittsanzeige auch bei zwei MCP-Installationen mit demselben AufEinWort-Konto.

Das Update verwendet das vorhandene Datenbankschema und die vorhandenen Auftragsdaten.
