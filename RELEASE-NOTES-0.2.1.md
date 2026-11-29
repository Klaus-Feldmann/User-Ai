# User AI 0.2.1

User AI 0.2.x updates how assistants propose and carry out orders in MediaWiki.

- **Order proposals and approvals.** The assistant checks whether the requested work is feasible and explains any necessary change to the proposed procedure. The supervisor first approves the draft in the wiki, then reviews and separately approves the concrete writes under the same order ID.
- **Sequential processing and recovery.** UAI processes one work call at a time. An order can cover up to 500 pages and 1,000 writes. After either approval, the MCP server returns the next step. The same order ID retrieves saved research checkpoints or the next approved write after a chat interruption.
- **Page-level failures.** An individual page can be skipped with a recorded reason while work continues on the remaining pages. UAI checks SWS writes by reading the stored result back. A previously started write with an uncertain outcome is surfaced for checking before further writes.
- **Wiki status and completion reports.** The banner follows the current order and distinguishes a recorded approval from the start of work. The completion review shows the full report, including skipped pages and their reasons. Confirmation clears the completed notice, and the report remains readable at the same URL.

For a new installation, extract the installer and follow the README. To upgrade from 0.1.1, replace the MediaWiki extension, run `server/update.sh` against the existing local server directory, and restart ChatGPT. No database schema change is required for that upgrade.

On AufEinWort, live orders tested sequential writes, skipped pages, the retrieval of the completion decision, and reading the confirmed report at its original URL.
