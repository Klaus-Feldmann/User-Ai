# UserAI 0.6.8 — multi-content revision inspection

The existing read-only `get-revision` tool now accepts two optional boolean arguments.
The original default response remains unchanged.

```json
{"revisionId":156706,"includeSlots":true,"metadataOnly":false}
```

With `includeSlots`, all slot roles known to MediaWiki are inspected, including content
left behind by disabled extensions. Slot metadata includes model, size, whether the role is
currently registered, and the origin revision ID for readable slot content. No rendering
or parsing is requested. When `metadataOnly` is true, source is omitted.
Otherwise the aggregate serialized source budget is 500,000 UTF-8 bytes.
A large slot is omitted rather than truncated, leaving room for smaller slots.
Each slot has `contentStatus`: `ok`, `not-requested`, `hidden`, `unavailable`, or
`too-large`. Unavailable content is not interpreted as empty. Native page access and
revision visibility are checked; inaccessible source and its origin are not disclosed.
No slot changes, writes, or SQL access are exposed.

Tests: isolated MediaWiki 1.47/MariaDB, inherited slot from a now undefined role,
default main-only response, metadata-only read, validation, hidden revision source,
size budget, and unchanged revision.

No database migration, RPL update, or MCP adapter update is needed. Replace UserAI,
run `php maintenance/run.php rebuildLocalisationCache --force`, and reconnect the client
to reload the catalog. Production verification remains outstanding.
