# UserAI 0.6.17 – Connection approval and signature readback

- Connection requests remain valid for 600 seconds instead of 120. Owner approval starts a separate 600-second claim window. Active connection lifetime, actor/owner/OAuth proof checks and rights are unchanged.
- Pending claim responses include their expiry. Paired MCP 0.5.2 distinguishes normal waiting from actual failure; no duplicate error dialogue while the same approval is pending.
- For a successful wikitext edit with a signature and matching native revision/model, reproduce MediaWiki's exact pre-save transformation with the authenticated user, page and revision timestamp. Confirm only if the resulting full source matches readback. Record `nativePreSaveTransform: signature`. All other mismatches remain unconfirmed; dynamic substitutions or timestamp differences that cannot be reproduced also remain unconfirmed.
- No database or LocalSettings change. Replace UserAI and MCP adapter together and restart the MCP client. The normal approval protocol remains required.
