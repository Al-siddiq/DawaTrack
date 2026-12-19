# Phase 9 WP5 — Manual Verification

**Status:** NOT RUN. Run against disposable MySQL 8.4 fixtures after implementation. Baseline: WP4 merge commit e870db0.

Use synthetic Tenants/Shops, an active and restricted Platform Admin, Shop Owner and Staff, and at least two registered Devices. Record commit, PHP/MySQL versions, UTC time, actor, before/after status, Audit/change counts and redacted evidence.

| Case | Exercise | Expected result |
|---|---|---|
| 01 | Suspend an ACTIVE Tenant with a valid reason. | One SUSPENDED transition, reasoned Audit and one required Tenant change; Shop access becomes BLOCKED on the next request. |
| 02 | Reactivate a SUSPENDED Tenant. | ACTIVE restored with timestamp and atomic evidence; effective Shop access follows Shop and entitlement state. |
| 03 | Close ACTIVE and SUSPENDED Tenants. | CLOSED is terminal; existing records remain; subsequent access is CLOSED. |
| 04 | Attempt invalid/repeated transitions and stale preview confirmation. | 409, no false Audit/change, no state mutation. |
| 05 | Deactivate and reactivate Shop. Try reactivation under CLOSED Tenant. | ACTIVE↔INACTIVE only; CLOSED Tenant cannot regain effective access or reactivate Shop through Admin. |
| 06 | Compare preview with commit; change status between preview and confirmation. | Preview is read-only; stale fingerprint/status is rejected and requires fresh review. |
| 07 | Inject Audit and ChangeSequence failures and a commit failure. | Tenant/Shop status and all evidence roll back together. |
| 08 | Inspect Tenant detail lifecycle history across multiple Tenants and Shops. | Correct scoped latest-20 history, stable ordering, no cross-Tenant records or raw internal IDs. |
| 09 | List more than 50 Devices across multiple Shops/Tenants. | Bounded pages, stable ordering, accurate Tenant/Shop links, no cross-Tenant leakage. |
| 10 | Inspect every Device response, logs and Audit metadata. | No credential hash, cookie, installation UUID, secret or internal database ID. |
| 11 | Revoke an ACTIVE Device with a valid reason. | Device becomes REVOKED, record remains, reason/time/actor evidence is recorded once, change publication succeeds. |
| 12 | Attempt to use the revoked Device cookie/proof and repeat revoke. | Proof no longer authenticates; repeat revoke is a conflict/no false duplicate Audit. |
| 13 | Race Device revoke against a second revoke and a Tenant suspension. | Locks serialize; no duplicate evidence, stale command rejected; Tenant access remains blocked. |
| 14 | Test signed-out, non-platform, missing platform.tenants, expired MFA and valid Admin. | Only valid Platform Admin with recent MFA can read/mutate; no Shop membership or Owner authority is assumed. |
| 15 | Test 320/360/390 px, tablet, desktop, keyboard, 200% zoom, offline and refresh after lost reply. | Responsive accessible UI; offline action blocked; refresh resolves outcome without duplicate mutation. |

Record PASS, FAIL, BLOCKED or NOT RUN per case. Attach sanitized screenshots/response samples and database evidence. Never include credentials, cookies, challenge values or installation proof.

Before Owner review, run PHP lint, PHPUnit, route inspection, WP2–WP5 frontend contracts, source build, MySQL query plans and concurrent-worker tests. Any baseline failure must be reproduced against the unchanged WP4 commit and reported separately.
