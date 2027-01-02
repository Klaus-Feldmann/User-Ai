# User AI 0.6.12 — Final parser categories and link update diagnostics

`pprobe-get-page-tests` now returns `purpose`, `finalCategoryNames`
(canonical DB keys, first 100), `finalCategoryCount`, `finalCategoriesComplete`,
`storedStateMatchesRevision` and `pageLinksUpdated` (primary database
timestamp only when current page identity/revision still matches).
Default purpose is `canonical`; `purpose=links-update` chooses the same
configured parser options as the native link update path. It reads a fresh
saved-revision parse, not a queued job or a database-write execution.
Compare final categories to get-page-facts; a difference demonstrates a
difference between fresh output and stored assignment, not its specific cause.

No new tool name, write permission, SQL migration or MCP adapter update.
Replace extension, reconnect for current catalog. Works with prior PP versions.
Tests: existing UAI fixture including saved revision, missing page and arbitrary
input rejection, plus canonical and link-update parser choices with explicit
legacy/Parsoid settings, final category list and timestamp evidence.
