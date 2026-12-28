# Editing safely

Before changes, read the latest editable entity/revision. Preserve fields not covered by the user's request. Use actual schema field keys and select option IDs. Distinguish source values from missing/unavailable/unsupported states. Never copy a data-view response into a replacement write.

Verify the saved entity/revision directly. Categories, lists and counters can lag behind saves while jobs run. A stale list is not proof that a save failed; do not repeat a successful write merely to refresh a category. Existing processing-status diagnostics remain available.

Use order-submit with the complete source and exact contentModel for template source (wikitext), JavaScript (javascript), CSS (css), TemplateStyles (sanitized-css), JSON (json), and Lua modules (Scribunto). Existing gadget CSS can have sanitized-css. Never convert models. Native permissions, OAuth grants, reauthentication requirements and save validation apply. Redirects and page protection have separate requirements; protection changes are not supported by this order engine. Do not append wikitext categories to CSS/JS/JSON/Lua. Do not change schemas or launch rebuilds simply to make a display update sooner.

The account profile is the only automatic wiki write introduced by this patch. It uses create-only semantics, does not overwrite existing pages, does not follow redirects and performs a readback after creation. A failed profile bootstrap does not disable otherwise available tools.

For maintenance without a content edit, use a separate approved refresh-page-links plan as documented in workflow. Do not simulate maintenance with an identical-source edit.
