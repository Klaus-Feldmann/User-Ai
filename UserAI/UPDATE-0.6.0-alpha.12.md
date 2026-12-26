# Update 0.6.0-alpha.12

- Separate access to the configured wiki from research in public external sources.
- Add the boolean configuration `$wgUserAIAllowExternalResearch` (default: true).
  Setting it to false in LocalSettings.php instructs the assistant not to perform
  external Internet research for UAI wiki work. The authenticated context includes
  `externalResearchAllowed` and matching human-readable `accessPolicy`.
- Update bundled profile and help to remove the obsolete per-source approval
  requirement and describe the current order workflow. Existing user profiles are
  not changed by installing the update.
- The setting is a site-wide assistant policy, not technical client-tool or network
  control. UAI does not add external HTTP requests, web search, new rights or tools.
  Existing wiki access and approval rules remain unchanged.

## Upgrade

Replace the UserAI extension directory. No database update or MCP server
upgrade is required for the existing accessPolicy text contract. Reconnect or
reload the authenticated context after installation. Review owner-edited profiles
for obsolete external-source approval wording.

Default (no LocalSettings change):
```php
$wgUserAIAllowExternalResearch = true;
```

To disallow external Internet research for compliant assistants:
```php
$wgUserAIAllowExternalResearch = false;
```

The setting cannot technically prevent independent Internet access by a
client. Use that client's own tool/network controls if enforcement is needed.

## Verification

The native Action API context and help/profile-template calls were tested
on an isolated MediaWiki 1.47 installation with both the default setting and
explicitly disabled research (11 assertions per mode). All 22 assertions
passed, including the unchanged exclusive wiki access rule, alternate access
approval, and matching structured/text research policies. The existing
catalog tests passed and the catalog is unchanged. No production installation
or live client-side enforcement test has yet been performed.
