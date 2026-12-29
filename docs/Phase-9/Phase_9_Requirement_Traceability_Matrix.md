# Phase 9 — Requirement Traceability Matrix

**Status:** WP1 and WP2 accepted. The Owner approved WP2 closure on 15 December 2026.
[Owner acceptance record](../acceptance/2026-12-15-phase-09-wp2-owner-acceptance.md)
**Baseline:** main at Phase 8 closure commit 2972f80bbc0d94c6a9e7c8e5b5756e378d4039e6.

## Reading this matrix

The governing source defines the requirement; existing paths record inspected source, not proof of runtime behavior. Disposition is Reuse/verify, Extend, Missing, or Out of scope. Update status only from observed evidence. A path is an implementation owner, not permission to bypass module boundaries.

## Requirement matrix

| ID | Requirement | Governing source | WP | Existing source | Disposition | Acceptance evidence |
|---|---|---|---|---|---|---|
| P9-01 | Separate online-only Platform Admin interface | Technical Blueprint §10; Roadmap Phase 9 | WP1 | AdminAuthController, admin view, resources/js/admin/app.js, workspace-registry.js | Reuse/extend | Separate shell/session; no Shop authority leakage; responsive checks |
| P9-02 | Shield platform identity, permission and recent MFA on every protected request | Technical Blueprint; security foundation | WP1, WP7 | PlatformAdminFilter, PlatformAdminIdentityFilter, PlatformMfaService, AuthGroups.php, Routes.php | Reuse/verify; historical MFA concern needs proof | Anonymous/non-platform/missing-permission/stale-MFA denied; successful factor required |
| P9-03 | Platform dashboard with Tenant, Shop, entitlement, suspended Tenant, platform Admin, Device and sync-foundation metrics | Technical Blueprint §10.2; Roadmap Phase 9 | WP1 | No dedicated dashboard endpoint/page found; underlying tables exist | Missing | Reconcile metrics against authoritative fixtures and definitions |
| P9-04 | Dashboard excludes Shop Sales, Cash, Debt, Stock valuation and Profit analytics | Technical Blueprint §10.2 | WP1, WP7 | No dashboard exists | Required negative boundary | API payload/UI inspection; forbidden aggregates absent |
| P9-05 | Tenant search, filters, bounded pagination and detail | Roadmap Phase 9; Technical Blueprint §10.4 | WP1 | GET platform/operations/tenants; PlatformOperationsController::tenants(); Admin Shops workspace | Extend; current endpoint unbounded/N+1 | Server-side search/filter/page; stable order; bounded query count |
| P9-06 | Shop registration and onboarding progress | Technical Blueprint §10.3; Phase 1 onboarding | WP2 | OnboardingService, OnboardingController, POST platform/tenants, Admin onboarding form | Owner accepted WP2 | Atomic one-Shop graph, Owner, Trial, branding/domain, Audit and change publication |
| P9-07 | Primary Owner creation during onboarding | Technical Blueprint §10.3; Database Design §14 | WP2 | OnboardingService::onboard()/createOwner() | Owner accepted WP2 | One active Owner; identity and forced reset behavior; no secret leakage |
| P9-08 | Primary Owner recovery and reassignment | Roadmap Phase 9; Technical Blueprint §10.4 | WP2 | OwnerInvitationService, OwnerLifecycleService and OwnerActivationController | Owner accepted WP2 | Serialized invariant, old session invalidation, recovery, Audit and rollback |
| P9-09 | Activation, renewal, upgrade, downgrade and Trial extension | Database Design §13; Phase 1 subscription ops | WP3 | SubscriptionService, SubscriptionQuery, Platform operations API and Admin Plans | Reuse/verify | Immutable half-open periods/events, reason, Audit, change publication, overlap and Staff-cap refusal |
| P9-10 | Expiry recording and visibility | Phase 1 subscription ops; Roadmap Phase 9 | WP3 | RecordSubscriptionExpiries Spark command; SubscriptionQuery | Reuse/verify | Repeat-safe expiry event; no entitlement mutation |
| P9-11 | Tenant/Shop suspend, reactivate and close | Roadmap Phase 9; Phase 1 lifecycle ops | WP5 | PlatformLifecycleService, Platform operations routes/UI | Owner accepted WP5 | Valid transitions; CLOSED terminal; AccessGate and cross-host effects; atomic evidence |
| P9-12 | Branding/domain inventory and lifecycle | Roadmap Phase 9; Technical Blueprint; Database Design §14 | WP4 | BrandingService, DomainService, BrandResolver, HostnamePolicy, PlatformDomainController | Owner accepted WP4 | Ownership challenge, TLS, activation, primary/fallback; hostname never grants authority |
| P9-13 | Platform Device inventory/revocation | Roadmap Phase 9; Phase 7 Device ops | WP5 | DeviceService, DeviceQuery, DeviceController and Shop UI; PlatformAccessQuery and PlatformAccessPanel | Owner accepted WP5 | Bounded safe inventory; reasoned revoke; proof invalidation; history retained |
| P9-14 | Sync/readiness diagnostic entry point | Roadmap Phase 9; Technical Blueprint; Phase 7 Device ops | WP1/WP5 | sync_generations, Phase 2 change publication, Phase 7 Device acknowledgement foundation | Owner accepted WP5 server evidence | Show only supported evidence; no invented sync-health claims; Phase 10 excluded |
| P9-15 | Explicit reasoned read-only support context | Technical Blueprint §10.5; security foundation; Phase 2 Audit ops | WP6 | SupportAuditAccessService, AuditController support routes, AuditPanel | WP6 review | Explicit target/reason, same-Admin 15-minute continuation, evidence before results, no impersonation |
| P9-16 | Platform Audit list/detail | Technical Blueprint §10.4; Phase 2 Audit ops | WP6 | AuditQueryService, AuditQuery, AuditController and AuditPanel | WP6 review | Platform-only scope, bounded cursor, redacted DTOs, non-enumerating detail |
| P9-17 | Audit every sensitive Admin mutation atomically | Roadmap Phase 1 Audit requirements; Audit contract | WP2–WP7 | AuditService and domain services | Reuse/verify per mutation | Failure rollback leaves no partial business/Audit/change state |
| P9-18 | Dashboard/directory query bounds and performance | Roadmap Phase 9; Database Design | WP1, WP7 | Current Tenant endpoint loads all rows and performs per-Tenant ID/subscription/staff queries | Defect to correct | Max page size; no N+1; reviewed EXPLAIN/query counts |
| P9-19 | Responsive Admin actions on phone/tablet/desktop | Roadmap Phase 9 responsive requirements | WP1–WP7 | Existing Admin workspace and shared UI components | Extend/verify | Manual critical-flow checks on all form factors |
| P9-20 | Online-only Admin; no authenticated offline cache | Technical Blueprint §10; Roadmap Phase 9 | WP1, WP7 | Admin uses API and navigator.onLine | Preserve/verify | Offline requests fail safely; no Admin data persisted for offline |
| P9-21 | No duplicate Admin business tables | Database Design §14; module map | All | Existing authoritative Tenant/Shop/identity/subscription/domain/device/Audit tables | Hard constraint | Schema diff and code review |
| P9-22 | Platform Admin has no synthetic Tenant membership or Shop operating authority | Technical Blueprint §§2.6, 10; security foundation | All | Shield platform group; Audit actor separation | Hard constraint | Cross-boundary negative tests |
| P9-23 | No silent impersonation | Technical Blueprint §10.5; Phase 2 support ops | WP6, WP7 | Support Audit scope, not impersonation | Hard constraint | No impersonated identity/session or hidden membership |
| P9-24 | Phase 10 transport/provision/cursor/receipt/outbox/conflict/generation recovery excluded | Roadmap Phase 9/10; Phase 7 Device ops | WP5, WP7 | Phase 7 readiness foundation only | Out of scope | No Phase 10 routes/schema/claims introduced |
| P9-25 | Complete auditable SaaS console and support procedures | Roadmap Phase 9 deliverables/DoD | WP7 | Phase 1/2/7 docs and Admin references | Missing as consolidated handover | Owner-approved runbooks, evidence register, journeys and closure record |

## WP1 traceability detail

| ID | Requirement | Source owner | Acceptance evidence |
|---|---|---|---|
| WP1-01 | Separate Admin shell and MFA boundary | AdminAuthController, PlatformAdminFilter, Admin view/app | Session/route/MFA tests |
| WP1-02 | Dashboard aggregates from authoritative tables | New dashboard query/service and GET controller action | Fixture reconciliation |
| WP1-03 | Metric definitions and UTC cutoffs documented | Query contract/docs | Independent recalculation |
| WP1-04 | Server-paginated and filterable Tenant directory | PlatformOperationsController + directory query | Page/filter/boundary checks |
| WP1-05 | Bounded safe Tenant detail | Detail query/service + Admin detail screen | Valid/unknown UUID checks |
| WP1-06 | No N+1 or full subscription event expansion | Query service | Query count/EXPLAIN/large fixture |
| WP1-07 | Loading/empty/error/offline/stale states | Admin UI | Browser manual checks |
| WP1-08 | No cross-Tenant financial analytics | DTO allowlist | Negative payload/UI inspection |
| WP1-09 | No new permission/schema without approval | Existing platform.access and schema | Auth/schema diff |
| WP1-10 | Responsive dashboard/directory | Admin UI | Phone/tablet/desktop checks |

## Status maintenance

Allowed statuses: NOT STARTED, IN PROGRESS, BLOCKED, READY FOR MANUAL VERIFICATION, PASS, FAIL, DEFERRED BY APPROVED SCOPE CHANGE. Record actual commit/path, case ID, evidence, observed result and reviewer. Code existence, build success or static assertions alone never constitute PASS. Scope changes require explicit Owner approval.


## WP1 implementation status — 28 November 2026

**Overall status: OWNER ACCEPTED.** The Owner explicitly reports that WP1 was manually verified and accepted on 28 November 2026. Individual observations for WP1-M01–WP1-M38 were not separately transcribed; no case-by-case result is invented. See [WP1 Owner acceptance](../acceptance/2026-11-28-phase-09-wp1-owner-acceptance.md) and [implementation report](WP1_Implementation_Report_and_Local_Verification.md).

| WP1 ID | Implementation source | Current status |
|---|---|---|
| WP1-01 | AdminAuthController, PlatformAdminFilter, PlatformMfaService, PlatformAdminEmail2FA, Admin shell | OWNER ACCEPTED as part of WP1 package |
| WP1-02 | Modules/Platform/Application/PlatformDashboardQuery.php; GET operations/dashboard | OWNER ACCEPTED as part of WP1 package |
| WP1-03 | Dashboard query uses one UTC as_of; implementation report documents metric rules | OWNER ACCEPTED as part of WP1 package |
| WP1-04 | Modules/Platform/Application/PlatformTenantDirectoryQuery.php; GET operations/tenants | OWNER ACCEPTED as part of WP1 package |
| WP1-05 | Modules/Platform/Application/PlatformTenantDetailQuery.php; GET operations/tenants/{publicId} | OWNER ACCEPTED as part of WP1 package |
| WP1-06 | Grouped Staff and entitlement projections; no per-Tenant query loop | OWNER ACCEPTED as part of WP1 package |
| WP1-07 | resources/js/admin/app.js | OWNER ACCEPTED as part of WP1 package |
| WP1-08 | Dashboard DTO and UI allowlist | OWNER ACCEPTED as part of WP1 package |
| WP1-09 | Existing platform.access permission and current schema reused | OWNER ACCEPTED as part of WP1 package |
| WP1-10 | Existing Bootstrap/UI responsive layout | OWNER ACCEPTED as part of WP1 package |

The implementation report is `WP1_Implementation_Report_and_Local_Verification.md`. WP1-M01 through WP1-M38 are covered by the Owner's package-level manual verification and acceptance statement; individual observations were not separately recorded here. The package acceptance is not inferred from source existence or static review.


## WP2 traceability status — 15 December 2026

**Accepted and closed.** The Owner reported successful manual verification for the package. The following table preserves the original planning assessment from 28 November 2026.

| WP2 ID | Requirement | Existing source / gap | Proposed owner | Planning status |
|---|---|---|---|---|
| WP2-01 | Guided Tenant/Shop registration and readiness | Existing OnboardingService and Admin 3-step form; no server readiness/progress endpoint | TenantShop + Admin UI | CONTRACT PREPARED |
| WP2-02 | Pending onboarding does not claim activation | Current service immediately creates ACTIVE Tenant/Shop/Owner | TenantShop | CONTRACT PREPARED |
| WP2-03 | Safe Shield Owner identity creation or identification | Existing service creates new Shield user only and rejects existing email | TenantShop + Identity | CONTRACT PREPARED |
| WP2-04 | Owner invitation and acceptance | No invited-owner list or acceptance route; schema already supports membership INVITED | Identity + TenantShop | CONTRACT PREPARED |
| WP2-05 | Owner credential recovery | No Platform Owner recovery action; Shield Magic Link exists; custom password page requires current password | Identity + Security | CONTRACT PREPARED |
| WP2-06 | Magic Link account-enumeration protection | Pinned Shield controller returns unknown-email error despite generic local copy | Authentication integration | CONTRACT PREPARED |
| WP2-07 | Primary Owner reassignment | No Owner reassignment service; StaffService is Staff-only | TenantShop + Identity | CONTRACT PREPARED |
| WP2-08 | One-active-Owner and one-active-membership invariants | Generated database owner guard and MembershipInvariantService exist | Identity | REUSE/EXTEND |
| WP2-09 | Former Owner session/remember-token invalidation | Existing UserSessionRevocationService and Staff invalidation pattern | Identity + Security | REUSE/EXTEND |
| WP2-10 | Atomic Audit and change publication | AuditService and ChangeSequenceService exist; Owner action vocabulary incomplete | Audit + Sync | REUSE/EXTEND |
| WP2-11 | Initial Trial begins on Owner acceptance | Current OnboardingService writes Trial directly; SubscriptionService lacks initial-Trial transaction participant | Subscription | CONTRACT PREPARED |
| WP2-12 | Safe onboarding/Owner detail and recovery UI | Current Platform detail exposes only active Owner status | Platform + Admin UI | CONTRACT PREPARED |
| WP2-13 | Interrupted onboarding resolution without duplicates | Current onboarding is atomic but no post-timeout resolution flow exists | TenantShop + Platform | CONTRACT PREPARED |
| WP2-14 | Preserve permissions, schema and Phase 10 boundary | Existing platform.onboard/platform.tenants; schema supports pending states | Platform + all owning modules | HARD CONSTRAINT |
| WP2-15 | Existing Shop/Owner/Staff workflows remain intact | Existing Phase 1 contracts and current Admin UI | All touched owners | CONTRACT PREPARED |

Detailed documents:
- [WP2 source inventory and gap analysis](WP2_Existing_Source_Inventory_and_Gap_Analysis.md)
- [WP2 detailed implementation contract](WP2_Tenant_Onboarding_and_Primary_Owner_Lifecycle_Contract.md)

WP2 satisfies the acceptance dependency for WP3. See the [Owner acceptance record](../acceptance/2026-12-15-phase-09-wp2-owner-acceptance.md).

## WP3 implementation status — 15 December 2026

The Owner approved immediate paid upgrades, gap-preserving late renewal and enforcement of scheduled Staff reductions. PR #64 implements P9-09 and P9-10. The [contract](WP3_Subscription_and_Entitlement_Operations_Contract.md) maps the original gaps to the [manual cases](WP3_Manual_Verification.md). See the [engineering report](WP3_Implementation_Report.md) for executed checks and remaining verification. WP3 was accepted on 15 December 2026 after all 15 manual checks passed.

## Integration status on 28 December 2026

Earlier gap rows describe the planning baseline. WP4 covers P9-12, WP5 covers P9-11 and P9-13–14, and WP6 covers P9-15–16 and P9-23. WP1–7 have Owner acceptance. In the [WP7 register](WP7_Manual_Verification.md), journeys 1 and 10 cover P9-01–05, 2–3 cover P9-06–08, 4–5 cover P9-09–10, 6–9 cover P9-11–16 and P9-23. Apply the shared checks for P9-17–22 and P9-24 to every relevant journey. P9-25 closed with [Owner sign-off](../acceptance/2026-12-28-phase-09-owner-closure.md) on 28 December 2026.
