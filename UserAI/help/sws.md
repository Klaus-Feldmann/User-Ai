# SWS capabilities and terminology

SWS entities (historically called subjects in API/tool names) have persistent IDs, schema membership, typed field values and a wiki page. Discover schema names with sws-list-schemas, then fields, labels and select option IDs with sws-get-schema. Never assume a field key, schema ID, namespace number or option ID from another wiki. Field keys and their displayed names differ.

sws-search-subjects searches entity labels/IDs; it does not search purpose or description fields. sws-query-entities filters actual stored fields within a selected schema. sws-get-subject and sws-get-page-subjects inspect selected entities. sws-get-data-view is a read model with own/external/effective values; it is not a replacement-write payload.

Installed extensions and visible tools do not prove backend availability or token permissions. The context reports detected extensions, version evidence and backend configuration. Connectivity, token permissions and data freshness remain unverified until appropriate evidence exists. Neo4j is optional: local schema/entity reads do not require it. Cypher requires a configured graph and sws-query permission; WikiBaseBridge is an optional independent source-data provider. A schema catalogue can exist without entities for a requested namespace or purpose.

No SWS schema or property changes are required by this patch. Renaming fields or changing schemas can schedule extensive MediaWiki jobs. Such changes are separate work requiring user authorization.

sws-get-query-capabilities checks configured graph backends. sws-sparql-query wraps the existing SWS SPARQL endpoint if a store is configured. Cypher and SPARQL are not required for stored schema/entity reads.

Application/use-case descriptions are optional selection evidence. Field names, keys and existence are user-defined; no reserved field named Anwendung or special search checkbox is required.

Own entity-level descriptions from the identity header are also selection evidence; they need not be schema attributes. SWS exposes them as localized descriptions metadata. Use indexed text to find candidates when supported, then read their descriptions through sws-get-subject or sws-get-page-subjects. The stored-field fallback only filters schema statements and does not pretend identity descriptions are statement keys.

With SWS 0.8.0-beta14, `#sws-set` assigns a classification to the wiki page that contains or
transcludes the call. The default output is empty. Add `|show` for typed display with a link, or
`|show|nolink` for display without a link. `#sws-value` reads an entity field.

Use `sws-read-classifications` to list classification names, their datatypes and page counts. Add a
name to list values or a name and exact raw value to list matching pages. Supply a title or page ID
to see the assignments of a single page. For a table already saved in a wiki page, use
`sws-read-table` and the saved table definitions.

On a page edit, `swsSetCheck.pairs` checks the classification index separately from the saved source.
Each pair has a name and raw value. Set `present` to false to check removal of a specific pair.
For a template, set `title` to a transcluding page. An unconfirmed index may still be processing
or may have no revision marker after the removal of its last assignment.

## Schema writes (UAI 0.5.0-alpha.7)

Use the approved order engine (order-submit, order-run or order-run-package) for schema creation and updates. Read the actual complete JSON source with get-pages; the schema presentation response is not a replacement source. Set contentModel to SWSSchema and preserve all unaffected JSON keys. An existing schema requires the exact base revision. A new schema requires its explicit prospective S-ID title and matching formatVersion/id/identity metadata. SWS reserves its ID only after concrete approval; any mismatch prevents page creation. Verify both the new revision and sws-get-schema. Entity writes remain unsupported by the new order engine.

## SWS/WikiBaseBridge upgrades (UAI 0.6.0-alpha.14)

Use `sws-get-upgrade-status` as an assigned UAI editor before and after an upgrade. It provides fixed, read-only observations, including versions, legacy/new bridge tables, legacy metadata, registered job queue counts and obsolete fieldNotes.annotate options in current authorized schema revisions. Follow schemaScan.nextAfterPageId until null. A batch that is not complete cannot establish a clean schema inventory. An unregistered queue or zero queue count does not prove that old jobs are gone. Table existence does not establish data preservation.

Guide the administrator using the published, version-specific SWS upgrade instructions. The tool cannot verify backups, Composer installation, configuration files, stopped PHP/job workers, cache contents or whether a maintenance command ran. For migration from SWS 1.0.0, preserve the old UnlinkedWikibase cache and its selector before any upgrade or cache clearing. UAI is optional; if it is not installed yet, do not require installation before safeguarding that cache. No upgrade commands or schema edits are authorized by this read-only operation.
