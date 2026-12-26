# UserAI 0.6.0 — regular release

Consolidates the tested 0.6.0-alpha.14 state without changing the execution engine or database schema. For alpha.14 replace the directory and reconnect; no additional database update or connector update is required. Existing older installations must follow their version-specific upgrade instructions, including required schema updates; fresh installations use MediaWiki's updater on a supported MySQL/MariaDB database.

Includes the read-only editor tool `sws-get-upgrade-status`, validated against the original public SWS 1.0.0, upgraded 1.0.4 and live AufEinWort (14 schemas, all readable, no obsolete flags, paginated 5+5+4). See [the alpha.14 diagnostic documentation](UPDATE-0.6.0-alpha.14.md) for functionality and limits. ParserProbe integration, native diagnostics, searching and the order-review workflow retain their established behavior. This package does not introduce new tool or MCP transport requirements.

UAI remains an optional helper and does not execute server maintenance commands. Preserve old cache data and backups before any upgrade. Fresh SQLite UAI installation is not supported by the existing MySQL-specific installer SQL; the read-only SWS tool was tested separately on isolated SQLite and live MariaDB.
