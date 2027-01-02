# User AI 0.6.11 — ParserProbe category observations

`pprobe-get-page-tests` now returns `categoryObservationVersion`: 1 for the
existing ParserProbe 0.1 runtime, 2 when the installed PP supplies the new
explicit-category observations. The existing read-only tool passes through
`expectedExplicitCategories`, `missingExpectedExplicitCategories`,
`alreadyPresentExpectedCategories` and `suppressedCategories` from version 2.
A category already present before a probe is not proof of triggering. The text
comparison status is independent of observed/missing categories.

No new tool name, permission, database change or MCP adapter update.
Replace the extension directory and reconnect to reload the catalog.
PP 0.2.0-beta is optional; the old PP still works.

Tests on a disposable MediaWiki 1.47.0 SQLite fixture: existing saved-revision,
missing page and arbitrary input rejection tests; explicit category diagnostics
through real transclusion of a representative Webarchiv category branch; normal
use continues to add the categories and unrelated membership is preserved in
legacy and Parsoid; old PP with the new UAI tool works.
Production verification remains pending.
