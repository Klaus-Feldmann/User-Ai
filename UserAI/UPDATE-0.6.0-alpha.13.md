# UserAI 0.6.0-alpha.13

Adds `pprobe-get-page-tests`, exposed to authenticated readers only when ParserProbe with the ProbeResults API is installed (0.1.0-alpha.2+). The tool reads a fresh native parser output of the authorized current saved revision, and reports the observed revision and parser. No arbitrary wikitext input, no edits, no schema migration. Identical observations may merge; results are distinct and unordered, with observed count and explicit truncation. No explicit expected text means rendered, not passed.

Upgrade from alpha.12: replace the UserAI directory, install ParserProbe alpha.2, and reconnect to refresh the authenticated tool catalog. No LocalSettings change for an existing installation. Tested locally using MediaWiki 1.47 with the real ParserProbe, OAuth and ParserFunctions. The tool is not exposed with ParserProbe alpha.1 or absent.
