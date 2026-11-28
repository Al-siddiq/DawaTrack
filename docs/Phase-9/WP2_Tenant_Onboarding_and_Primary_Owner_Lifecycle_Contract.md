# Phase 9 WP2 — Detailed Implementation Contract

**Package:** WP2 — Tenant Onboarding and Primary Owner Lifecycle  
**Status:** Prepared for Owner review; implementation has not started.  
**Dependency:** WP1 — Owner-accepted on 28 November 2026.  
**Implementation branch:** `docs/phase-9-strategic-implementation-plan`  
**Cumulative PR:** #61, open against `main`.  
**Scope authority:** Approved Phase 9 Strategic Implementation Plan, §5 WP2; Technical Blueprint; Database/Schema Design v1.1; Phase 1 onboarding and identity contracts; security and Audit foundations.

## 1. Objective

Make Tenant onboarding, Primary Owner invitation/acceptance, credential recovery and reassignment operable through the Platform Admin console. Reuse the existing TenantShop, Identity, Subscription, BrandingDomain, Shield, Audit and Sync foundations. No duplicate identity, Tenant, Shop, subscription or Admin business store is introduced.

## 2. Key design decision: pending onboarding is not active onboarding

The Phase 1 schema already supports the required pending states. WP2 will use them instead of marking a Tenant active before the incoming Owner has proved control of the email identity.

### Initial onboarding state

The initial Admin transaction creates the complete, internally consistent pending graph:

- Tenant: `ONBOARDING`.
- Shop: `INACTIVE`.
- Primary Owner membership: `INVITED`.
- Shield User: active identity, with a cryptographically random initial password that is never returned, displayed, emailed or logged; Shield forced-password-reset is requested.
- Branding and platform subdomain: created/reserved through the existing onboarding boundary; no Shop access is granted while Tenant/Shop are pending.
- Trial: not started yet.
- Audit: Owner creation/invitation evidence, with reason.
- Change publication: Tenant, Shop, invited membership, branding and domain evidence, inside the transaction.

The Admin UI must say **Invitation pending**, not “Tenant activated”. A Tenant is not ACTIVE until the invitation is accepted and the activation transaction commits.

### Owner sign-in and proof of control

Use the pinned Shield 1.4.1 native Magic Link login, not a custom token store:
- The existing Shield `login/magic-link` route is registered by the current auth routes.
- The Owner enters the invited email and receives Shield's one-time sign-in link.
- The pinned Shield MagicLinkController currently returns an invalid-email response for unknown accounts, even though DawaTrack's form copy promises a non-disclosing response. WP2 must wrap/override the request result so known and unknown emails receive the same outward response and timing class; delivery errors must not reveal whether an account exists.
- DawaTrack's `PlatformAdminEmail2FA` action is conditional on the `platform_admin` group; ordinary Owners do not inherit Platform MFA.
- For a newly created Owner, Shield forced-password-reset remains active. The existing custom PasswordChangeController currently requires the current password; WP2 will allow the current-password field to be omitted only when Shield's short-lived `magicLogin` session marker proves a just-completed Magic Link login. Password change still uses Shield password hashing, Audit, commit, session revocation and logout.
- For an existing invited Shield identity, the Owner signs in using their existing password or native Magic Link and accepts the invitation from the authenticated invitation surface.
- The Platform Admin UI provides clear copyable sign-in instructions. WP2 does not expose or email raw passwords and does not create a parallel invitation-token table.

If the pinned Shield marker, Magic Link availability, or forced-reset behavior differs in the local runtime, stop and resolve that integration before enabling invitations. Do not invent a substitute credential protocol.

## 3. Workstream A — guided Tenant/Shop onboarding

### A1. Readiness and progress

Provide a server-derived preflight/readiness response for the Admin form. It reports only approved readiness facts:
- exactly one active Sync Generation;
- active Trial plan available;
- platform subdomain policy and availability;
- Shield Magic Link enabled and the configured email transport is present;
- Owner email identity classification needed for safe invite (new identity or existing eligible identity).

Readiness must not claim that SMTP delivery works merely because configuration values exist. The actual one-time link delivery and failure behavior must be verified through the real local mail transport.

Preflight is advisory; the owning transaction repeats every check under the existing global identity/membership advisory lock. The UI distinguishes Ready, Blocked and Not checked. It must not infer activation from a successful preflight.

### A2. Atomic pending graph

Extend `OnboardingService`; do not replace it with a controller workflow or multiple independent writes. Preserve:
- global lock acquisition check and guaranteed release;
- one-Shop invariant;
- active Sync Generation and active Trial plan prerequisites;
- Tenant/Shop/identity/branding/domain graph in one transaction;
- Audit and ChangeSequence in that same transaction;
- rollback on every failure.

Remove the Admin-supplied Owner password. Create a new Shield User with an unknown random initial password and force reset, or identify an existing eligible Shield User. Existing-user eligibility is rechecked under lock:
- Shield user must be active;
- must not belong to `platform_admin`;
- must have no other ACTIVE Tenant membership;
- must not already have an incompatible membership in this Tenant;
- an existing deactivated PRIMARY_OWNER membership in this same Tenant may be reused as INVITED;
- an existing STAFF membership is not silently promoted.

The membership is INVITED and the Tenant remains ONBOARDING until acceptance. The initial 30-day Trial begins on acceptance, not invitation creation.

### A3. Interrupted-onboarding resolution

The existing transaction is atomic; there is no legitimate partial Tenant graph to “resume” by inserting missing rows. WP2 will not add a draft table or repair partially committed graphs by direct SQL.

Add a safe Admin resolution path for an uncertain response:
- resolve using the exact Owner email and reserved platform hostname together;
- return a Tenant result only when the same Tenant has the matching Owner membership and Shop domain and its onboarding graph is internally consistent;
- otherwise return a non-disclosing unresolved/conflict state;
- never create another Tenant during resolution;
- retry the original create only after the Admin has established that no matching committed graph exists.

The create transaction remains the only graph writer.

## 4. Workstream B — invitation acceptance and activation

Add an authenticated invitation query and acceptance operation outside ShopContext. An invited identity has no active ShopContext yet.

Proposed transport:
- `GET /api/v1/identity/owner-invitations` — current authenticated user's pending Primary Owner invitations only.
- `POST /api/v1/identity/owner-invitations/{membershipPublicId}/accept` — accepts only an INVITED PRIMARY_OWNER membership whose user_id equals the authenticated Shield user.

The query must not accept a Tenant ID from the browser. Resolve invitation by authenticated user ID plus membership public UUID.

Acceptance transaction:
1. Acquire and verify the same `dawatrack:identity-membership` advisory lock used by onboarding and Staff lifecycle.
2. Begin transaction; lock Tenant and target membership rows in deterministic order.
3. Recheck authenticated Shield identity, active user, not Platform Admin, invitation state, same-Tenant uniqueness, membership invariant, Tenant state, Shop state and current Owner state.
4. For initial onboarding: require Tenant ONBOARDING, no active Primary Owner, one Shop in INACTIVE state, one verified/reserved platform domain and active Trial plan. Activate the invited membership, Tenant and Shop atomically; activate the reserved platform subdomain through the existing owning domain transition if the existing resolution contract requires it; create the initial 30-day Trial through a narrow SubscriptionService transaction participant; append Audit; publish all required changes; commit.
5. For reassignment: require the invitation's recorded expected-current-Owner public ID to still match the active Owner. Deactivate the previous Owner membership first, activate the invited Owner second, append the reasoned reassignment Audit, publish both membership changes and commit. Tenant/Shop lifecycle state and subscription remain unchanged.
6. After commit, revoke the former Owner's sessions and ensure remember-login/magic-link credentials have been invalidated inside the transaction.

The database's generated `primary_owner_guard` remains the final at-most-one-active-Owner constraint. If the active Owner state is missing, duplicated, stale or inconsistent, fail closed; do not silently repair it.

## 5. Workstream C — Primary Owner reassignment

Platform Admin initiates a pending Owner invitation against a Tenant public UUID.

Proposed transport:
- `GET /api/v1/platform/operations/tenants/{tenantPublicId}/owner` — safe Owner and invitation summary; permission `platform.tenants`.
- `POST /api/v1/platform/operations/tenants/{tenantPublicId}/owner-invitations` — create a pending Owner invitation; permission `platform.tenants`.
- Existing Tenant detail remains a safe summary; add only necessary onboarding/Owner progress fields under the correct permission boundary.

Request includes new Owner name/email, reason and expected current Owner membership public UUID. The expected value is a stale-write guard, not authority.

Rules:
- Tenant must not be CLOSED.
- A current active Primary Owner must exist for reassignment; initial onboarding uses the separate onboarding path.
- Existing Shield identities are eligible only if active, not Platform Admin and free of any ACTIVE Tenant membership.
- Existing STAFF membership is not promoted to Owner.
- The former Owner remains active until the invited Owner accepts.
- The new Owner invitation is `INVITED`; it does not occupy the generated active-owner guard.
- The invitation Audit stores the expected current Owner public UUID. If that Owner changes before acceptance, the invite is stale and acceptance is refused; Admin must issue a new invitation.
- Multiple invitations may exist, but only one can win the expected-owner compare-and-swap. Concurrent acceptance is serialized; later stale acceptance fails without partial state.
- CLOSED Tenant remains terminal.

## 6. Workstream D — Primary Owner credential recovery

Proposed transport:
- `POST /api/v1/platform/operations/tenants/{tenantPublicId}/owner/recovery` — permission `platform.tenants`.

Request requires the expected active Owner membership public UUID and a reason.

Inside the global identity/membership lock and transaction:
- re-resolve the active PRIMARY_OWNER under the Tenant;
- reject stale or missing Owner state;
- set Shield forced-password-reset through the pinned User entity;
- delete existing remember-login tokens and pending magic-link identities for the Owner;
- append `owner.credentials_reset` Audit with safe metadata only;
- commit.

After commit, call the existing UserSessionRevocationService. The Owner then requests a fresh Shield Magic Link and completes the forced password change. No password, recovery token, magic-link secret or session value is returned to the Platform Admin or stored in Audit.

The custom PasswordChangeController may bypass current-password re-entry only when the short-lived Shield `magicLogin` marker is present. Ordinary password changes retain current-password verification. On success, clear the marker, persist the new password through Shield, clear force-reset, append `identity.password_changed`, revoke old sessions and log out.

## 7. Workstream E — Owner detail and progress UI

Admin Tenant detail should show:
- onboarding state: Pending Owner acceptance, Complete/Active, Blocked or Inconsistent;
- Tenant and Shop status;
- current active Primary Owner name/email and membership status, where authorized;
- pending invitation(s), intended Owner identity, created time and expected-current-Owner binding;
- branding/domain prerequisite state;
- Trial state (not started while invitation is pending; period and expiry after acceptance);
- recovery/reassignment actions only when permission and current state allow them.

The Owner invitation acceptance surface must be reachable after authentication but before ShopContext exists. It lists only invitations belonging to the signed-in user, displays the Tenant/Shop name and asks for explicit confirmation. It must not create a synthetic membership before acceptance.

Preserve the existing Admin stepper, field validation, loading/error/empty/offline states, accessible focus behavior and responsive Bootstrap components. Do not add dead buttons or placeholder progress.

## 8. Backend invariants and transaction ordering

- Global lock name remains exactly `dawatrack:identity-membership`; check acquisition and release in `finally`.
- Lock order: global identity/membership advisory lock → Tenant row → membership rows → Shield User/identity rows and required module locks; do not acquire new business locks after ChangeSequenceService locks the active generation.
- For reassignment: old Owner deactivation precedes new Owner activation inside one transaction; rollback restores the old Owner if any step, Audit or change publication fails.
- For initial activation: Tenant, Shop, membership, Trial period/event, Audit and ChangeSequence commit together.
- Cache session revocation occurs only after commit. DB remember-token and magic-link invalidation occurs inside the transaction.
- If cache revocation fails after membership commit, former Owner has no active Tenant membership and all Shop routes must still deny; report the revocation failure and require safe retry/verification. Do not pretend all sessions were invalidated.
- No direct SQL repair path, no second identity provider, no duplicate Shop, no mutable entitlement, no new queue/outbox or Phase 10 behavior.

## 9. Module and API ownership

| Responsibility | Owner |
|---|---|
| Pending Tenant/Shop onboarding and activation orchestration | TenantShop |
| Membership invariant and invited membership operations | Identity |
| Initial Trial creation participant | Subscription |
| Domain lifecycle/activation | BrandingDomain |
| Platform DTO/read query | Platform |
| Audit vocabulary, reason and immutable append | Audit |
| Change publication | Sync |
| HTTP transport | Controllers/Api |
| Admin and invitation UI | resources frontend; generated public assets are synchronized output |

Existing permissions only:
- `platform.onboard` for onboarding readiness/create and onboarding resolution.
- `platform.tenants` for Owner detail, invitation/reassignment and recovery.
- `platform.access` remains the broad safe Tenant directory/dashboard permission.
No new broad Platform permission is introduced. All protected Admin routes retain the Platform Admin filter and recent-MFA requirement.

## 10. Audit vocabulary

Existing `owner.created` and `tenant.onboarded` remain. Add only the required typed codes after Owner approval:
- `owner.invited`
- `owner.invitation_accepted`
- `owner.reassigned`
- `owner.credentials_reset`

All require a reason. Metadata may include membership public UUIDs, role/status before and after, expected current Owner public UUID, and boolean access-invalidation state. Never include password, hash, MFA, magic-link, recovery token, cookie, session ID or request body.

Audit resource types remain existing `tenant` and `tenant_membership`. Use Platform actor for Admin actions and the newly active Tenant Owner actor for invitation acceptance only after the membership has been activated inside the same transaction and before commit.

## 11. Schema and migration decision

**No new database table or migration is proposed.** The existing schema already supports:
- Tenant ONBOARDING;
- Shop INACTIVE;
- membership INVITED;
- one active Primary Owner guard;
- one membership per Tenant/User;
- existing Shield identities and remember tokens;
- existing immutable subscriptions/events, Audit and Sync changes.

A schema/index change is out of scope unless query measurement proves it necessary and the Owner separately approves a paired CI4 migration, raw SQL script, schema/register note and rollback/rehearsal plan.

## 12. Manual verification plan

The detailed acceptance register will be completed before implementation. At minimum it must cover:

1. Onboarding readiness with active/missing/multiple Sync Generation.
2. Active/missing Trial plan.
3. Valid/invalid/reserved hostname.
4. New Shield email versus existing eligible identity.
5. Existing Platform Admin, inactive identity and active membership conflict.
6. Initial graph state is Tenant ONBOARDING, Shop INACTIVE, Owner INVITED, no Trial and no active Shop access.
7. Shield Magic Link request and actual email delivery through the configured transport; known and unknown email responses are indistinguishable and do not reveal account existence.
8. Email transport failure returns a generic response, writes safe diagnostics only, and does not reveal whether the target account exists.
8. New Owner magic-link login, forced reset without current password only with the verified magicLogin marker.
9. Normal password change still requires current password.
10. Invitation list is limited to authenticated user.
11. Wrong user, wrong membership UUID, malformed UUID and foreign Tenant invitation are non-disclosing.
12. Initial invitation acceptance activates Tenant/Shop/Owner and starts exactly one 30-day Trial.
13. Failure after each write/Audit/change stage rolls back the complete graph.
14. Repeated acceptance is a no-op conflict and writes no duplicate Audit or Trial.
15. Lost onboarding response can be safely resolved without creating a second Tenant.
16. Existing Owner remains active while reassignment is pending.
17. Reassignment acceptance deactivates former Owner and activates new Owner atomically.
18. Former Owner remember tokens, magic links and sessions are invalidated; Shop requests are denied.
19. Concurrent invitations/acceptance; only one current-owner expectation succeeds.
20. Stale expected Owner, changed Owner, missing/multiple active Owner and CLOSED Tenant fail closed.
21. Owner recovery forces password reset, invalidates prior recovery links and sessions, and never returns a password.
22. Cache revocation failure is surfaced; membership authority still denies the former Owner.
23. Audit failure rolls back every corresponding identity/Tenant mutation.
24. ChangeSequence failure rolls back every corresponding mutation.
25. Audit metadata contains no secrets and uses correct Platform/Tenant actor.
26. No internal numeric IDs or credential material in response DTOs.
27. No new schema/table/permission and no Phase 10 transport.
28. Existing Add Shop, Plans, Tenant detail, Domains, Activity, support Audit and Shop Owner/Staff workflows remain intact.
29. Responsive 320/360/390 phone, tablet, desktop, keyboard-only and 200% zoom.
30. No authenticated Admin or Owner invitation data persisted in localStorage/sessionStorage/IndexedDB.

Each case must record actual environment, fixture, steps, expected/observed outcome, evidence reference and reviewer. Do not mark unexecuted cases PASS.

## 13. Engineering checks

- PHP syntax for every changed PHP file.
- Existing npm install/build process; parser checks are not a substitute for build.
- Generated JavaScript/Sass parity.
- Route list and filters; verify no ShopContext bypass or accidental public route.
- Shield 1.4.1 Magic Link, `magicLogin` tempdata, force-reset and PasswordChangeController behavior.
- MySQL 8.4 disposable database: initial state, transaction rollback at every failure point, duplicate attempts, lock contention, concurrent reassignment and acceptance.
- Query plans for Owner and invitation projections; no unbounded or N+1 queries.
- Security tests for IDOR/BOLA, user enumeration, Platform Admin/Tenant identity boundary, stale Owner, cache revocation and credential leakage.
- Browser verification on the local XAMPP app.

No CI/runtime pass may be claimed unless actually executed.

## 14. WP2 Definition of Done

- Admin can create a pending Tenant/Shop/Owner invitation through the existing onboarding route.
- Tenant is not ACTIVE and Shop is not ACTIVE until the invited Owner proves control and accepts.
- The first Trial starts at acceptance, not invitation creation.
- Existing Shield identities can be invited only when eligible; no account takeover or cross-Tenant active membership.
- Owner can use Shield Magic Link and forced reset without Admin seeing a password.
- Platform Admin can inspect onboarding/Owner state, recover an Owner account and initiate safe reassignment.
- Former Owner loses membership and sessions after successful reassignment.
- Every mutation has required reason, Audit, ChangeSequence and atomic rollback.
- No new schema/table, broad permission, duplicate module, raw password or Phase 10 feature.
- Existing workflows remain functional.
- Engineering checks and Owner manual verification are recorded.
- No unresolved critical/high identity, authority, transaction or credential defect.
- Owner explicitly accepts WP2 before WP3.

## 15. Authorization boundary

This is the detailed WP2 implementation contract prepared after the Owner authorized beginning WP2. **No WP2 code has been changed yet.** Review and approval of this contract is the next gate. Implementation begins only after the Owner approves the proposed pending-invitation/acceptance model, Shield Magic Link recovery behavior and transaction boundaries.
