# Security foundation

DawaTrack uses local scripts/styles and a restrictive CSP without inline runtime code. Baseline headers deny framing and object embedding, restrict browser capabilities, prevent MIME sniffing, and add HSTS in production. Server-rendered values use CodeIgniter escaping. Cookies are HTTP-only, secure in production, and SameSite Strict.

Production uses HTTPS, `CI_ENVIRONMENT=production`, disabled debug output, environment-only secrets, and a non-root least-privilege MySQL account. Logs may record request IDs, safe routes, status, and security event codes; they must not record credentials, tokens, cookies, customer health details, request bodies, or other secrets.

Public registration is disabled. Shield owns password hashing, magic-link recovery, login actions, sessions and groups. DawaTrack uses the explicit `platform_admin` group; ordinary Tenant membership never grants platform authority. Shield's native email second factor runs at login, while sensitive Admin routes also require a server-established factor timestamp no older than 15 minutes.

The global session CSRF filter protects form, JSON and multipart mutations. Browser navigation redirects to same-origin branded authentication; API requests receive JSON authentication/authorization outcomes rather than an HTML login redirect. Shared throttling protects login, recovery, MFA and Platform Admin mutation routes and is the policy reused by later credential/upload/domain work.

Successful high-value Admin MFA establishment and clearing are written to Audit when the Phase 1 Audit table is available. Passwords, hashes, MFA codes, magic links, recovery material, cookies, session identifiers and authentication tokens are never Audit metadata or log context.

Phase 2 WP1 centralizes Audit authority validation. Tenant evidence requires a verified active membership matching the actor, Tenant, and Shop. Platform evidence verifies the Shield `platform_admin` group and never creates Tenant membership. System evidence has no user. Device attribution remains untrusted and `NULL` until the approved Registered Device phase.

One lowercase UUIDv4 correlates each request/command across response metadata/header, relevant logs, and Audit. Audit metadata is rejected when it exceeds structural or total-size limits or contains forbidden secret/request-body/binary keys. These failures abort the owning transaction rather than degrading evidence.

Phase 2 WP3 keeps normal Platform Audit and Tenant-support Audit separate. Normal viewing requires `platform.audit` and recent MFA and cannot silently apply Tenant filters. Support viewing requires `platform.audit_support`, an explicit server-resolved Tenant/Shop, a required reason, and committed SUPPORT evidence before results. The continuation is bound to the same administrator and expires after 15 minutes; it creates no Tenant membership, impersonated identity, or durable support session. Audit query output is redacted, scope-limited, bounded, and rate-limited; foreign identifiers remain non-enumerating.


## Phase 4 WP1 stabilization

Shield Email2FA verify establishes recent Admin MFA only after successful action completion; redirect visits cannot refresh it. Intake draft mutations lock/recheck the same header as posting. Staff reset Audit uses approved access-invalidated metadata; cache revocation occurs only after successful DB commit, preserving rollback semantics. Cache durability/recovery response normalization remain separately tracked; no blanket claim of complete security remediation is made. DNS verification compares the challenge hash at final update; platform hostname policy uses DAWATRACK_PLATFORM_DOMAIN.


## Phase 7 WP3 integration

Stock/Full now share Cash lifecycle/authority/readiness with server-bound scopes and blind DTOs. Inventory owns reviewed one-effect Stock delta against the current position; late source Audit and control refresh publish in the source transaction. Existing Cash API/recovery markers remain compatible. See the [complete WP3 contract](../Phase-7/Phase_7_WP3_Integration_Contracts.md), [native guide](../manual-verification-phase-07-wp3.md) and [operations](../operations/phase-07-wp3-stock-full.md). Native verification remains open.

## Phase 9 integration update — 28 December 2026

The Owner verified the integration scenarios and accepted WP1–7. See the [Phase 9 closure record](../acceptance/2026-12-28-phase-09-owner-closure.md). See the [Admin operations and security handover](../Phase-9/WP7_Operations.md) and [verification register](../Phase-9/WP7_Manual_Verification.md). No new permission, schema or Phase 10 work.

## Offline profile security

See [WP3 operational guide](../Phase-10/WP3_Verification.md). Protect the encryption key and backups. Exclude sync bodies, passwords, cookies, grants and derived keys from debug tooling, tracing and proxy logs. Production requires TLS. Device proof and fresh password confirmation protect grant issuance. Local unlock never signs in to Shield. Browser protection cannot defeat a compromised browser, script injection or deliberate storage manipulation.

## Phase 10 WP5

Continuations and deliveries are purpose-bound CI4 encrypted tokens. Recheck live scope and proof on each request. Keep tokens out of URLs and logs. Shared-browser status adds an opaque generation and blind-control marker. Known changes suspend older snapshots. A disconnected browser cannot discover new restrictions. Closing the profile clears rendered records and the downloaded logo. [WP5](../Phase-10/WP5_Verification.md).

## Phase 10 WP6

The exchange rechecks current rights and encrypted historical grant evidence under scoped locks. Issuing a replacement after revocation advances the minimum supported version. Only the original account can submit or look up a frozen command. Unknown eligibility on a read-only plan is retained for review. No read-only business posting exception exists. Never log the assertion, raw envelope or PIN. Security and refusal Audit events use a generic reason and operation correlation. [WP6](../Phase-10/WP6_Verification.md).

## Phase 10 WP10

A device pause covers every local profile. Count sheets use the existing protected profile key and bind origin, profile, device and server revision. Store no expected values in them. Release requires online authority and a new download before business access. [Control boundaries](../Phase-10/WP10_Contract.md)

## Phase 10 integrated review

See the [security, privacy and release assessment](../Phase-10/WP12_Release.md). A successful transport preflight never extends offline authority. No new permission, production pilot or administrative access is granted.
