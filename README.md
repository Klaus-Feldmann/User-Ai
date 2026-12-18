# User AI

User AI connects an AI assistant to a MediaWiki account. A supervisor can approve connections and proposed work and follow its progress in the wiki. The optional SemanticWikiSchema integration lets the assistant read and edit entity data using the connected account's permissions.

This release includes the **UserAI MediaWiki extension 0.4.5** (unchanged) and the **UAI-MCP-Server 0.4.12**. The server update is independent of the installed extension version; this combination is tested with MediaWiki 1.47.0. SWS and Class are optional.

## Search and saved tables

With SemanticWikiSchema (SWS) available, User AI can combine MediaWiki search with published entity data. It reads the relevant schema, uses its fields to assess each result, and checks a page's actual wiki categories to discover related pages. MediaWiki results can include a short excerpt. The same search process applies across schemas and namespaces.

**Example:** Ask the assistant “Which templates can I use for notice boxes?” It can identify a general-purpose notice template, find related templates from wiki categories, and use the schema's short descriptions to distinguish templates that display a notice from templates that only format one. If the choice depends on where the notice will appear, the assistant can ask a follow-up question.

When a native SWS SPARQL projection is available, `sws-query-entities` can use `strategy: "graph"` to find candidates in stored text fields and entity descriptions. It verifies candidates against the published entities. Use `strategy: "scan"` and follow the continuation cursor for requests that require a complete list or a confirmed absence of matches. The default scan supports existing field filters and checks up to 25 entities per call. Filters and field selection accept stable field keys and unambiguous localized field labels. With SWS 0.9.0, UAI can read a schema’s optional table page and query it with the saved filters.

## New in MCP Server 0.4.12

Optional Class read APIs, exact direct category/member counts separate from stored MediaWiki counters, read-only page properties, SWS node-field selection with eligibility validation, and rate-limit handling. See [release notes](RELEASE-NOTES-0.4.12.md) and [server update guide](server/UPDATE-0.4.12.md).

## Installation

Download the installer from [GitHub Releases](https://github.com/Klaus-Feldmann/User-Ai/releases) and extract it, or use a checkout of this repository.

1. Place the [MediaWiki extension](UserAI/) in `extensions/UserAI`. It requires MediaWiki 1.47.0 or later and the OAuth extension. Configure it using [LocalSettings.example.php](UserAI/LocalSettings.example.php) and run MediaWiki's updater to create the database tables.
2. Set up a MediaWiki OAuth client for the assistant account as described in the [server guide](server/README.md#browser-anmeldung).
3. On macOS, with Node.js 22 or later, npm and Python 3.8 or later installed, run the following command to install the local server and configure the Codex stdio connector.

   ```sh
   ./install.command --target "$HOME/Applications/UserAI" --connector userai
   ```

The installer supports `--previous` to import private configuration and order records from an earlier SAI installation. For an existing installation, replace the extension directory with the one in this release. Then run [server/update.sh](server/update.sh) with the existing local `server` directory as its argument and restart the app. If upgrading from a version older than extension 0.4.5, run the MediaWiki updater after replacing the extension. The server-only update from 0.4.5 or later does not require a wiki update. See [the update guide](UPDATE.md) for the current upgrade steps.

## Connection approval lifetime

Newly activated UAI connections last two hours by default. To set a different
lifetime in whole hours, add this line to `LocalSettings.php`:

```php
$wgUserAIConnectionLifetimeHours = 3;
```

Use a positive integer. An invalid value falls back to two hours. Existing
connections retain their recorded expiration. The pending connection request,
order and field approvals, and OAuth token keep their separate lifetimes.

## License

The extension and server are distributed under [GPL-2.0-or-later](LICENSE). The adapted catalog and help material retain their [MIT notices](UserAI/help/LICENSE-MIT). The npm packages include their dependency licenses.
