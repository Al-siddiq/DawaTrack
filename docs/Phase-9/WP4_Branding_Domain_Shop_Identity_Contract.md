# Phase 9 WP4 — Branding, Domain and Shop Identity Operations

**Planning draft** for P9-12 in the [Phase 9 matrix](Phase_9_Requirement_Traceability_Matrix.md). WP3 verification scenarios were completed per the Owner. Confirm WP3 acceptance and reconcile the merged baseline before application changes. This draft covers source review and the [verification guide](WP4_Manual_Verification.md).

## Source review

| Area | Evidence and implementation gap | Cases |
|---|---|---|
| Inventory | PlatformDomainController::index fetches the entire inventory. resources/js/admin/app.js filters it in the browser. No bounded server search or Tenant reference in the result. | 01–03 |
| Brand authority | BrandingService::updateProfile and replaceAsset require Tenant membership. The existing platform.domains permission covers domain operations. Keep Owner edits in the Shop workspace. | 04–05 |
| Ownership | DomainService::verify checks DNS TXT against a stored hash and compares pending state and hash during update. The schema stores no dedicated challenge expiry. | 06–08 |
| TLS and routing | The controller casts input to boolean. DomainService::tls can assign FAILED while an address is active. The database requires ACTIVE certificate status for any active address. | 09–11 |
| Primary switch | DomainService::primary and fallback can change multiple rows. The transition currently publishes only the selected row and starts locking with that row. | 12–14 |
| Identity delivery | BrandResolver and BrandAssetController use host-scoped lookup. Preserve safe defaults and test all public and authenticated consumers, including the manifest. | 15–16 |

## Proposed delivery sequence

1. **Protect transitions first.** Use the existing Platform Admin domain endpoints, platform.domains, recent MFA, CSRF and rate limits. Keep the current reason requirement. Require reviewed confirmation and a JSON boolean for TLS readiness. Re-read the Shop and all relevant domain rows in one transaction, locking the Shop before domain rows in consistent ID order. Check the expected primary public UUID and reviewed state under lock. Reject stale or ambiguous state. Use explicit rollback on every exception. Persist the existing reasoned platform Audit and publish a change for every affected address, including a demoted primary. Do not expose database errors.
2. **Extend the existing domain list.** Add server filters for hostname, Tenant or Shop name, type, ownership, certificate, active and primary state. Start at 20 rows and cap at 50, with stable ordering and no per-row queries. Return public references, business and Shop names, safe hostname, DNS record name, status fields, relevant timestamps, pagination and UTC read time. Distinguish last saved state from a live DNS or TLS test. Keep the previous unfiltered consumer working during the coordinated deployment. Handle loading, empty, error, offline and stale responses with existing UI components.
3. **Show identity and asset history.** A permission-checked platform domain detail view resolves Tenant and Shop from the selected domain. Project names, colour swatches, public PWA labels and bounded asset metadata, including type, version, dimensions, replacement date and active state where available. No privileged upload, role substitution or new permission. Keep asset writes in BrandingService. Verify PNG/JPEG decoding, byte limits, geometry, normalization, opaque storage, version changes and rollback cleanup. Never disclose storage paths or serve inactive asset bytes through the preview. Preserve the host boundary by linking active branding to its verified Shop host.
4. **Guide domain setup.** Preserve Owner challenge request, rotation and verification routes and the existing verification command. Display the record name and progress. Return the raw value only at issuance. On uncertain delivery issue a new challenge through the existing flow. Do not call DNS while holding database locks. Compare the same unexpired challenge at write time. Keep retryable lookup failures separate from verified ownership, certificate readiness and activation. Recording TLS readiness is an administrator attestation, not certificate provisioning.
5. **Verify fallback and presentation.** Recheck active, verified and TLS-ready state before primary selection. Retain the platform address. Ensure the same Shop identity renders across login, Shop shell and manifest. Hostname never grants access. No new offline caching, external DNS changes or deployment.

## Decisions for review

- **Brand edits** Keep Platform Admin preview read-only. Existing Shop Owners retain changes and replacements.
- **Certificate failure** If the primary custom address fails, show the exact platform fallback in the confirmation. In one transaction restore the verified active platform primary, demote and deactivate the failed address, and record the certificate failure. For a secondary address deactivate only that address. If a required fallback is missing or unhealthy, return a conflict and flag urgent operator intervention. Never fabricate a healthy state.
- **Pending challenges** Propose a 24-hour lifetime from issuance or rotation. Before adopting this rule, confirm a reliable issuance timestamp in existing evidence. Do not infer it from arbitrary row updates. If existing evidence is insufficient, present a minimal schema proposal before changes. Never expire an already verified address by applying the pending challenge rule.

## Acceptance boundary

Use 401/403 for access failures, 404 for unavailable references, 422 for invalid inputs and 409 for state conflicts. Re-read state after lost responses before retries. Keep the established wording, layout and source asset build. Record automated checks separately from Owner verification. Acceptance requires an explicit Owner decision. Merging and production rollout remain separate.
