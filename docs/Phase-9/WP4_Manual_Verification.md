# WP4 manual verification

All 16 cases completed by the Owner. See [Owner acceptance](../acceptance/2026-12-22-phase-09-wp4-owner-acceptance.md). For a repeat check: Use disposable businesses A and B, authorised and restricted administrators, an Owner and Staff, controlled test domains and a test resolver. No production DNS or certificate changes. Review the [contract](WP4_Branding_Domain_Shop_Identity_Contract.md) before testing.

| Case | Exercise | Expected evidence |
|---|---|---|
| 01 | Search hostname, business and Shop across more than 50 records. | Stable bounded pages, correct public references and no cross-selection. |
| 02 | Filter by type, verification, TLS, primary and active state. Change search while loading. | Accurate counts, latest results only, clear empty and retry states. |
| 03 | Test signed-out, restricted, expired MFA and valid sessions. | Only authorised reads and actions succeed. |
| 04 | Compare Admin preview with Owner identity and version history. | Correct names, colours and metadata. No Admin edit or private paths. |
| 05 | Replace an Owner asset, then try invalid bytes, size and dimensions. | Only permitted replacements become active. A failed replacement leaves the prior version intact. |
| 06 | Request and rotate a TXT challenge on a test host. | Value returned once. Previous proof fails and raw tokens are absent from logs, lists and Audit. |
| 07 | Simulate missing record, lookup error, expiry and then fresh valid proof. | Retry guidance, no premature activation and only current proof succeeds. |
| 08 | Rotate during verification. | Late DNS result cannot validate the replacement challenge. |
| 09 | Try activation before proof and with pending or failed TLS. | No activation or partial state. |
| 10 | Try missing and string readiness values, then confirm verified TLS with a reason. | Invalid inputs rejected. Approved change recorded once. |
| 11 | Record failure on a secondary and on the primary with and without healthy fallback. | Approved fallback policy holds. No active address with failed TLS. |
| 12 | Activate, switch primary, restore platform address and deactivate custom domain. | Exactly one primary and complete change evidence for each affected row. |
| 13 | Submit competing primary selections from separate sessions. | One decision wins. Stale request prompts refresh. |
| 14 | Inject Audit and change-publication failures separately. Simulate a lost reply. | Full rollback on failed writes. Read-back resolves a lost reply. |
| 15 | Compare platform host, verified custom host, unknown host and inactive host. | Consistent branding on valid hosts. No foreign assets or access grants. |
| 16 | Check login, manifest, Shop and Admin on phones, desktop, keyboard and 200% zoom. | Usable controls, correct versioned assets and no authenticated offline persistence. |

Record commit, fixture, timestamp, actor, expected and actual outcome, redacted evidence, result and reviewer. Include MySQL lock and query-plan evidence, route and filter checks, frontend build and regression results. Keep challenge values, credentials and keys out of reports.
