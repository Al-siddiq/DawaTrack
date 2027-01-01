# Integrated verification register

1 January 2027 · 31e1837f plus the WP12 review changes · Engineering review · [Acceptance criteria](Phase_10_Traceability_and_Verification.md) · [Capacity and ledger](WP12_Capacity.md) · [Release record](WP12_Release.md)

Each row reports partial evidence. None grants field acceptance. P and Q in MySQL are synthetic North installations. The browser tests use isolated local origins and simulated grants. SQLite tests use independent fixtures per method. No real shop data was used. Method references below are in [PlatformAccessTest](../../tests/unit/PlatformAccessTest.php) unless specified.

| Case | Executed and observed | Remaining evidence |
|---|---|---|
| V01 | testOfflineMovements, testOfflineCreditChain, testPhysicalCountAndCutoff and WP8 Node checks exercised allowed operations and denials. Admin navigation had no offline fallback. | Full role matrix on hosted routes, including forbidden edits |
| V02 | [Two-origin run](../../tests/phase10/origins.py) at 340 px passed on localhost and 127.0.0.1. Existing shell rehearsal rejected a broken update and preserved 403 responses. | Install on both intended HTTPS hosts |
| V03 | Chromium cold unlock, five wrong attempts, restart, second profile and PIN replacement passed. | Five-minute idle on real hardware and recovery during an outage |
| V04 | testOfflineCutoff, testOfflineTrustAndRevocation and testRestoreEvidence verified expiry and revoked identity. Browser clock rollback forced view only. | Live expiry across tabs, plan suspension and reconnect |
| V05 | Browser double submission, rollback, pending balances and restart exercised. Capacity trial retained 100 unique IDs per run. | Real quota exhaustion, reprint and exact 112 walkthrough |
| V06 | testScopedDownloadCatchUpAndAcknowledgement and browser interrupted pull, lost ack, logo, page replacement and stale coverage passed. | Hosted concurrent changes with two distinct permission sets |
| V07 | WP11 browser lease interruption, takeover after expiry and incompatible command refusal passed. [Backend connectivity](WP12_Connectivity.md) passed local outage, browser hint and timed recovery tests. | All triggers, actual 429 windows and device clock skew |
| V08 | testExpenseExchange failed Audit and publication deliberately. Retry gave one −₦12.50 effect. Native MySQL repeated the first sale without adding a sale. | Simultaneous authenticated submissions with a lost HTTP response |
| V09 | Two-profile restart and sequence isolation passed. Both MySQL downloads excluded South's product. | Two staff with queued work across actual account switches |
| V10 | testOfflineCreditChain denied changed price without grant, inactive item and changed unit. Renewed override preserved ₦6,000 for six units. | Repeat via deployed screens |
| V11 | At sequence six the SQLite ledger showed ₦13,000 sales, ₦8,000 receipts at sale, ₦5,000 credit and one ₦2,000 collection and allocation. Remaining debt ₦3,000. Later competing ₦5,000 collection was refused. | Simultaneous P/Q collection over separate connections |
| V12 | Two sales of 7 and 6 against 10 gave −3.0000. testOfflineMovements verified failed intake rollback, one accepted intake, two movements and one intake audit. | Two physical devices, simultaneous intake and sale |
| V13 | Separate stock and money tests checked parity, restrictions, ₦25.10 signs and controls. MySQL online reports agreed with credit sales. | Full online correction and return regression suite |
| V14 | testOfflineCreditChain checked MATCH, CORRECT and DISMISS, repeated decisions and owner visibility. WP9 Node checks passed. | Trader comprehension and disconnected status freshness |
| V15 | testPhysicalCountAndCutoff rejected changed target, then recorded one exclusion audit. | Owner and unauthorised staff on live sessions |
| V16 | Chromium two profiles, pause, offline restart, protected search, stale local edit and upload passed. | Competing hosted count revisions |
| V17 | SQLite late movement gave one association audit and unchanged finalized row. Aborted control refused sheet access. | End-to-end MySQL finalization and delayed reconnect |
| V18 | WP11 browser changed PIN, refused a changed installation and showed no inherited records on another origin. | Missing-phone escalation and domain retirement exercise |
| V19 | [Upgrade test](../../tests/contracts/phase10_wp11_browser.py) stopped an active lease, reopened v5, retained draft and uncertain sale and resumed at 42 after acknowledgement. | Interrupted install and low-storage upgrade on a supported older phone |
| V20 | [MySQL loss test](../../tests/phase10/loss.php) held receipt 50 and matched 49. Browser verified unknown work stayed blocked. | Restore and re-enable in the intended hosting configuration with original keys |
| V21 | Device health exposed last reported pending count without owner-only open details. [SupportAuditTest](../../tests/unit/SupportAuditTest.php) covered session, MFA, scope and expired evidence. | Check deployed logs, support session expiry and cross-host isolation |
| V22 | [Native ledger](../../tests/phase10/check.php) passed after restoring the synthetic seed. Three simulated client runs and lock probe recorded. | Outage through close, real rate limits, physical devices, compatible rollback and owner decision |

## Issues and retests

- Expiry preflight blocked legitimate earlier outcome checks. RecoveryCheck now permits metadata negotiation under the existing exchange guard. Only the same active account and device with a matching current marker can proceed. A fresh grant remains mandatory for snapshots and item comparison. The exchange still reviews unverified timing. Seven additional expiry and identity assertions passed. No new permission was introduced.
- The original long migration option selected App before Shield. Repeated with CI4's -n option, 44 migrations and a repeat seed succeeded. The corrected bootstrap guide and [lab](WP12_Lab.md) record the order.
- Local browser scripts from earlier packages needed device and rights fields and a check-work reply after WP11. The corrected test inputs passed. Browser offline emulation alone timed out on cold launch. Explicit refusal of incoming connections passed.
- The default PHP suite passed 50 tests with 480 assertions. Ten of 13 standalone PHP checks passed after loading current guards and aligning report checks with the mounted panel and actual SQL. wp4-b-posting.php, wp4-c-posting.php and wp4-d.php share a legacy fixture missing DebtPaymentRepository. Loading it alone exposed the missing shop timezone fixture. Return and reversal coverage remains open.
- Eleven of 16 Node checks passed. wp2-ui.mjs, wp3-ui.mjs, wp4-ui.mjs and wp4-d-ui.mjs stopped on missing dialog methods in jsdom. A diagnostic dialog stub then exposed obsolete button lookups. wp4-d-browser.mjs expected H1 focus while the active receipt heading is H2. These five scripts do not establish current UI parity. Reconcile their fixtures and rerun the affected flows with keyboard and screen-reader checks. Keep original business and focus requirements under review.
- Connectivity follow-up. The updated WP2 sales test now reaches the offline assertions using current button labels and dialog confirmation. The new connectivity contract also passed. With the same diagnostic dialog shim, 13 of 17 Node checks passed. The four remaining UI failures are wp3-ui, wp4-ui, wp4-d-ui and wp4-d-browser. Both local origins passed with simulated browser hints and a server interruption. Three 100-operation synthetic runs drained and acknowledged their queues.
- CI4/MySQL and browser fixtures were separate. No physical Android result, production topology, field baseline or pilot close was supplied. The open items above block an integrated release decision.
