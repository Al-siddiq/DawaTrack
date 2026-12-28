# WP6 — Support context and Platform Audit

Owner authorised implementation after accepting WP5. Baseline main 5509dc06. P9-15, P9-16 and P9-23 apply.

| Source and gap | Contract |
|---|---|
| AuditController and SupportAuditAccessService accepted a public event UUID until expiry, with no exit revocation | Require the matching short-lived reference in the current authenticated session. Bind to the operator, exact Tenant and Shop, original purpose and current MFA deadline. Replacement or exit invalidates the previous reference. Never infer authority from session state alone. |
| AuditQueryService shared the Owner detail mapper with support | Keep Platform scope free of Tenant events. Show diagnostic references, action, time, actor and scoped links. Exclude arbitrary metadata, reasons, operation IDs and storage fields from diagnostic events. Preserve Owner output. |
| AuditPanel held scope until unmount | Explicit selection and reason, visible read-only scope and operator, countdown, server exit, expiry and late-response guards. Clear filters on scope changes. |
| Phase 2 WP3 and docs/audit-contract.md | Commit support.audit_accessed before results. One event per entry. Correlate reads in restricted logs without appending routine read events or sync changes. |

Reuse existing Platform MFA and route permissions. No impersonation, Tenant writes, schema or permission changes. Manual acceptance follows implementation.

## HTTP contract and evidence

All paths are relative to /api/v1/platform/audit-events. PlatformAdminFilter checks the Platform group, the specific permission and recent MFA. Support uses the existing authenticated session, CSRF-protected POST and no-store responses. The support reference alone cannot open a review.

| Operation | Permission and input | Output and verification |
|---|---|---|
| GET collection and GET /{event} | platform.audit, AuditQuery filters or public event UUID | Platform-only records. Cases 01–03, 10–11 |
| POST /support/query, first call | platform.audit_support, tenant_public_id, shop_public_id, reason, optional filters object | Committed support.audit_accessed, operator and selected names/references, purpose, access_id, expires_at, remaining_seconds, events and next_cursor. Cases 04–07 |
| POST /support/query, continuation | access_id and optional filters only | Original account and scope, same deadline. Cases 08–12 |
| POST /support/events/{event} | access_id only | One scoped event and at most ten related events. Cases 09–11 |
| POST /support/exit | access_id only | Idempotent removal of the matching reference. An old tab cannot close a newer review. Cases 12–16 |

Filters include from/to UTC dates, category, action, actor, resource_type, resource_public_id, correlation_id, page_size and cursor. Maximum page size 50 and maximum paired date span 366 days. Tenant selection occurs only at explicit support entry. Platform results never broaden into Tenant records when filtering. A Tenant-wide event is visible alongside the selected Shop. Actor, time, action, category, record and request references support investigation. Admin views omit raw reasons, private change content and operation identifiers. The current support purpose is fixed to AUDIT_DIAGNOSTIC_READ. No business command consumes a support reference.

An active review requires both the original committed evidence and matching session reference. The session keeps only actor, reference and deadline. New entry replaces the prior binding. The expiry is the earlier of the original MFA deadline and 15 minutes after entry. The browser keeps results in component memory, discards old responses, and clears results on exit, expiry, permission loss or unmount. A failed explicit exit offers retry. Closing a tab sends a best-effort exit. Server expiry remains authoritative if the network fails.
