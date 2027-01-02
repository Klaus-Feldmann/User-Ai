# UserAI 0.6.15 – ParserProbe configuration

- New read-only tool: `pprobe-get-configuration` (no arguments).
- Uses ParserProbe's own policy service and MediaWiki's registered tracking
  categories, including local message overrides.
- Reports source, validity, revision, allowances, defaults and function
  category mappings. Invalid policies do not grant any allowances.
- Respects the authorized caller's page and revision read permissions.
- Available only with compatible ParserProbe 0.3.0+.
- MCP 0.5.1 discovers the new tool via the existing dynamic catalog.
  No MCP update, database migration or LocalSettings change is needed.
