# WP6 manual verification — Owner accepted 28 December 2026

Use disposable records on a representative MySQL deployment. Prepare two businesses A and B, their verified Shops, two administrators, restricted accounts, a Shop Owner, Staff and separate browser sessions. Seed or select existing activity with shared request references, tied timestamps, private change details, Tenant-wide entries and more than 50 events. Keep credentials and private payloads out of evidence.

For each case record revision, time, actor, target fixture, observed result, redacted evidence and reviewer. The Owner confirmed overall verification. Individual case records were not supplied.

| Case | Exercise | Expected result |
|---|---|---|
| 01 | Open Activity with Platform Audit only. Try support and select a known Tenant event directly. | Only Platform records. No support authority. Tenant detail unavailable. |
| 02 | Use support permission and shell access without normal Platform Audit. Repeat with no Audit permission, Staff, Owner and signed-out browsers. | Only the specifically permitted operations succeed. |
| 03 | Use dates, category, action, actor, record and request filters. Try over 366 days, page size 51, malformed cursors and unknown fields. | Bounded valid results. Invalid filters rejected. |
| 04 | Select A and submit blank, overlong and valid reasons. Try A with B's Shop. | Only a matching pair and valid reason start a review. |
| 05 | Check banner on phone and desktop, then open event detail. | Operator, business, Shop, diagnostic purpose, time remaining and exit visible in both views. |
| 06 | Compare entry evidence to current operator and target. In an isolated fixture deny Audit insert. | One committed support.audit_accessed per successful entry. No scoped results if evidence fails. |
| 07 | Inspect restricted traces, responses and logs. Simulate unavailable trace storage on test infrastructure. | Correlated attempts, no input text or private snapshots. Failed trace blocks records. |
| 08 | Try the same access reference as another Admin and in another session. Send both access_id and replacement target or reason. | Denied without switching authority or returning records. |
| 09 | Load more through tied timestamps. Try B's cursor or event while supporting A. | Stable continuation, foreign cursor rejected, foreign detail unavailable. |
| 10 | Follow actions for same actor, record, request and related activity. Include a cross-scope cause. | All results remain in scope. No out-of-scope cause reference. |
| 11 | Compare Owner, support and normal Platform activity for Sales, Debt, Customer, security and blind count events. | Administrative output excludes private changes, reasons, amounts, proofs and internal keys. Owner view remains separate. |
| 12 | Start two reviews in one session, then exit from the older tab. Exit the newer review and retry its reference. | Newer binding survives old exit. Ended review cannot resume. |
| 13 | Allow original MFA or review to expire while detail is open. Repeat with a delayed response and a background tab. | No sliding extension. Results and details clear. Late replies cannot restore them. |
| 14 | Test missing CSRF, throttled searches and interrupted exit. | Writes rejected without CSRF. Exit has its own limit. Unconfirmed exit offers retry or sign-out. |
| 15 | Attempt Shop actions using only support authority. Compare memberships, business data, Audit and sync counts. | No extra authority, business changes, membership or sync rows. Pagination and detail add no Audit rows. |
| 16 | Check keyboard navigation, zoom, page changes, sign-out, reload and offline behaviour. Review MySQL query plans on representative volumes. | No hidden automatic resumption or offline persistence. Usable controls. Attach scoped plan observations. |

| Case | Revision and UTC | Actor and fixture | Actual outcome | Evidence | Reviewer |
|---|---|---|---|---|---|
| Overall acceptance | 28 Dec 2026 | Owner | Verified | Owner confirmation in conversation | Owner |
