# WP5 manual verification — Owner accepted WP5

Individual manual outcomes were not supplied. Use disposable businesses A and B on a representative MySQL 8.4 test deployment. Include a platform address and a verified custom address, a plan with access and an expired plan, an authorised administrator, a restricted account, an Owner, Staff and two browsers. Use a separate disposable account for permanent closure. Never close a live business for testing.

Open Platform Administration → Tenants → View Tenant details → Access and devices. For each case record the revision, actor, business/shop fixture, timestamp, actual result, redacted evidence reference and reviewer. Exclude private credentials and cookies.

| Case | Exercise | Expected observation |
|---|---|---|
| 01 | Try the review and writes signed out, as Staff, without platform.tenants and with expired MFA. | Denial or step-up. No device records or changes. |
| 02 | Check fresh access data, activation/closure times and history for A. Switch to B and return. | Only the selected scope appears. No previous responses or reasons leak across accounts. |
| 03 | Try a blank reason, 501 characters, string confirmation, missing CSRF and cancel. | No mutation or Audit change. |
| 04 | Pause A with Owner and Staff already signed in on both addresses. | Both contexts show blocked on refresh. Shop business requests fail. Other memberships and platform access remain usable. |
| 05 | Reopen A with a current plan, then repeat with expired access. | Full access subject to permissions, then view-only access. No changes to subscription periods. |
| 06 | Stop and reopen a Shop. Repeat while its Tenant is paused. | A paused business stays blocked even if its Shop reopens. |
| 07 | Try Shop actions during onboarding. Close disposable active and paused accounts. Try reopening and changing their Shops. | Onboarding protected. Closure terminal. Records retained. |
| 08 | Review in two sessions, then race a pause against closure and a Shop change against a Tenant change. | First saved change invalidates the other review. No duplicate Audit or change rows. |
| 09 | Interrupt a reply after submitting. Reload details and inspect history before taking another action. | Uncertain outcome shown. Saved status and history resolve it without automatic retries. |
| 10 | Use over 20 devices and history entries. Page through and inspect browser responses, logs and Audit. | Stable bounded data, no internal IDs, installation IDs, hashes, secrets or cookie values in application payloads. |
| 11 | Revoke A's active device, validate its old proof, try to acknowledge a check, and inspect history. | Both active-proof actions denied. Previous evidence retained. User login unaffected. |
| 12 | Try a foreign device, pending registration, repeat revocation, and a device renamed after review. | Rejected without additional writes. An active device can still be revoked during suspension. |
| 13 | On isolated fixtures, force Audit or publication failure for each operation. Then retry with normal setup. | Failure rolls back all effects. Success has exactly one scoped Audit event and one change. |
| 14 | Compare generation and latest server change against selected scope. Test missing device setup and absent readiness records. | Unavailable and empty states differ. No invented sync health. |
| 15 | Verify check confirmations and exclusions against saved records. Inspect query plans on representative data. | Correct counts. Capture EXPLAIN and review bounds, ordering and indexes. |
| 16 | Use phone, tablet, desktop, keyboard, 200% zoom and offline mode. | Readable effects, deliberate confirmation, disabled offline writes and no offline queue. |

## Result log

| Case | Revision and UTC time | Actor and fixture | Actual result | Evidence | Reviewer |
|---|---|---|---|---|---|
| Pending | | | | | |
