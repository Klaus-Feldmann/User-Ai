# UserAI 0.6.9 — read-only RPL plan status

New tool `rpl-get-plan-status` with one argument, the existing local source title:

```json
{"title":"Modul:Schaufenster"}
```

Reads the existing aggregate state from RPL 0.6.0 or later (tested with 0.6.1), including
total, section end, next cursor, in-flight position, stored result counts, remaining,
source deferral, previous unconfirmed results and eligibility for browser-plan continuation
via an ordinary UAI maintenance order. It does not reserve a plan, change it, or create
an order. A running plan snapshot may change during inspection. These counts do not
certify downstream job completion.

Requires `uai-editor`, normal RPL batch, purge, linkpurge and page read rights.
With an active verified connection, the plan owner is taken from the server-validated
requester/assistant assignment, not from a tool parameter. Without connection approval
and without an active connection, only the authenticated actor's own plan is visible.
`state: none` means no plan for that owner, not that no other account has a plan.
No arbitrary owner ID, result titles, or raw database query are accepted.

Continuation still requires the ordinary draft and maintenance approvals.
No RPL UI changes, one-click order creation, database migration or MCP adapter update.
Replace UserAI, rebuild localisation cache, reconnect the client to reload the tool
catalog.

Isolated MediaWiki 1.47/MariaDB test: verified owner vs unrelated user; rejected missing,
mismatched, closed and expired connection; no owner override; editor-only catalog; existing
105-page overall plan inspected after first 100, during UAI reservation, and after 5 further
operations. No status call mutated plan data. The verified owner connection in this
integration test was supplied by the isolated fixture, not a live external OAuth session.
Production OAuth verification remains outstanding.
