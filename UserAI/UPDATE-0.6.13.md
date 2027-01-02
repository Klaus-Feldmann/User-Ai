# User AI 0.6.13 — Native JsonConfig data diagnostics

Existing read-only tool `get-jsonconfig-status` accepts optional
`includeData: true`, requiring an explicit Data title and `probe: true`.
Default calls remain status-only. When resolved and authorized it returns:

- `rawData`: parsed JSON before JsonConfig validation (not raw source text).
- `data`: native JsonConfig processed data, all languages (`_`), as used
  before Scribunto's Lua table conversion/reindexing by mw.ext.data.get.
- `dataRepresentation`, `dataLanguage`, `contentValid`, `dataBytes`,
  `dataStatus`: explicit representation and completeness information.

Both payloads are omitted if their combined JSON representation exceeds
200,000 bytes or cannot be encoded; no truncation. No arbitrary URLs,
remote credentials, or cache invalidation. Existing local authorization and
anonymous Wikimedia Commons allowlist remain in force. For locally stored
data the native cached source must match the current authorized revision
before either payload is emitted. A cache hit is not proof of upstream
freshness. JSON array ordering is preserved; Lua pairs() iteration order
is not established by this diagnostic.

No SQL migration, new tool name or MCP adapter update. Replace UserAI,
restart persistent PHP workers as applicable, and reconnect to refresh
the authenticated catalog.

Tested on MediaWiki 1.47 with native JsonConfig/Chart: existing status
diagnostics, local chart and tabular data, strings/numbers/booleans/nulls,
localized values, missing data, explicit probe, oversize refusal, stale local
cache refusal; synthetic native cached Commons payload and remote source
restrictions. Live Commons retrieval is to be verified on the target wiki.
