# UserAI 0.4.5 und UAI-MCP-Server 0.4.12

Die Wiki-Erweiterung 0.4.5 ist unverändert. Bestehende Installation von UserAI 0.4.5: ausschließlich den MCP-Server aktualisieren.

1. KI-App beenden.
2. ZIP entpacken und im entpackten Paket den Updater ausführen:

   ```sh
   ./server/update.sh "/Pfad/zum/installierten/UAI-MCP-Server"
   ```

3. App neu starten und über UAI verbinden. Erwartete Serverversion: 0.4.12.

OAuth, Verbindungsdaten, Aufträge und Freigaben bleiben erhalten. Kein MediaWiki-Wartungslauf für das reine Serverupdate. Bei Aktualisierung einer älteren Wiki-Erweiterung als 0.4.5 muss diese ersetzt und MediaWiki update ausgeführt werden. Erstinstallation siehe README.

[Server-Änderungen](server/UPDATE-0.4.12.md)
