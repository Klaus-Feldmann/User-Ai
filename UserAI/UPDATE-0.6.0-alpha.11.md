# Update 0.6.0-alpha.11

- Fix `search-page` title mode: `NativeTools::api()` converts native API errors into `NativeApiFailure`, so the prior catch for `ApiUsageException` never reached its fallback.
- The native MediaWiki error observed on AufEinWort is `search-title-disabled` (`"title" search is disabled.`). Only this error triggers the replacement query, and only when CirrusSearch is the effective backend. For other search engines, native title search remains unchanged; if it is unsupported and no compatible alternative is known, the original diagnostic is returned.
- Use `srwhat=text` with a quoted, escaped `intitle:` expression for CirrusSearch. Full-text mode, namespaces, limits and snippets remain unchanged. Other native failures and warnings are not hidden by the fallback.
- Title-mode continuation cursors preserve the chosen strategy. A fallback continuation never retries the disabled native title mode or silently switches backends. Legacy native title cursors continue in native mode. Start a new search if the effective backend changes.
- `search-page` is included in the existing native diagnostic allowlist.

## Upgrade

Replace the UserAI extension directory. No change to LocalSettings.php, database schema, MCP server or tool catalog is required. No index rebuild is required for this fix.

## Verification

The production native API rejected `srwhat=title` with `search-title-disabled`, and the same production wiki returned correct results for `intitle:"Carnap"` and `intitle:"Lua/Skriptfehler"` via existing UAI text search. MediaWiki and CirrusSearch REL1_47 source confirms the error arises because the inherited title-only search returns `null`. All PHP source files passed syntax checks under PHP 8.3.36. The 19 standalone fallback assertions, five NativeTools dispatch assertions using a simulated native API, and the existing catalog tests passed under PHP 8.3.36. Verify the integrated title mode against the installed 1.47/CirrusSearch wiki after upgrading.
