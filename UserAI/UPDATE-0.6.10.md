# UserAI 0.6.10 — RPL status diagnostics

The new read-only tool in 0.6.9 masked RPL runtime failures behind
`userai-unavailable`. This was observed on an active connection with an installed
tool catalog. The exact production cause has not yet been verified.

The status query now distinguishes provider availability, connection validity,
source readability, effective permissions, source-action permissions and known
provider rejection. Missing effective permissions are named; if MediaWiki's
session grant list excludes any of them, those exclusions are reported separately.
The API text and code survive the native MediaWiki error response. No raw
exception, stack trace, session token or other account's plan is exposed.
Unknown internal failures still use the existing generic error.

RPL 0.6.1 declares `refreshpagelinks` and `refreshpagelinks-batch` as group
rights, but does not define OAuth grant mappings for them. The diagnostic may
therefore identify an OAuth restriction even when the uai-editor group has
the rights. If that is confirmed, the site administrator can explicitly map
the missing rights to an already approved appropriate grant in LocalSettings.php.
For example, if the OAuth consumer has the editpage grant:

```php
$wgGrantPermissions['editpage']['refreshpagelinks'] = true;
$wgGrantPermissions['editpage']['refreshpagelinks-batch'] = true;
```

Only add rights confirmed missing and intended for the integration; normal group
permissions still apply. The actual session may also exclude native purge or
linkpurge. Do not change the grant configuration before diagnosis. No permission
is added or bypassed by UAI 0.6.10 itself.

No SQL migration, RPL change or MCP adapter update. Existing plans are untouched.
Replace UserAI, rebuildLocalisationCache --force, reconnect the client, repeat
the read-only query on the existing source page.

Tested in isolated MediaWiki 1.47/MariaDB: existing 105-page browser plan with
100 stored results, approved requester, unauthorized other account and invalid
connections, simulated missing RPL rights, actual MediaWiki API diagnostic
code/text, unchanged status snapshot, ordinary maintenance completion of five
remaining pages including root last, unchanged source revisions. OAuth grant
restriction and external transport still require live verification.
