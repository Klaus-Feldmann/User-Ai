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
