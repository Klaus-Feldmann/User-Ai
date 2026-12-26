# UserAI 0.6.0-alpha.14 — SWS upgrade inspection

Adds the read-only, editor-only tool `sws-get-upgrade-status` when SemanticWikiSchema is loaded. It works before and after the migration from the publicly released SWS 1.0.0 (SchemaBaseBridge and UnlinkedWikibase) to SWS 1.0.4 with independent WikiBaseBridge. It neither changes the wiki nor executes the upgrade.

## Updating UserAI

From alpha.13, replace the UserAI extension directory with this release and reconnect the AI client so its authenticated tool catalogue is reloaded. No additional database schema changes, LocalSettings changes, profile changes or MCP server update are required by alpha.14. For a first installation or an earlier UAI release, follow the corresponding installation/upgrade documentation. The existing UAI SQL installation scripts target MySQL/MariaDB; a fresh SQLite installation is not validated.

## Using the inspection

Invoke the tool before and after the SWS upgrade. The assistant must be an authenticated, assigned UAI editor. The tool reports:

- Loaded versions of SWS, WikiBaseBridge, the old bridge and relevant integrations.
- Presence of the four fixed old/new bridge tables, including conflicting pairs. Presence alone does not establish that a database migration completed or preserved data.
- Presence of old UnlinkedWikibase page metadata and whether its legacy cache selector and supported source are configured. This is not a cache-content inspection or a count of recoverable entities.
- Observed counts of queued, claimed, delayed and abandoned jobs for relevant registered types. An unregistered type is not evidence that its old jobs are absent. Counts may be cached; zero does not establish that the job runners are stopped.
- Current authorized nonredirect schema revisions containing obsolete `fieldNotes.annotate` options (including explicitly false and invalid values), with title, revision and flag counts. The tool returns no schema text or field data.

For a complete schema scan, start with an empty argument object or `{"limit":25}`. Continue with the returned `schemaScan.nextAfterPageId` as `afterPageId` until it is null. Each batch is limited to 50 schemas. `batchComplete:false` means some content could not be inspected; it is not a clean result. Concurrent edits can change the evidence between batches. Restricted schemas are not identified to the caller.

## Administrator checks

The serverChecks flags remain false because the tool cannot verify backups, actual Composer installation, LocalSettings file content, worker shutdown, or migration execution. It does not expose a server shell, arbitrary SQL, cache contents or configuration secrets. The assistant should use the official SWS upgrade instructions and guide the administrator, not substitute a normal wiki editing order for the maintenance scripts.

For SWS 1.0.0, preserve the old UnlinkedWikibase cache and its selector before any upgrade or cache clearing, including installation of an AI assistant that requires a MediaWiki database update. UAI is optional; do not make a new UAI installation a prerequisite to preserving the old data. Existing UAI alpha.13 installations can use the alpha.14 code-only update. Do not remove independent integrations merely because they appear in the report.

Verified in isolated MediaWiki 1.47 with the exact publicly distributed SWS 1.0.0 and with upgraded SWS 1.0.4/WikiBaseBridge 1.0.0-alpha.3: native UAI API, version and table evidence, old schema flag detection, registered job types, invalid bounds rejection, editor-only catalogue and invocation, and restricted schema visibility. The upgrade fixture used SQLite; the pre-existing UAI installer SQL is unchanged, and the read-only API was tested without creating the unrelated UAI order tables on SQLite.
