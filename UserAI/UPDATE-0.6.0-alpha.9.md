# Update 0.6.0-alpha.9

- Added `get-page-parser-errors` for saved, readable pages. It reports native warnings, registered tracking categories found in the parse, and visible error boxes. The boxes are not guaranteed to originate from an extension. No complete HTML is exposed. Results describe a specific revision and can be affected by cached transclusions; hidden errors may not appear. For Lua stack traces use the unchanged `get-page-script-errors`.
- Added `get-jsonconfig-status` when JsonConfig is installed. It reports effective Data namespace models and storage source without credentials or raw configuration, and optionally local page status and matching model. An explicit `probe: true` resolves a local data page or an anonymous public Wikimedia Commons data page through native JsonConfig; cached data may be used. Other remote endpoints are not probed. Failure to resolve is not sufficient to conclude that the remote page does not exist.
- An approved report has a separate editable plain-text completion note (up to 32,768 UTF-8 bytes). Saving it does not change the report, its confirmation or the original feedback. Concurrent edits are rejected, and successful changes record an order event. The current report's note is also returned by `order-status` for authorized readers.
- The database migration adds one nullable field to `uai_order_review`; existing reports and their feedback are unchanged.

## Upgrade
1. Replace the UserAI extension directory with this release.
2. Run `php maintenance/run.php update --quick` from the MediaWiki installation.
3. Restart the ChatGPT app so that the dynamic MCP tool catalog is reloaded. No MCP server code update or new permissions are required.

## Verification
Tested on a disposable MediaWiki 1.47 SQLite copy using the locally provided Chart and JsonConfig sources: actual missing-chart error and tracking categories, clean page, missing local definition, matched/unmatched models, native valid local definition, anonymous Commons remote configuration inspection (without fetching), URL argument rejection, database migration, long note storage, change auditing, concurrent edits and preservation of the confirmed report. Live Commons fetching and the browser note form have not yet been tested on the production wiki.
