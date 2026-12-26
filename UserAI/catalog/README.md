# UserAI tool catalog

[The single registry](v1.json) defines every tool, area, access class, descriptions,
arguments, prerequisites and declarative calls. The v1 transport envelope is
unchanged. Native and order API argument validation use this same registry.
The MCP host only routes calls.

The authenticated active catalog filters prerequisites (loaded extensions,
registered action API modules, supported SWS APIs, configured backends) and the effective uai-editor group.
The special page UserAITools displays the installed subset and account status.
The optional includeToolCatalog=true argument of get-agent-context returns
that same installed subset, including inactive order tools and requiredGroup.
No graph query is made while constructing the catalog.

The report enum of list-maintenance-pages is generated at runtime from
registered QueryPages and special-page names, excluding APIUselessQueryPages.
Native API authorization still applies.

Generate the current GitHub overview with:
```sh
php maintenance/generate-tool-overview.php
```
The historical 0.4.12 tool inventory in reference/ is not used at runtime.
