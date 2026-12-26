# UserAI generic MCP adapter 0.5.0

Starts via node src/start.mjs using the existing OAuth and UAI endpoint
configuration. Requires Node >=22 and @modelcontextprotocol/server 2.4.0.
Run npm ci if dependencies are not already present.

Only transport bootstrap uai-connect and generic forwarding uai-call are
defined locally. On approved connection the adapter obtains all Wiki tools
from UserAI and registers their descriptions and schemas dynamically.
No local order records, Wiki mutation algorithm or SWS/Class tool definitions.
UAI_ALLOW_PAGE_WRITES=1 exposes the catalog's order actions; the wiki enforces
the actual approval and authority. The adapter is paired with the UserAI 0.6.0 extension; the protocol is unchanged from the tested alpha.1 adapter.

## OAuth and manual setup

Register a MediaWiki OAuth 2.0 client using the authorization-code flow and callback `http://127.0.0.1:47832/oauth/callback`. Leave owner-only binding disabled when the assistant is a separate wiki user. Use a public PKCE client if supported; otherwise enter a confidential client secret privately. Give the assistant account only the needed MediaWiki grant(s) and rights; for approved page changes the editpage grant must be available. The supervisor must approve UAI connections separately in the wiki.

The [main installer](../README.md) stores local settings in private/connection.json (mode 0600) and launches the adapter via launch.mjs. A manual stdio client may instead launch node src/start.mjs with the following environment values set privately:

- UAI_ACTION_URL and UAI_REST_URL: fixed HTTPS endpoints on the same wiki origin, e.g. /w/api.php and /w/rest.php.
- UAI_CLIENT_ID, optional UAI_CLIENT_SECRET and UAI_EXPECTED_ACTOR_ID (numeric assistant account ID).
- UAI_OAUTH_DIR: private local directory for the new OAuth token.
- UAI_ALLOW_PAGE_WRITES=1 only if approved order tools should be exposed. Default: read-only.

Run `node src/start.mjs --login` with that configuration for explicit macOS browser authentication if necessary. Otherwise use the client's uai-connect tool; confirm the correct account in the browser and the connection in the wiki. Tokens are local private files, not wiki content. An old `UAI_ALLOW_WRITES` or `UAI_CREATE_PROFILE` flag is rejected; it does not enable writes or grant elevated rights. The generic adapter itself does not store orders or run maintenance scripts.
