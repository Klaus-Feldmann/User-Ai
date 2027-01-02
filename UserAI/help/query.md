# Selecting sources for a question

Choose methods to suit the task. Full-text search, category descriptions/members, structured SWS data and selected page documentation can be combined from the start. There is no mandatory source order and no requirement to inspect all schema fields before a simple full-text or category search. Public external research is permitted only for a separate authorized task under externalResearchAllowed and accessPolicy. The mandatory failurePolicy prohibits substitution for failed UAI steps. Stop and wait for the user when a required connection, approval or tool fails. Respect narrower user instructions; cite and distinguish external sources.

Full-text search is a reasonable first candidate source when it indexes useful descriptions or documentation. Search the relevant namespaces explicitly where needed; the search tool's default content namespaces do not necessarily include templates, categories or users. Account for wording variants and the search provider's actual case/token behavior. A page title can be an identifier without describing its purpose.

For field-specific filters, discover the relevant schema and inspect the needed field labels, descriptions, types and select options. Use exact field keys and option IDs instead of inventing mappings or assuming FK1/FK2 have universal meanings. Concise application/use-case text can help select results if present. A field may be named Anwendung, Usage, Purpose or anything else: infer its role from the current definitions. No particular field, technical role flag or search checkbox is required. No such field is created automatically. Missing information does not disable the other search paths.

Use class, short description and application/use-case text as complementary selection evidence, without over-restricting to one class or one literal substring. Read the documentation for selected candidates when usage details are needed. Categories provide additional candidates and conceptual context, and are not relegated to a last-resort path.

sws-query-entities uses a bounded scan of schema members by default. Its filters are AND-combined. equals compares primitive parts (select option IDs); contains is case-insensitive for textual parts. Follow nextCursor even when a page contains no matches. A complete negative requires inspecting every relevant page and establishing sufficient coverage. Filters include values written by #sws-set. Nonempty editor values win on the same field. Results report the two sources as statements and wikitextStatements. Live external data-view values are not included.

Use the field key or an unambiguous localized label from the schema for filters and returned fields. Returned statements use stable field keys. An ambiguous label returns the possible keys.

Set strategy to graph for quick candidates on installations with the native SWS SPARQL projection and query access. The graph prefilters stored text fields and own entity descriptions. The published entity and all requested filters are checked with the caller's permissions. Graph results have candidate-only coverage, including when empty. Use strategy scan when completeness is required. The result reports the strategy, inspected count, and elapsedMs.

Graph capability information guides selection: known missing backends are not used, but unknown configuration does not block a requested read-only query. Actual endpoint responses establish success or failure, without treating transient errors as missing configuration. An unknown-configuration attempt carries a queryAdvisory text block.

Search indexes, category membership and graph projections can lag behind saves while runJobs executes. A successful query or exhausted pagination does not prove current or global coverage. Verify known candidate pages/entities directly where needed, and use sws-get-processing-status for per-page evidence. Do not resave pages, change schemas or trigger rebuilds merely because an index result is empty.

Own entity-level descriptions from the identity header are also selection evidence; they need not be schema attributes. SWS exposes them as localized descriptions metadata. Use indexed text to find candidates when supported, then read their descriptions through sws-get-subject or sws-get-page-subjects. The stored-field fallback only filters schema statements and does not pretend identity descriptions are statement keys.

## Queries over page sets

Discover local namespace names and IDs with get-namespace-info. Use list-pages for a full namespace scan. Continue to the end even if one batch has zero matches. For a category, a text search or a list provided by the user, get-page-facts reads the same facts by page ID or title. list-pages can fetch facts inline for the current batch.

Choose categories to read direct category memberships, including hidden categories. Choose swsEntityPresence where offered to check all published SWS entities on each page. An empty list or false indicates verified absence. A null fact is unverified.

Use where with present or absent to combine conditions. For a count, select result=count and add the counts across batches. Keep unverified cases out of the confirmed match count. Reuse these operations for new questions and choose the page source and facts from the user's wording.


For a single local page title, get-page returns status ok with native page data,
missing when the authorized title has no current local page, or not-readable
without confirming existence. Treat missing as an ordinary result, not a
technical failure or proof of a historical deletion. Stop on technical tool
errors. list-maintenance-pages accepts the query-page reports supplied in the
runtime tool schema by the installed wiki; respect cached or disabled results.

Use get-page-script-errors when Scribunto is installed and a saved page is
listed in the Lua error category. The tool reads native runtime messages and
Lua traces for the returned revision from parser output; it does not execute
caller-supplied Lua, return editor lint warnings or edit the page. A result
with errorCount=0 does not establish that historical category links were
correct, and complete=false means some diagnostic details are unavailable.
