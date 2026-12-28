# User AI 0.6.6

Historical orders with a recorded draft but no creation timestamp can now be
archived after all reviews are closed or confirmed. See [UPDATE-0.6.6.md](UPDATE-0.6.6.md).

User AI is an independent AEWI extension for MediaWiki. It exposes a
wiki-managed assistant profile and a catalogue of operations. Its Semantic
WikiSchema tools run with the authenticated MediaWiki account and that
account's permissions.

Software design: Klaus Feldmann / AufEinWort. Programming: ChatGPT / Sophos.

The optional client adapter is a patch for the
[MediaWiki MCP Server](https://github.com/ProfessionalWiki/mediawiki-mcp-server)
by Professional Wiki. User AI and the adapter are maintained independently
of Professional Wiki. The copyright and MIT license for the adapted help
material are retained in [help/LICENSE-MIT](help/LICENSE-MIT). The extension
code is distributed under [GPL-2.0-or-later](COPYING).

The [versioned tool catalog](catalog/README.md) is available to authenticated
assistant accounts. A protocol-independent reference client is included for
connections from another MCP server.

## Archive current orders (0.6.5)

The central order logbook now offers reversible archiving for both permanently
ended and report-confirmed engine orders, as well as eligible legacy orders.
An archive entry is independent of the order state; neither the plan, results,
review history nor participants change. Stopped or in-flight orders cannot
be archived. See [UPDATE-0.6.5.md](UPDATE-0.6.5.md).

## Order finalization and RPL selection limits (0.6.4)

An already stopped order can be ended permanently in the order logbook or
through `order-close`. Its reviews, results and history are retained; ending
is not confirmation of a completion report and disables resumption.
RPL maintenance planning supports an optional `selectionLimit` from 1 to
5,000; an oversized selection still requires explicit partial-selection
consent and concrete writing approval.
See [UPDATE-0.6.4.md](UPDATE-0.6.4.md).

## RPL maintenance orders (0.6.3)

Content orders remain limited to 500 pages; maintenance orders can contain up to 5,000. With RefreshPageLinks 0.4.0, use `order-submit-rpl` to select the entire supported scope on the server. Oversized selections require explicit consent for a partial plan, excluding the root. The immutable plan still requires approval; execution uses the RPL API through UAI packages. See [UPDATE-0.6.3.md](UPDATE-0.6.3.md).

## Wiki inspection (0.4.6)

The authenticated, read-only catalog tools `get-site-info` and
`get-template-data` expose the native MediaWiki Siteinfo and TemplateData APIs
inside UserAI. Both are available without SWS. The latter reports whether
TemplateData is installed, and returns the stored metadata rather than
guessing template parameters. No additional MCP server tool is necessary.

## Schema writes (0.5.0-alpha.7)

The approved order engine supports revision-bound updates and creation of SWS
schema pages using explicit `contentModel: SWSSchema`. It reuses SWS identity
reservation and MediaWiki/SWS save validation. The operation includes full
schema JSON, checks the approved target's model and revision, and verifies the
read-back content. Entity writes are not yet migrated.


## Native code and data page writes (0.5.0-alpha.8)

The same immutable approved order supports explicit contentModel values
javascript, css, sanitized-css, json and Scribunto. Updates must match the
current model and exact revision; creation uses the native title default.
No conversion or permission bypass. TemplateStyles validation and Scribunto
save validation use the native MediaWiki handlers. JSON is checked for lossless
native formatting before approval; readback preserves ordered tokens and
decodes string escapes without losing numeric precision. Other text models
are verified byte for byte. MediaWiki's OAuth grants, interface-edit rights
and reauthentication requirements remain in effect.


## Content-model summary in review (0.5.0-alpha.9)

The concrete writing approval shows the involved content models and page
counts directly above the immutable plan. The summary is derived from
the saved review only; legacy free-form reviews, drafts and reports do
not infer models. The existing approval and execution rules are unchanged.

## Completion notes and native diagnostics (0.5.0-alpha.10)

The completion review accepts an optional note. Confirming a report acknowledges
the report, not the success of each operation. Notes remain in the review
history, order status and logbook. They never authorize another write.
Native MediaWiki API errors and warnings retain their public codes and messages
in unconfirmed results, with the stage (preflight, edit or readback).
The logbook includes recorded failures even if an order halted before its
last operation. Unexpected internal exceptions remain generic; raw API data,
credentials and stack traces are not copied into the logbook.

## Central tool catalog and orders (0.6.0-alpha.1)

See [all tools](TOOLS.md) and [update instructions](UPDATE-0.6.0-alpha.1.md).
Every authorized UAI OAuth account can use the installed reading/search tools;
order tools and Wiki order pages require membership in the single group
`uai-editor`. Administer membership using MediaWiki's standard user rights.
The order logbook is shared by this group. Order numbers are wiki-wide and
participants and action performers are recorded separately. Restarting a
stopped order requires fresh approval and never replays confirmed or uncertain
writes. The previous connections and native MediaWiki authorization remain intact.

## WikiBaseBridge and migrations (0.6.0-alpha.8)

The independent WikiBaseBridge offers stored Wikidata diagnostics through
`wbb-get-wikidata-status`; SWS is not required. `sws-get-data-view` is available
only with SWS and WBB. The catalog displays only installed, usable capabilities.

Use UAI for investigation, planning and approved, verified wiki changes
during individual migrations or adjustments. An existing local Wikibase
installation is a possible source, not a requirement for SWS or WBB.
Active local Wikibase integration is not qualified in this release.
UAI is not an automatic universal converter; administrators remain
responsible for backups, database and extension updates. Native access
rights and order approvals always apply. See [upgrade instructions](UPDATE-0.6.0-alpha.8.md).

## Parser and JsonConfig diagnostics (0.6.0-alpha.9)

Use `get-page-parser-errors` for parser warnings, tracking categories and visible error boxes, and `get-jsonconfig-status` for effective Data namespace configuration and optional content resolution. Confirmed completion reports support independent editable notes. See [upgrade instructions](UPDATE-0.6.0-alpha.9.md).

## Chart data diagnostics (0.6.0-alpha.10)

Use `get-page-chart-data` to compare the actual renderer-provided chart specification against source data. The tool reads saved-page parser output and returns the native JSON payload without SVG or surrounding HTML. See [upgrade instructions](UPDATE-0.6.0-alpha.10.md).

## Search backend compatibility (0.6.0-alpha.11)

`search-page` keeps native title search where supported. When the native API explicitly returns `search-title-disabled` and the active search engine is CirrusSearch, UAI uses a quoted `intitle:` expression with text mode instead. Search continuation preserves the selected strategy, and native search diagnostics are forwarded. See [upgrade instructions](UPDATE-0.6.0-alpha.11.md).


## External research policy (0.6.0-alpha.12)

Public external research is permitted by default for a UAI wiki task, using
the AI client's own available tools. An administrator can set
`$wgUserAIAllowExternalResearch = false;` in LocalSettings.php to instruct
the assistant not to use external sources for this wiki work. The authenticated
context exposes `externalResearchAllowed` and the matching `accessPolicy`.
Wiki access itself remains exclusively through UAI unless explicitly approved.
External sources must be distinguished and cited; private wiki information and
credentials must not be sent to external services without authorization.

This is an assistant policy, not a network permission: User AI cannot
enable, disable, or technically enforce the use of an independent client's
web search or browser. No external HTTP requests are added to the wiki server.
A client without research tools does not acquire them from this setting.
Existing profiles are not rewritten; the supplied default profile no longer
duplicates the external-research policy. See [upgrade instructions](UPDATE-0.6.0-alpha.12.md).

## ParserProbe (0.6.0-alpha.13)

See [upgrade instructions](UPDATE-0.6.0-alpha.13.md) for the read-only `pprobe-get-page-tests` operation.

## SWS upgrade inspection (0.6.0-alpha.14)

An assigned UAI editor can use `sws-get-upgrade-status` before and after an SWS/WikiBaseBridge migration. The bounded, read-only diagnostic reports loaded versions, relevant tables and queues, and obsolete schema options. Backups and server maintenance remain administrator tasks. See [upgrade instructions](UPDATE-0.6.0-alpha.14.md).

## Regular release 0.6.0

See [upgrade instructions](UPDATE-0.6.0.md). The regular release retains the tested alpha.14 implementation.

## Controlled link maintenance (0.6.1)

Use a separate approved order plan with action refresh-page-links, title, pageId,
baseRevisionId and summary; no source or contentModel. The tool refresh-page-links
runs one approved operation; order-run-package runs up to 100. Native purge with
forcelinkupdate performs the nonrecursive update. Confirmation requires a matching
LinksUpdateComplete and unchanged page identity/revision on primary readback.
A queued or otherwise unverified update is not confirmed or automatically repeated.
Independent downstream jobs (including SWS and search) are not certified.
See [update 0.6.1](UPDATE-0.6.1.md).

## Isolated operation failures and delayed maintenance evidence (0.6.2)

Page-local failures are recorded without replay; independent approved pages
continue. Systemic failures and unresolved claims still stop. Resume of a
durably recorded legacy acknowledged refresh is supported with fresh approval
at the existing index. Later primary link timestamps are separate observations,
not synthetic native hook confirmations. See [update 0.6.2](UPDATE-0.6.2.md).
