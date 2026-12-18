# UserAI 0.4.5 and UAI-MCP-Server 0.4.12

The MediaWiki extension remains at 0.4.5. This release publishes the installed and tested server 0.4.12 and supplies both components for new installations. MediaWiki 1.47.0 and OAuth are required for UserAI; Class and SemanticWikiSchema are optional.

- Handle explicit MediaWiki rate limits as a technical halt without automatic retries.
- Extend optional Class reads: direct assignments, ancestor graphs and grouped direct membership, including native categories and optional SWS node supplements.
- Native category queries return exact bounded direct counts, independently of stored category counters and without Class. Incomplete results are reported as such, never as zero.
- Read page properties through the MediaWiki API with exact property and prefix filters; no direct SQL access.
- Validate optional SWS node-field selection and field-type eligibility before schema writes.
- Preserve the existing approval and write safeguards.

Verification: 105 automated tests passed (including the restored suite from the previous release, updated legacy Stdio fixture, and new tool tests). The MCP server was installed and connected on AufEinWort; Class read tools were exercised. Tests use controlled fixtures and do not replace acceptance in each installation.

[Update instructions](UPDATE.md) · [Server changes](server/UPDATE-0.4.12.md)
