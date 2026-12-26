# Update 0.6.0-alpha.10

- Added `get-page-chart-data`, a read-only tool available when Chart is installed, also to authenticated readers without editor rights.
- Reads the current saved readable revision through the native MediaWiki parse API and extracts the native browser payload from `wiki-chart` elements in page order. Supports current `data-mw-chart` and prior `data-chart` formats according to Chart's bootstrap logic. Returns the parsed JSON (including version, specification, axes and series), payload byte count and SHA-256. No full HTML, SVG or arbitrary script execution.
- Optional zero-based `offset` and `limit` (default 6, max 20); `nextOffset` indicates remaining charts. `complete` means the whole page was returned with valid payloads, not that displayed data are correct. Payloads that cannot be read or exceed size bounds receive an explicit status; no series is truncated. Total response JSON for chart entries is limited to 200 kB; single attributes to 180 kB; parser HTML to 8 MB.
- The result is a snapshot of native parser output, which may depend on cached transclusions. It does not execute the interactive browser renderer or validate source data. A failed chart can have no payload; use `get-page-parser-errors` to investigate. Definition titles are only available if present in the native payload; they are not inferred from unrelated links.

## Upgrade

1. Replace the UserAI extension directory with this release.
2. Restart the ChatGPT app so that the dynamic MCP catalog is reloaded.
3. No new database migration, LocalSettings changes, permissions, or MCP server update are needed when upgrading from alpha.9.

## Verification

PHP syntax checks and standalone extraction tests passed: current and legacy formats, Unicode and null/zero values, unrelated markup exclusion, pagination, missing/invalid/oversized payloads, serialization failure and size limit. Catalog tests passed, including absence of Chart and reader access. Tested against a disposable MediaWiki 1.47 SQLite wiki using native Chart, JsonConfig and the authorized parse API, with a deterministic substitute for the external renderer: actual local data, two charts, pagination, readable missing and plain pages, missing-definition error, and rejection of arbitrary text input. The actual external renderer and production pages remain to be verified after installation.
