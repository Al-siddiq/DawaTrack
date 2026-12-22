# Phase 2 Audit access operations

## Authority diagnostics

Owner requests must resolve an active Primary Owner membership through the current verified Shop hostname. Staff denial is expected. Platform routes require the `platform_admin` group, the route-specific `platform.audit` or `platform.audit_support` permission, and a Platform MFA timestamp no older than 15 minutes.

Normal Platform Audit intentionally returns only platform-scoped evidence. Tenant/Shop evidence is available only through the explicit support POST workflow. Support evidence is action `support.audit_accessed`, category `SUPPORT`, resource `support_audit_scope`, and contains a bounded reason and public target identifiers. It emits no `sync_changes` row.

## Incident checks

Use the API response/header request UUID to correlate safe application logs and the Audit event. Do not log filters containing reasons or event metadata. For suspected scope leakage, verify both list and detail with a foreign event/cursor/correlation; responses must be empty, invalid, or not found without disclosing existence. A support evidence failure must prevent all target results.

Audit is append-only. There are no application update/delete routes. Production runtime grants must continue to deny `UPDATE` and `DELETE` on `audit_events`.

## Pagination and throttling

The API orders by occurrence time and internal tie-break ID, but cursors expose only occurrence time and public UUID. A malformed, foreign-scope, or unavailable cursor is rejected. Owner Audit is limited to 60 requests/minute and Platform Audit/support to 30 requests/minute per authenticated identity, with one bucket per surface so changing guessed event UUIDs cannot bypass the limit.

## Phase 9 WP6 — investigating a shop

Open Activity in Platform Administration. Admin activity covers Platform records only. To investigate a shop choose the support option, search for the business, verify the shop reference, enter a reason without personal details or secrets and confirm. Check the banner for the signed-in administrator, target and remaining time. Use the event details to follow the same request, record, actor or related event. Exit support before leaving. If the server cannot confirm exit, retry or sign out. A new support review replaces the previous one in the same session.

The read bucket remains 30 requests per minute per identity. Exit uses a separate bucket so a throttled search can still be closed. Each accepted Platform or support query attempt requires a restricted operational trace in writable/logs/log-YYYY-MM-DD.audit-reads.log. Keep that directory private, writable by the runtime identity and covered by operational rotation. Files request mode 0600. The trace records operation, request ID and pseudonymous actor and entry references, never raw filters, reasons or continuation values. Match entry by the SHA-256 digest of the committed entry event's public UUID. The trace records attempted access, not proof that the browser received the response. If the trace cannot be written, reads fail closed. Check disk space, permissions and request ID. Never disable the evidence requirement.

Deploy controller, service and built frontend together. The former event-UUID-only flow cannot resume after upgrade. Start a new review. No migration, new group, grant, transport or background task is required.
