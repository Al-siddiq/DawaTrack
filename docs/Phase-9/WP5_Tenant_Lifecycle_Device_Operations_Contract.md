# Phase 9 WP5 — Tenant/Shop Lifecycle and Device Operations

**Status:** Implementation in progress. WP1–WP4 have been accepted. Baseline: WP4 merge commit [e870db0](https://github.com/Al-siddiq/DawaTrack/commit/e870db00e832da42175776cd54fdae3dfb9c324d).

This contract implements P9-11, P9-13 and the Phase 9 portion of P9-14. It follows the approved [Strategic Implementation Plan](Phase_9_Strategic_Implementation_Plan.md) and the [traceability matrix](Phase_9_Requirement_Traceability_Matrix.md).

## 1. Existing source review

| Area | Existing implementation | WP5 gap / action |
|---|---|---|
| Tenant lifecycle | `TenantShop/Application/PlatformLifecycleService::tenant` locks and updates Tenant, enforces ACTIVE→SUSPENDED, SUSPENDED→ACTIVE and ACTIVE/SUSPENDED→CLOSED, appends Audit and publishes a Tenant change in one transaction. | Reuse; add a bounded lifecycle history read and a server-derived impact preview. Preserve terminal CLOSED. |
| Shop lifecycle | `PlatformLifecycleService::shop` enforces ACTIVE↔INACTIVE and writes Audit/change atomically. | Reuse; reject reactivation under a CLOSED Tenant and make effective access impact explicit. |
| Platform routes | `PlatformOperationsController` already exposes Tenant and Shop lifecycle POST actions protected by `platform.tenants`. | Add read-only preview/history endpoints under the same authority and recent-MFA filter. Keep explicit routes before generic lifecycle routes. |
| Admin UI | `resources/js/admin/app.js` already presents reasoned suspend/reactivate/close and Shop deactivate/reactivate controls, with a confirmation dialog. | Replace static confirmation copy with a server-derived preview, display status history in Tenant detail, preserve current wording/layout conventions. |
| Shop Device foundation | `DeviceService` supports Owner registration/rename/revoke/recovery; `DeviceQuery` exposes a paginated Owner history and safe DTO. | Platform Admin cannot call Owner-only ShopContext commands or impersonate an Owner. Add a separate Platform query and Platform revoke service using Platform authority and Platform Audit actor. |
| Device schema and Audit | `DeviceSchema::requireReady`, `registered_devices`, `device.revoked` Audit vocabulary and ChangeSequence are present. | Reuse schema and vocabulary; preserve history and credential secrecy. |
| Platform Device UI | Tenant detail currently shows only aggregate registered/active/revoked counts. No Platform Device inventory/revocation route or UI exists. | Add a bounded Tenant-scoped inventory in Tenant detail and reasoned revoke action. |

## 2. Authority and invariants

- Reuse existing `platform.tenants` for lifecycle and Device administration. The permission catalogue does not define `platform.devices`; do not invent a new permission.
- Every endpoint remains behind the existing `platformAdmin:platform.tenants` filter, which enforces Platform Admin identity, permission and recent MFA. Platform Admin is not a Shop member and does not receive ShopContext.
- Use public UUIDs in routes and DTOs. Never return internal IDs, Device credential hashes, installation UUIDs, cookies, raw installation proof or secrets.
- Preserve lifecycle transitions exactly: Tenant ACTIVE→SUSPENDED; SUSPENDED→ACTIVE; ACTIVE or SUSPENDED→CLOSED (terminal). Shop ACTIVE↔INACTIVE. A CLOSED Tenant cannot be reactivated and its Shop cannot regain effective access.
- Re-read and lock the Tenant before its Shop and Device rows in a consistent order. Check expected current status/review fingerprint at commit. Reject stale transitions with 409; do not silently retry.
- Each mutation, Audit and required ChangeSequence publication share one transaction. Roll back all writes on Audit/publication/commit failure.
- Device revoke changes ACTIVE to REVOKED only, retains the row and historical timestamps, records a required reason, appends `device.revoked` using `AuditActor::platformUser`, and publishes a deactivation change. Repeated revoke returns a conflict/no false duplicate Audit.
- Lifecycle decisions are immediately re-evaluated by the existing AccessGate on subsequent Shop requests. Do not introduce an alternate session, membership, impersonation or offline authority mechanism.
- Device inventory is read-only except for the explicit revoke command. Device last-seen/validated values are evidence, not proof of sync health. Phase 10 transport, provision, cursors, receipts, outbox, conflict handling and generation recovery remain unavailable.

## 3. API and UI delivery

1. Add a read-only lifecycle preview endpoint for Tenant and Shop. Return target status, current status, access effect, irreversible/terminal warning for close, and a server-generated review fingerprint. The preview performs no writes.
2. Require the fingerprint and expected current status on the existing lifecycle POST. Re-read and validate under lock before mutation. Preserve existing reason validation and status codes.
3. Extend Tenant detail with a bounded latest-20 lifecycle history from existing `audit_events`, filtered to the selected Tenant and Shop lifecycle resources. Show action, before/after, reason, actor/time where the existing safe Audit contract permits. Do not add a history table.
4. Add a Platform Device query scoped to one Tenant, page size default 20/max 50, stable ordering, and safe allowlisted fields: Device public UUID, Shop name/public UUID, display name, status, registered/last-seen/last-validated/revoked timestamps and revocation reason. No internal IDs or credential fields.
5. Add a Platform Device revoke endpoint using the existing `platform.tenants` filter, required reason, stale-state check, row lock, Audit and ChangeSequence. Do not call the Owner-only `DeviceService::revoke`.
6. Add a Tenant detail Devices panel with pagination and a reasoned confirmation for active Devices. Preserve existing responsive Admin design and loading/empty/error/offline states.
7. Show supported sync generation facts already present in Tenant detail. Explicitly label transport/health as unavailable; do not infer from last_seen_at.

## 4. Error and recovery behavior

- 401/403 follow existing Platform filters; 404 for unknown Tenant/Shop/Device public IDs; 422 for invalid input/reason; 409 for invalid transition, closed Tenant, stale preview, already-revoked Device or conflicting state; safe 500 on persistence failure.
- If a successful mutation response is lost, refresh Tenant/Device detail before retry. Never automatically replay a lifecycle or revoke action.
- No false success notice if detail refresh fails after a committed write; state that the action may have saved and instruct refresh.
- Keep errors near the relevant action. Never return raw SQL, internal exception messages, or secret values.

## 5. Scope exclusions

No new permission, database table, migration, scheduler, Device enrollment/recovery from Platform, Device rename, Shop transaction access, support impersonation, Phase 10 sync implementation, UI redesign or unrelated cleanup. Add indexes only after measured query evidence and separate approval.

## 6. Acceptance evidence

See [WP5 Manual Verification](WP5_Manual_Verification.md). Acceptance requires all 15 cases to pass on the merged WP4 baseline, including MySQL locking/concurrency, rollback, immediate AccessGate effects, Device proof invalidation, safe DTO inspection, permission/MFA denial, and responsive browser flows. Owner acceptance and production rollout are separate.
