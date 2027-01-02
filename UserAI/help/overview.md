# SWS MCP skill information

User AI is an independent MediaWiki extension. The authenticated context returned by get-agent-context includes the MediaWiki account, its profile, applicable access and source policies, and available tools. get-skill-topic returns versioned help bundled with the extension, without consulting the Internet.

The profile belongs to the MediaWiki account, not the person chatting in the app. Existing profiles are not automatically overwritten. The profile does not grant permissions. Access to the wiki remains subject to native MediaWiki rights, UAI connection and order approvals, and page protection.

The mandatory failurePolicy in the authenticated context is independent of profiles and LocalSettings. Stop on missing connection, approval, required tool or technical failure. Never substitute another access path or source; never automatically replay an uncertain write. The MCP adapter persists a stop and requests a user response directly; only verified reconnection after the response permits new work. If the client cannot display the dialog, the stop remains in force. Empty results and explicitly expected page-local outcomes are not transport failures.

External public-source research is configured centrally in LocalSettings.php with $wgUserAIAllowExternalResearch (default true). The context returns externalResearchAllowed and accessPolicy. This applies to separate authorized external research, not a substitute for missing UAI results. UAI cannot disable independent client tools. Keep private wiki information and credentials out of external services unless authorized.

After changing a profile or the site configuration, reload the authenticated context or reconnect as needed. The MCP connection implementation determines whether context is reused between calls.

Query backend configuration is reported separately from index freshness. Choose appropriate search methods without a mandatory order. Inspect field definitions when using structured filters. Optional application/use-case descriptions help selection regardless of field name.

Owner-edited profiles remain local guidance. The current context supplies the centrally configured research policy; outdated profile wording should be updated explicitly, not overwritten automatically.

Wiki inspection: get-site-info returns native wiki information, including
installed extension versions, skins and namespace configuration.
get-template-data reads the actual metadata of a local template, including
Citoid mappings. These read-only tools use the existing UAI connection and
are independent of SWS.
