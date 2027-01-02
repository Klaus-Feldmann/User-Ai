# UserAI 0.6.7 — RPL overall plans

With RPL 0.6.0, `order-submit-rpl` supports dependency selection, further levels, additional sources and namespace/category filters. Omit `scope` when completing an existing requester-owned waiting browser plan; no handoff UI or new plan selection. The two usual approvals apply. At most 5,000 per maintenance order; explicit partial consent when exceeded. After a confirmed partial UAI order, use `continuationOrderId` with the original scope. Permanent ending reconciles durable outcomes and releases the reservation without replay. A reserved section resumes only under its original accounts; permanent ending releases it first. No additional UAI database migration or MCP adapter update; RPL migration is required. Add both RPL rights to `uai-editor` after any group reset:

```php
$wgGroupPermissions['uai-editor']['refreshpagelinks'] = true;
$wgGroupPermissions['uai-editor']['refreshpagelinks-batch'] = true;
```
