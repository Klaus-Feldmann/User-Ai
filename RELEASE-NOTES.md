# User AI 0.6.6 — cumulative regular release

Consolidates the tested 0.6.1–0.6.6 extension changes without changing the generic MCP adapter 0.5.0.

- Separate content (500 pages) and maintenance (5,000 pages) orders; revision-bound approval, up to 100 operations per package, optional lower selection limit and explicit oversized-selection consent.
- Native nonrecursive link refresh and optional RPL scope planning/execution, without content edits. Full selection requests the root last after confirmed members.
- Page-local failures retained with native diagnostics; system-wide errors and uncertain operations stop execution. Later primary timestamp evidence is distinct from confirmed completion. No automatic replay.
- Permanently end stopped orders, archive/restore eligible closed or confirmed orders and historical orders with a draft even when creation date is unknown. Original parties, plans, reviews and results remain intact.
- No new UAI SQL schema or adapter changes since 0.6.0. See the [upgrade guide](UPDATE.md). Optional RPL 0.5.0 has its own schema upgrade.
- Isolated MediaWiki 1.47/MariaDB regressions cover order packages, native refresh, scope planning, review controls and archive/restore. AufEinWort production testing included a 2,000-entry maintenance request, archive controls and subsequent confirmed documentation edits; outcomes are recorded as confirmed, pending or exceptional rather than presumed successful. This is selected operational evidence, not proof that every downstream job or every deployment is correct. Existing limits of 0.6.0 remain.

# User AI 0.6.0 — regular release

- Server-owned dynamic catalogue and wiki-side order engine, authorized by MediaWiki account and UAI approval.
- Consolidated group `uai-editor`, global order numbering, event log, and resumable approved workflows.
- Optional SWS, WikiBaseBridge, Class and ParserProbe diagnostics. New SWS/WBB upgrade inspection reports version, tables, queue observations and obsolete schema flags without executing maintenance commands.
- Native search backend fallback, parser/JSON configuration/chart metadata diagnostics, central external-research policy.
- Independent generic MCP adapter **0.5.0**. Clean installer imports only explicitly chosen old connection settings, preserves old local files and defaults to read-only. Uses the existing wiki OAuth account with new authorization.
- Migration and first installation tested on isolated MediaWiki 1.47/MariaDB 13.1.2. Direct previous public 0.3.4-beta migration preserves confirmed reviews and progress, remaps colliding order numbers and is repeatable. Historical version constraint fixed in the old test fixture only, not its PHP or SQL.
- Local adapter install and migration tested with synthetic configuration and real npm/stdio. A new live browser OAuth session was not required for these fixture tests. Earlier alpha.14 has been verified on AufEinWort.
- Known limits: no fresh SQLite/PostgreSQL installer qualification, no automatic re-execution or import of old local plans, no general SWS entity writes through the new order engine, no operating-system maintenance execution.

Read [installation](README.md) and [upgrade](UPDATE.md) before deployment.

The migrated legacy reports are also visible as confirmed historical entries in the new central logbook. On the fresh MariaDB installation, the disposable order-engine regression passed: unique numbering across accounts, confirmed edits, stop/takeover, new approval before continuation, preservation of the already confirmed revision, and correct action actors in the log. This fixture injects test identities and does not claim a new real OAuth login.
