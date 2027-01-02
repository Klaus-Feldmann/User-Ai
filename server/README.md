# UserAI generic MCP adapter 0.5.2

Starts via node src/start.mjs using the existing OAuth and UAI endpoint
configuration. Requires Node >=22 and @modelcontextprotocol/server 2.4.0.
Run npm ci if dependencies are not already present.

Only transport bootstrap uai-connect and generic forwarding uai-call are
defined locally. On approved connection the adapter obtains all Wiki tools
from UserAI and registers their descriptions and schemas dynamically.
No local order records, Wiki mutation algorithm or SWS/Class tool definitions.
UAI_ALLOW_PAGE_WRITES=1 exposes the catalog's order actions; the wiki enforces
the actual approval and authority. The adapter is paired with the UserAI 0.6.17 or 0.6.18 extension. Use 0.6.18 for this release.

## OAuth and manual setup

Register a MediaWiki OAuth 2.0 client using the authorization-code flow and callback `http://127.0.0.1:47832/oauth/callback`. Leave owner-only binding disabled when the assistant is a separate wiki user. Use a public PKCE client if supported; otherwise enter a confidential client secret privately. Give the assistant account only the needed MediaWiki grant(s) and rights; for approved page changes the editpage grant must be available. The supervisor must approve UAI connections separately in the wiki.

The [main installer](../README.md) stores local settings in private/connection.json (mode 0600) and launches the adapter via launch.mjs. A manual stdio client may instead launch node src/start.mjs with the following environment values set privately:

- UAI_ACTION_URL and UAI_REST_URL: fixed HTTPS endpoints on the same wiki origin, e.g. /w/api.php and /w/rest.php.
- UAI_CLIENT_ID, optional UAI_CLIENT_SECRET and UAI_EXPECTED_ACTOR_ID (numeric assistant account ID).
- UAI_OAUTH_DIR: private local directory for the new OAuth token.
- UAI_ALLOW_PAGE_WRITES=1 only if approved order tools should be exposed. Default: read-only.

Run `node src/start.mjs --login` with that configuration for explicit macOS browser authentication if necessary. Otherwise use the client's uai-connect tool; confirm the correct account in the browser and the connection in the wiki. Tokens are local private files, not wiki content. An old `UAI_ALLOW_WRITES` or `UAI_CREATE_PROFILE` flag is rejected; it does not enable writes or grant elevated rights. The generic adapter itself does not store orders or run maintenance scripts.

## Connection approval and mandatory stop

A normal pending wiki approval returns `status: pending`, the same approval URL,
code and expiry, with `workAllowed: false`. No separate error/confirmation modal
is created and no content access is enabled. Show the link once and wait for
the actual wiki approval; check the same request with `uai-connect` after user
confirmation or at intervals of at least 20 seconds. A pending request is
persisted across adapter restarts; even `fresh: true` cannot replace it while
it is outstanding. An expired or closed request is reported separately; a
new connection request requires recovery from the actual stop. Approval by the
owner and authenticated proof verification remain mandatory.


Every content request passes a common gate. On actual connection, approval, required
tool or technical failure, the adapter writes a private stop record beside
the OAuth token (suffix .stop; mode 0600, atomic replacement and local
process coordination), then uses MCP input_required / elicitation to request
a real user response. If the client cannot display it, structured error
output still reports the stopped state. Cancellation and restart do not
clear the record. After acknowledging resolution (or explicitly abandoning
the affected task), invoke uai-connect to verify the current connection and
reload the catalog. No failed request is automatically repeated. If the
required tool is still absent, recovery is denied unless the user explicitly
abandoned the affected task. Existing server-side order approval and checkpoint
rules remain in effect. The adapter cannot disable other independent clients.

No new configuration setting or dependency. User dialogues currently use
German text; machine-readable reason codes remain language-neutral.
