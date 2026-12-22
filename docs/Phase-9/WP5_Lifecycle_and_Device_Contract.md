# WP5 — Tenant, Shop and Device operations

Owner authorised implementation on 22 December 2026. Scope follows P9-11, P9-13 and P9-14 in the [matrix](Phase_9_Requirement_Traceability_Matrix.md).

| Existing source | Gap and decision |
|---|---|
| PlatformLifecycleService and admin/app.js | Existing updates checked the status read under lock, without binding the operator's review. Bind both public identities, states and update timestamps. Lock Tenant before Shop. Keep the original transitions and block Shop actions during onboarding and after closure. |
| PlatformTenantDetailQuery and AccessGate | Counts do not establish current sync health. Show scoped latest server change, active generation, recorded check decisions and fresh access state. Lifecycle history is a bounded projection of action, time and reason. |
| DeviceService, DeviceSchema and DeviceQuery | Owner commands require Shop authority. Use a distinct Platform command with the existing platform.tenants access-management permission and recent MFA. Only active devices can be revoked. No enrolment, recovery, impersonation or removal. |
| AuthenticatedFilter | Re-evaluate access on Shop API requests across hosts. Changing access leaves the Shield identity signed in, preserving unrelated memberships. Device revocation invalidates device proof only. |

All writes require explicit confirmation and a reason. A stale review requires reload. Audit, business writes and change publication share one transaction. No schema, new permission or Phase 10 transport.

## API and verification map

All paths below follow /api/v1/platform/operations/. Every route requires platform_admin, platform.tenants and recent MFA. Writes use session CSRF and the existing platform throttle. Use the standard JSON envelope and private no-store responses.

| Route | Owner and evidence | Cases |
|---|---|---|
| GET tenants/{tenant}/access?page=1&history_page=1 | PlatformAccessQuery returns a review version, tenant and shop public IDs, statuses, access message, as_of UTC, up to 20 lifecycle changes, 20 devices, generation and check evidence. No full Audit records or business transactions. | 01–03, 10, 14–16 |
| POST tenants/{tenant}/{suspend,reactivate,close} | PlatformLifecycleService appends tenant.suspend, tenant.reactivate or tenant.close and publishes the Tenant change. | 04–09, 13 |
| POST shops/{shop}/{deactivate,reactivate} | Same service appends shop.deactivate or shop.reactivate and publishes the Shop change. | 05–09, 13 |
| POST tenants/{tenant}/devices/{device}/revoke | DeviceService appends device.revoked with a Platform actor and publishes a registered_device refresh. | 10–13 |

The JSON body includes tenant_public_id, version from the GET response, confirmed as boolean true and reason (1–500 trimmed characters). Device requests also require expected_updated_at from the selected device. Reject unsupported fields. Invalid input returns 422, missing resources 404, invalid transitions or stale versions 409. Unavailable device setup produces a null inventory and blocks device writes. Unknown responses require a new read. GET is an operational snapshot, not a lock. Commands check current state under lock.
