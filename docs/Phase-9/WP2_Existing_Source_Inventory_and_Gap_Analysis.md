# Phase 9 WP2 — Existing Source Inventory and Gap Analysis

**Package:** WP2 — Tenant Onboarding and Primary Owner Lifecycle  
**Inspection ref:** `docs/phase-9-strategic-implementation-plan`  
**Inspected head:** `c5ecf0df2204b343315ee601b9a7fffdf2c52dd2`  
**Base `main`:** `2972f80bbc0d94c6a9e7c8e5b5756e378d4039e6`  
**Cumulative PR:** #61, open and not merged  
**Purpose:** Source inventory and gap analysis only; not implementation evidence.

## 1. Current architecture and authority

| Concern | Existing owner/source | Observed behavior | WP2 disposition |
|---|---|---|---|
| Platform Admin identity and step-up | `PlatformAdminFilter`, `PlatformAdminIdentityFilter`, `PlatformMfaService`, `PlatformAdminEmail2FA`, Shield 1.4.1 | Separate `platform_admin` group; recent MFA is established only after successful Shield Email2FA verification for a Platform Admin | Reuse unchanged |
| Onboarding transport | `app/Controllers/Api/OnboardingController.php`; `POST /api/v1/platform/tenants` | Thin controller calls `Services::onboardingService()->onboard()`; route uses `platformAdmin:platform.onboard` | Preserve route and thin transport; extend response safely |
| Onboarding orchestration | `app/Modules/TenantShop/Application/OnboardingService.php` | One transaction creates Shield identity, Tenant, sole Shop, active Primary Owner membership, branding, platform domain, 30-day Trial/event, Audit and change publication. Global advisory lock is checked and released in `finally`. | Extend existing owner; do not create parallel onboarding service |
| Existing onboarding credentials | `OnboardingService::normalizeAndValidate()`, `createOwner()`; `resources/js/admin/app.js` | Admin supplies a required Owner password; Shield force-reset is requested. Password field is cleared after submission and not shown in review | Replace Admin-selected password with non-disclosed initial credential and Shield magic-link/forced-reset path, subject to contract |
| Tenant and Shop status schema | Phase 1 migration `2026-09-25-190100_CreatePhaseOneTenantShop.php` | Tenant supports ONBOARDING/ACTIVE/SUSPENDED/CLOSED; Shop supports ACTIVE/INACTIVE | Existing states support pending activation; no schema change proposed |
| Membership schema | Phase 1 migration `2026-09-25-190200_CreatePhaseOneMemberships.php` | PRIMARY_OWNER/STAFF; INVITED/ACTIVE/DEACTIVATED; generated unique guard enforces at most one active Primary Owner per Tenant; unique (tenant_id,user_id) | Reuse INVITED for pending Owner invitation and existing active guard for acceptance |
| Cross-Tenant active membership rule | `Modules/Identity/Application/MembershipInvariantService.php` | Rejects a user with another ACTIVE Tenant membership; supports excluding one membership | Reuse under the shared identity/membership lock; explicitly reject Platform Admin identities and recheck on acceptance |
| Existing Staff identity lifecycle | `Modules/Identity/Application/StaffService.php` | Staff creation/reset uses Shield; reset generates a one-time temporary password, requests force reset, deletes remember tokens and magic-link identities, writes Audit, commits, then revokes sessions | Reuse security lessons, not Staff-only target scope or raw temporary-password response |
| Session revocation | `app/Security/UserSessionRevocationService.php`; `SessionSecurityFilter.php` | Revocation timestamp is cached; requests reject sessions at/before the timestamp; absolute session lifetime is enforced | Reuse and verify cache-failure and post-commit behavior |
| Password reset route | `app/Controllers/Web/PasswordChangeController.php` | Current forced-reset page requires the current password; after commit it revokes sessions and logs out | Extend only to permit current-password bypass for a verified Shield magic-link session marker |
| Shield recovery | Composer lock pins Shield v1.4.1, commit `93c5f1f1481ced93ceb4071ffa3a08a9647a7c8b`; built-in magic-link route is registered by Shield routes | Magic-link login is a one-time email link; Shield documents a short-lived `magicLogin` session marker. DawaTrack login action applies Email2FA only to `platform_admin`. The pinned Shield MagicLinkController returns an invalid-email error when the account does not exist, despite DawaTrack's generic copy in the form view. | Reuse token/verification behavior, but wrap/override the request response to prevent account enumeration; no custom token table |
| Owner details | `Modules/Platform/Application/PlatformTenantDetailQuery.php` | Current detail returns only active Owner membership status; no Owner public membership identity/name/email or pending invitations | Extend safe detail projection and/or focused Owner query |
| Platform operations transport | `PlatformOperationsController.php`; `Routes.php` | Existing routes use `platform.access`, `platform.tenants`, `platform.onboard`, and `platform.subscriptions` | Reuse existing permissions; no broad permission |
| Platform Admin UI | `resources/js/admin/app.js`; `public/assets/js/admin/app.js` | Existing Add a shop 3-step form, Tenant directory/detail, plans, domains and activity; no Owner invitation/recovery/reassignment controls | Extend existing Admin workspace and generated public asset |
| Frontend API | `resources/js/api/phase-one.js`; public generated copy | Existing onboarding and Platform operations wrappers | Extend explicit wrappers; synchronize generated asset |
| Audit action vocabulary | `Modules/Audit/Domain/AuditAction.php` | Includes `owner.created` and `tenant.onboarded`; no Owner invited/reassigned/recovery actions | Add only the WP2-approved action codes |
| Audit policy and actor | `AuditService`, `AuditActor`, `AuditReasonPolicy`, `AuditMetadataPolicy`, `AuditResource` | Required reasons by default; metadata rejects credential/password/token keys; tenant_membership and tenant resources are approved | Reuse; no credential or recovery material in Audit |
| Change publication | `Modules/Sync/Application/ChangeSequenceService.php` | Requires caller transaction; publishes Tenant/Shop/membership/branding/domain/subscription resource changes | Publish last inside the owning transaction; no Phase 10 transport |
| Trial ownership | `Modules/Subscription/Application/SubscriptionService.php` | Current public create operations do not create an initial Trial; onboarding currently inserts initial Trial/event directly | Contract a narrow transaction-participant method in SubscriptionService; avoid a second subscription writer |
| Domain and branding ownership | `BrandingDomain/Application/DomainService.php`, `BrandingService.php`; existing OnboardingService bootstrap methods | Domain service owns lifecycle transitions; onboarding currently creates initial branding/domain rows as part of the Tenant graph | Preserve the existing initial bootstrap boundary; do not absorb WP4 domain management |

## 2. Existing onboarding transaction

The current `OnboardingService::onboard()` performs, in one transaction:

1. Normalize and validate business, Shop, domain, Owner and reason fields.
2. Acquire and verify `dawatrack:identity-membership`.
3. Verify exactly one active Sync Generation, active Trial plan, available hostname and unused Owner email.
4. Create a Shield User and request forced password reset.
5. Check the active-membership invariant.
6. Create Tenant as ACTIVE.
7. Create the one Shop as ACTIVE.
8. Create the PRIMARY_OWNER membership as ACTIVE.
9. Create default branding and a verified primary platform domain.
10. Create the 30-day Trial and CREATED subscription event.
11. Append `owner.created` and `tenant.onboarded` Audit evidence.
12. Publish Tenant, Shop, membership, branding, domain and subscription changes.
13. Commit; otherwise roll back; release advisory lock in `finally`.

This is a strong atomic base. The current implementation has no partial persisted onboarding state to resume. A failed transaction rolls back the graph; a committed transaction creates the complete active graph.

## 3. Confirmed gaps

1. The Owner is immediately ACTIVE before proving control of the email identity.
2. The Platform Admin supplies the Owner's initial password; there is no invitation acceptance step.
3. The Tenant is marked ACTIVE and Shop ACTIVE at initial graph creation, so the UI has no distinct pending-owner/activation state.
4. The 30-day Trial starts at Admin creation time, even if the Owner does not receive or use the credentials promptly.
5. The current onboarding service rejects every existing Shield email; it cannot identify and safely invite an existing unassigned user.
6. There is no pending Primary Owner invitation list or acceptance route for an authenticated invited identity.
7. There is no Platform Owner detail projection with safe public membership identity and account status.
8. There is no Platform Owner credential recovery action.
9. There is no Primary Owner reassignment/invitation service; StaffService is explicitly restricted to role STAFF and ShopContext.
10. There is no explicit idempotent resolution workflow for an Admin who loses the HTTP response after onboarding commits.
11. Audit vocabulary has `owner.created` but no owner.invited, owner.invitation_accepted, owner.reassigned or owner.credentials_reset codes.
12. PasswordChangeController requires current password even for a Shield magic-link session; this prevents a new Owner with a server-generated unknown password from completing the forced reset without a narrowly authorized magic-link exception.
13. The current Tenant detail query reports only active Owner membership status and cannot show pending invitation progress.
14. SubscriptionService has no initial-Trial transaction participant; current onboarding writes the initial subscription/event directly.

## 4. Existing constraints that must remain

- Shield 1.4.1 remains the identity and password store.
- The Platform Admin remains separate from Tenant membership.
- Exactly one Shop per Tenant remains a service invariant.
- At most one ACTIVE PRIMARY_OWNER per Tenant remains database-enforced; exactly one is required for an ACTIVE Tenant after onboarding completes.
- A Shield user may not hold simultaneous ACTIVE ordinary memberships in multiple Tenants.
- The existing `dawatrack:identity-membership` advisory lock is shared by onboarding and Staff membership operations.
- All Owner actions require reason, confirmation, Platform permission, recent MFA, atomic Audit and required change publication.
- Old Owner access is revoked only after the membership transition commits; remember-login and magic-link credentials are invalidated inside the database transaction.
- Tenant closure remains terminal; WP2 does not reopen a CLOSED Tenant.
- No new Owner credential store, password/email secret in Audit, impersonation, synthetic membership or Phase 10 work.
- No new database table or migration is proposed. The existing Tenant ONBOARDING, Shop INACTIVE and membership INVITED states are available.

## 5. WP2 implementation ownership

| Workstream | Owning module/files |
|---|---|
| Onboarding and Tenant activation orchestration | `Modules/TenantShop/Application/OnboardingService.php` and focused TenantShop Owner lifecycle service |
| Membership invariants and invitation acceptance | `Modules/Identity/Application/MembershipInvariantService.php` plus focused Identity membership operations |
| Initial Trial creation | `Modules/Subscription/Application/SubscriptionService.php` transaction participant |
| Session invalidation | `UserSessionRevocationService`, `SessionSecurityFilter`; existing Shield token rows |
| Safe Tenant/Owner projection | `Modules/Platform/Application/PlatformTenantDetailQuery.php` or focused Platform Owner query |
| API transport | `OnboardingController.php`, `PlatformOperationsController.php`, focused invitation controller |
| Platform authorization | Existing `platform.onboard` and `platform.tenants` route filters |
| Owner invitation acceptance surface | Authenticated identity/invitation route and a separate pre-Shop-context view/workspace |
| Admin UI | `resources/js/admin/app.js` and `resources/js/api/phase-one.js` |
| Generated output | Corresponding `public/assets/js` files |
| Audit | Audit action/reason vocabulary and AuditService |
| Change publication | Existing ChangeSequenceService inside the owning transaction |

## 6. Baseline and integration caution

The WP1 implementation is on the cumulative PR branch, which is 73 commits ahead of main at the time of inventory and remains unmerged. WP2 must continue from that branch, not recreate or cherry-pick WP1 files independently. Before each code change, fetch the current branch file and use its current blob SHA. Do not assume local XAMPP/MySQL, Composer or browser verification is available through the GitHub connector.
