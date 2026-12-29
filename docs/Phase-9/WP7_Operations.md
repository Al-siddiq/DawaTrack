# Phase 9 WP7 — integration and operating procedures

[WP6 acceptance](../acceptance/2026-12-28-phase-09-wp6-owner-acceptance.md) | [Verification and closure](WP7_Manual_Verification.md)

## Access and API review

Use a named Platform Admin account at /platform-admin/login, complete MFA and check the selected Tenant and Shop against the request. Use separate browser profiles for Shop work. On denial stop, check grants and complete step-up through the Admin sign-in flow. Never share accounts or use support to perform Shop work.

In app/Config/Routes.php the 27 platform API declarations use PlatformAdminFilter, which checks identity, group, route permission and recent MFA. The shell requires platform.access. Login and the identity-only MFA routes bootstrap this flow. Permissions below omit the platform. prefix.

| Routes | Required permission |
|---|---|
| Dashboard, directory, Tenant detail | access |
| Onboarding check and create | onboard |
| Domain list, branding, TLS, activation, primary, deactivation and fallback | domains |
| Owner invitation, recovery and reassignment, access review, Device revoke, Tenant and Shop transitions | tenants |
| Subscription state, preview and apply | subscriptions |
| Platform Audit list and detail | audit |
| Support query, detail and exit | audit_support |

Config/Filters.php applies global CSRF and sensitiveThrottle to platform API paths. Keep the current CSRF header on POST. SecurityHeadersFilter now explicitly sets private no-store on platform API responses passing through it. Check early denials and proxy headers separately. Disable reverse proxy caching for Admin and authenticated APIs.

SensitiveRateLimitFilter now shares 60 GET/HEAD requests per minute across ordinary platform resources per identity (IP fallback). This initial budget is an engineering choice pending traffic evidence. Existing platform writes normally use 20 per minute per path. Audit uses 30 per minute with a separate support exit bucket. Observe Retry-After on 429. For an uncertain write, reload authoritative state and check Audit before repeating anything.

## Operating decisions

- Onboarding and Owner access. Search first, check identity and host, submit once. If delivery fails find the pending Tenant and resend. Confirm the intended recipient independently before recovery or reassignment. Check both accounts after acceptance. The Admin app now clears all transfer fields on context change and ignores superseded detail responses.
- Plans. Compare current and scheduled dates and Staff counts, preview, then confirm the same terms. On a stale review repeat the preview. Resolve excess Staff with the Owner. Retain all historical periods and payment references without card data.
- Domains. Verify control and certificate externally before recording TLS readiness. Check the platform fallback before switching primary. Test both hosts. If routing fails use the healthy fallback and escalate certificate or DNS errors.
- Access and Devices. Review Tenant and Shop separately. Use suspension for temporary restrictions. Treat closure as permanent. Identify the exact Device before revocation and check retained history and failed proof afterwards.
- Support. Record a specific reason for one Tenant and Shop. Check the visible target and expiry, inspect only necessary records, then explicitly exit. Confirm exit before leaving. If uncertain, sign out and escalate with UTC, request ID, public target IDs and redacted evidence. Exclude tokens, links, cookies and raw customer data.

## Release rehearsal and recovery

Use an isolated restored prior-phase database, matching MySQL version, separate Admin and Shop hosts, trusted HTTPS, correct base URL, working session and throttle storage, MFA, a mail sink and restricted logs. Back up database, uploads and protected configuration together. Record revision and verify restoration in isolation. Compare migration status before and after rehearsal. WP7 adds no migration. Build with npm run build and deploy matched PHP and assets together only after approval. Retest Shop dashboard and reports because the build restored missing generated components. On failure stop writes, preserve evidence and revert the matched release. Reconcile later writes before any approved data restore.

## Engineering evidence and limits

PHPUnit passed 42 tests with 203 assertions. Filter lint and all eight existing Phase 8 and 9 UI scripts passed after correcting the Phase 8 sales mount assertion to check SalesReportsPanel and its permissions while retaining original wording checks. A repeat build produced no additional asset changes. An isolated reversed-response exercise kept Tenant B selected after A replied late. A filter invocation returned no-store, private for the dashboard. The local throttle invocation stopped at missing SQLite db_settings. Live limits, MySQL plans, write atomicity, concurrent sessions, browser layouts and deployment checks require the register. These checks establish no performance baseline. The Owner subsequently confirmed integration verification and [accepted Phase 9](../acceptance/2026-12-28-phase-09-owner-closure.md).
