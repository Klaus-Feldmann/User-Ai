# User AI 0.6.18

User AI (UAI) connects an AI assistant to an assigned MediaWiki account. The wiki owns the tool catalogue, access policy, order approvals, execution state and results. The separate MCP adapter discovers and forwards the authenticated catalogue; it does not duplicate wiki business logic.

[MediaWiki extension](https://www.mediawiki.org/wiki/Extension:User_AI) · [Releases](https://github.com/Klaus-Feldmann/User-Ai/releases) · [Deutsch](README.de.md)

## Components and requirements

- **UserAI 0.6.18**: MediaWiki 1.47+, OAuth extension, MySQL/MariaDB. SWS, WikiBaseBridge, Class, ParserProbe and RefreshPageLinks are optional. The UAI installer SQL is not qualified for a fresh SQLite or PostgreSQL installation.
- **MCP adapter 0.5.2**: Node.js 22+, npm. The supplied macOS installer uses Python 3.8+ and a Codex stdio connector. The two components have independent version numbers.
- [Tool overview](UserAI/TOOLS.md), [native catalogue](UserAI/catalog/v1.json), [assistant help](UserAI/help/overview.md).

Authenticated readers can inspect wiki pages, search, categories and available structured data. Assigned editors in `uai-editor` can prepare wiki orders including revision-bound page changes and supported SWS schema operations. An authorized approval in the wiki is required for actual writes. Tools depend on the installed extensions and account permissions. SWS entity writes through the newer order engine are not part of this release.

## Approved content and maintenance orders

- Content orders: up to 500 distinct pages; maintenance orders: up to 5,000 distinct pages, with an optional lower bound specified by the supervisor. They are separate plans and cannot be mixed. Execution uses packages of up to 100 operations after the concrete revision-bound plan has been approved.
- `refresh-page-links` updates derived link data without editing page content. With optional RefreshPageLinks 0.4.0 or later, `order-submit-rpl` selects the current page, subpages, direct category members or direct Class members server-side. Oversized selections require explicit partial-selection consent; a partial plan omits the root. A complete plan requests the root last only after all preceding operations are confirmed.
- Isolated page failures are recorded without automatically retrying consumed positions. Systemic errors or uncertain claims stop execution. Native completion and later-observed link updates are distinct; neither certifies every downstream extension job.
- A stopped order may be permanently ended; eligible ended or report-confirmed orders and eligible historical records can be reversibly archived. Results, history and original participants remain intact, including records without historic creation dates.
- Native authorization remains required. For RPL grant the intended editor group `refreshpagelinks` and applicable native rights; allow the OAuth `editpage` grant for intended write/maintenance operations. No automatic right expansion.

The diagnostic `sws-get-upgrade-status` helps editors prepare and verify SWS/WBB migrations. It reads versions, relevant tables and queues, and obsolete schema options. It does not execute maintenance commands.

## New since 0.6.6

- **Connection and error handling:** a normal pending approval is not an error. The request and post-approval claim each have a separate 600-second window. The adapter persists genuine failures, requests a user response and requires a verified connection before resuming; no automatic replay or substitute wiki access.
- **Maintenance:** optional RPL 0.6.0+ aggregate-plan continuation and read-only state/permission diagnostics; with RPL 0.6.3+ family and recursive reverse-dependency selection. Source-last and revision-bound approval safeguards remain.
- **Native diagnostics:** all readable revision slots (including retired roles); ParserProbe expected/suppressed/final categories, actual link-update parser and configuration (PP 0.3.0+); bounded raw/processed JsonConfig values, including the existing anonymous Commons allowlist; fresh parser resource profiles with native limits and top-function timings.
- **Edit verification:** native MediaWiki signature expansion is verified against the complete saved source; other mismatches remain unconfirmed.

The dynamic catalogue exposes only installed compatible tools. Missing metrics are not inferred. UAI/MCP enforce their own access paths; independent client tools cannot be technically disabled by UAI.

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

For existing 0.6.x installations, replace the extension directory, rebuild localization and restart persistent PHP/job processes. Update the installed adapter to 0.5.2 using the bundled server/update.sh while the AI client is stopped, then restart and reconnect. No additional UAI schema migration or new mandatory configuration keys since 0.6.6. See the [upgrade guide](UPDATE.md) for exact steps, optional RPL permissions and older versions.

## Verification and limitations

Typical workflow: connect as an assigned account; inspect the installed tool list; for a small test order approve the draft and concrete plan in the wiki, then check the saved revision and confirm the completion report.

The release is based on the UAI installation used at AufEinWort (MediaWiki 1.47/MariaDB). The actual public 0.3.4-beta SQL/data path to 0.6.0, repeated upgrade and first installation were tested on disposable MariaDB 13.1.2 with native MediaWiki installer/updater. The older extension's pre-release MediaWiki version constraint required a test-only manifest correction for MediaWiki 1.47.0; its old PHP and SQL code remained unchanged. Installer tests used synthetic connection settings and actual npm installation/stdio initialization; no live account or credentials were transferred. See [release notes](RELEASE-NOTES.md). On 28 December 2026 AufEinWort used UAI 0.6.6 with WBB 1.0.0, SWS 1.0.5, Class 0.3.0, ParserProbe 0.1.0-beta and RPL 0.5.0. Selected actual maintenance orders, archive controls and read tools were exercised. The 0.6.18/0.5.2 pair was exercised on AufEinWort, including a new approved connection after restart and native parser profiles on real pages. Isolated tests cover the added readers and approval/stop logic; full end-to-end migration/adapter qualification was not repeated for every patch.

## License

Softwaredesign: Klaus Feldmann / AufEinWort. Programming: ChatGPT / Sophos. The extension and adapter are [GPL-2.0-or-later](LICENSE). The adapted help material retains its MIT notice. Earlier release instructions and the SAI migration file remain for historical reference; they are not current installation instructions.
