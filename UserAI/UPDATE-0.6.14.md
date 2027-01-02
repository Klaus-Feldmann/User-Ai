# UserAI 0.6.14 – Verbindlicher Stopp

Install with UAI-MCP-Server 0.5.1. Replace the extension as usual and update the
existing MCP installation using the bundled update.sh, then restart long-running
PHP/job processes and the AI app. No new SQL schema or LocalSettings entries.

- Context: mandatory `failurePolicy`, independent of profiles and external-research settings.
- Errors: `uaiStop`, distinct unavailable-tool/authorization/connection codes;
  all native API errors retain public diagnostics, including category requests.
- Category names containing a recognized project namespace prefix are accepted
  both with and without the outer category namespace.
- Technical order failures expose stop metadata; existing safe order checkpoints,
  ordinary local outcomes and acknowledged queued refreshes remain unchanged.
- Adapter: persistent stop before automatic user dialog, central gate, no
  automatic retry, explicit user reply and verified reconnection with fresh
  catalog before further work. The previous call is never replayed.
- Cancel or decline leaves the stop in force. The user may explicitly end the
  affected task. A client without input-dialog support remains blocked and
  gets structured stop information; use a dialog-capable client to recover.

Existing wiki profiles are not overwritten. The mandatory policy takes
precedence over obsolete profile wording. No alternative wiki access or
external-source substitution is permitted when UAI fails. A separate expressly
authorized research task remains subject to existing research configuration.
