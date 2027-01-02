# Upgrade User AI to 0.6.18

[Deutsch](UPDATE.de.md) · [First installation](README.md#first-installation)

The previous public release (0.3.4-beta) uses a local order engine and legacy tool catalogue. UAI 0.6.0 instead maintains the catalogue and order data in the wiki. We recommend clean software replacement **without deleting existing database tables**.

## From 0.6.x (including public 0.6.6)

1. Complete or safely stop ongoing orders; verify any uncertain writes. Back up the database, configuration, extension and adapter. Close the AI client.
2. Replace the extension directory with UserAI 0.6.18, rebuild localization with `php maintenance/run.php rebuildLocalisationCache --force` and restart persistent PHP/job processes. No additional UAI SQL schema change since 0.6.6.
3. If the installed MCP version is older than 0.5.2, update it together with the wiki extension from the extracted release:

   ```sh
   bash server/update.sh "/path/to/installed/server"
   ```

   Use the actual installed adapter directory. The script stages code and npm dependencies, preserves a backup and leaves private connection settings untouched.
4. Restart the AI client, connect and approve the connection if required. Pending approval is a normal wait state; no other wiki access or automatic replay after a genuine failure.
5. For optional RPL maintenance follow the RPL upgrade instructions. With RPL 0.6.0+ grant intended `refreshpagelinks` and `refreshpagelinks-batch` rights; verify OAuth and native grants before making any changes. RPL 0.6.3+ enables the family dependency scopes. No blanket right expansion.

## Previous public 0.3.4-beta / older UAI installations

1. Complete or stop all active orders and review any uncertain write results. Close the local AI client and stop the former adapter. Back up the whole wiki database, LocalSettings.php, the old extension, old adapter including private settings and local order records, and the client's connector configuration. Preserve the old UnlinkedWikibase cache first if SWS/WBB is also being migrated.
2. While the wiki is offline for edits, move the old UserAI directory out of the web root and replace it with the complete new directory. Keep the existing UAI loader and supervisor/assistant assignments; do not activate both versions. Existing pages, account IDs, OAuth consumer registration, user-written profiles and native rights remain yours.
3. Reconcile deliberately configured old UAI groups: convert relevant custom `uai-move` permissions/rate-limit and explicit assignments to `uai-editor`, remove obsolete `uai-reader` assignments where no independent use remains. Assign only authorized users; UAI does not automatically grant the new group. The OAuth editpage grant must be permitted for planned page writes. Do not remove independent integrations or ordinary native user rights. Review the current [example configuration](UserAI/LocalSettings.example.php).
4. Run the native MediaWiki updater and rebuild localization in the MediaWiki root:

   ```sh
   php maintenance/run.php update
   php maintenance/run.php rebuildLocalisationCache --force
   ```

   The updater adds the new order, archive and event tables and additional fields. It preserves old wiki-side review UUIDs, text, statuses, progress and connection records. Duplicate order numbers are remapped to unique wiki-wide numbers with a logged migration event, and the global counter continues from the highest issued number. Missing historic decision timestamps are not invented. Old local plans/results are **not** turned into new executable orders; retain the old local store as an archive. If an order has an uncertain outcome, verify the affected wiki revision before making a new order. Stop on any updater error. An original SAI installation with physical `sai_*` tables needs the separate historical migration; never run it blindly on UAI tables.
5. On the local client machine make a fresh adapter installation into an unused directory, e.g.:

   ```sh
   ./install.command --target "$HOME/Applications/UserAI-0.6.18" \
      --previous "$HOME/Applications/UserAI" --connector userai --replace-connector
   ```

   Replace both paths and the connector name with the actual installation. Add `--allow-page-writes` only for planned use of approved orders. The old directory is neither deleted nor executed. The installer imports recognized OAuth configuration values from the explicitly chosen `private/connection.json`; it does not copy old executable files, token/approval files, local order data or legacy direct-write settings. It backs up and replaces only the selected ordinary connector stanza. If configuration was stored in a custom launcher instead, use the normal installation prompts and enter the values manually. For clients without Codex configuration, use the [manual adapter configuration](server/README.md).
6. Restart persistent wiki PHP/worker processes, resume web access, restart the client and reconnect. Authorize the same assistant account again. Verify read-only access, editor status, the tool inventory and a small separately approved test order. Old connection approval may be kept in the database historically, but new local authentication requires a new connection.

If the migration fails after database changes, restore the coordinated pre-upgrade backup of database, configuration and code before reinstating the old software. Do not simply switch the old extension back onto changed tables. Retain the old adapter backup until verified.

## From 0.6.0-alpha.14

Follow the 0.6.x steps above, including the adapter update to 0.5.2. The historical schema transition to 0.6.6 was tested without additional database changes for that exact alpha.14 installation.

## Tested scope

The real previous public SQL/data path was tested on isolated MediaWiki 1.47/MariaDB: two old reports with colliding order numbers, confirmed report text/UUID/status, progress, preserved connection rows, global number and one migration-event record. Repeat updater checks and fresh installation passed. Only the old fixture's invalid version constraint `>= 1.47.0-wmf.24` was changed temporarily to let it load on the stable 1.47.0 core; no old SQL or PHP logic was altered. The local installer was tested separately with synthetic configuration, real npm installation and stdio startup. A new real browser OAuth authorization was not performed in this disposable fixture.
