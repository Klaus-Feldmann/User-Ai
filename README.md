# User AI 0.6.0

User AI (UAI) connects an AI assistant to an assigned MediaWiki account. The wiki owns the tool catalogue, access policy, order approvals, execution state and results. The separate MCP adapter discovers and forwards the authenticated catalogue; it does not duplicate wiki business logic.

[MediaWiki extension](https://www.mediawiki.org/wiki/Extension:User_AI) · [Releases](https://github.com/Klaus-Feldmann/User-Ai/releases) · [Deutsch](README.de.md)

## Components and requirements

- **UserAI 0.6.0**: MediaWiki 1.47+, OAuth extension, MySQL/MariaDB. SWS, WikiBaseBridge, Class and ParserProbe are optional. The UAI installer SQL is not qualified for a fresh SQLite or PostgreSQL installation.
- **MCP adapter 0.5.0**: Node.js 22+, npm. The supplied macOS installer uses Python 3.8+ and a Codex stdio connector. The two components have independent version numbers.
- [Tool overview](UserAI/TOOLS.md), [native catalogue](UserAI/catalog/v1.json), [assistant help](UserAI/help/overview.md).

Authenticated readers can inspect wiki pages, search, categories and available structured data. Assigned editors in `uai-editor` can prepare wiki orders including revision-bound page changes and supported SWS schema operations. An authorized approval in the wiki is required for actual writes. Tools depend on the installed extensions and account permissions. SWS entity writes through the newer order engine are not part of this release.

The diagnostic `sws-get-upgrade-status` helps editors prepare and verify SWS/WBB migrations. It reads versions, relevant tables and queues, and obsolete schema options. It does not execute maintenance commands.

## First installation

1. Download the full release bundle and extract it **outside** the web root. Copy only its `UserAI` directory to MediaWiki's `extensions/UserAI`. Install MediaWiki's OAuth extension and its Composer dependencies using its own instructions.
2. In LocalSettings.php add the UAI loader and configure the actual supervisor and assistant **numeric user IDs** using [LocalSettings.example.php](UserAI/LocalSettings.example.php). Enable UAI and maintain connection approval. For permitted order operations assign the supervisor and assistant to `uai-editor`, retaining only the intended native MediaWiki permissions. Readers do not require this group.
3. Back up the database, then from the MediaWiki root run:

   ```sh
   php maintenance/run.php update
   php maintenance/run.php rebuildLocalisationCache --force
   ```

4. Register an OAuth 2.0 authorization-code client following [the adapter guide](server/README.md). From the extracted bundle on the **local AI-client computer** run:

   ```sh
   ./install.command --target "$HOME/Applications/UserAI" --connector userai
   ```

   Use `--allow-page-writes` only if you intend to use wiki-approved orders. The default local connector exposes read-only tools. The installer asks for HTTPS Action/REST API endpoints, OAuth client ID and assigned wiki account ID; the optional client secret is entered privately. It does not request or modify MediaWiki administrator access.
5. Restart the AI client, call `uai-connect`, authenticate as the assigned assistant account, and approve the connection in the wiki as supervisor. The catalog is loaded after approval. Repeated connections use the actual wiki rights and connection state.

## Existing installation

Do not uninstall the wiki database tables. Follow [the upgrade instructions](UPDATE.md) for a clean software installation with preservation of existing data, including the previous public 0.3.4-beta release. The old local server and its order files stay as a backup; the new adapter does not use or import their executable logic.

For the already-tested 0.6.0-alpha.14 extension / 0.5.0-alpha.1 adapter, the new stable versions are compatible with the same server schema and transport. Replace the extension directory; update the adapter using its `update.sh` or perform a clean local installation. No additional UAI database migration is needed from alpha.14.

## Verification and limitations

Typical workflow: connect as an assigned account; inspect the installed tool list; for a small test order approve the draft and concrete plan in the wiki, then check the saved revision and confirm the completion report.

The release is based on the UAI installation used at AufEinWort (MediaWiki 1.47/MariaDB). The actual public 0.3.4-beta SQL/data path to 0.6.0, repeated upgrade and first installation were tested on disposable MariaDB 13.1.2 with native MediaWiki installer/updater. The older extension's pre-release MediaWiki version constraint required a test-only manifest correction for MediaWiki 1.47.0; its old PHP and SQL code remained unchanged. Installer tests used synthetic connection settings and actual npm installation/stdio initialization; no live account or credentials were transferred. See [release notes](RELEASE-NOTES.md).

## License

Softwaredesign: Klaus Feldmann / AufEinWort. Programming: ChatGPT / Sophos. The extension and adapter are [GPL-2.0-or-later](LICENSE). The adapted help material retains its MIT notice. Earlier release instructions and the SAI migration file remain for historical reference; they are not current installation instructions.
