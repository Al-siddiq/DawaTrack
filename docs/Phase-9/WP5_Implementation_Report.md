# Phase 9 WP5 — Tenant/Shop lifecycle and device operations

**Implemented for review on 22 December 2026. Owner accepted WP5. See the [acceptance record](../acceptance/2026-12-22-phase-09-wp5-owner-acceptance.md).**

Based on main e870db00e after [WP4 acceptance](../acceptance/2026-12-22-phase-09-wp4-owner-acceptance.md). See the [contract and API map](WP5_Lifecycle_and_Device_Contract.md) and [16 manual cases](WP5_Manual_Verification.md).

The Tenant detail screen now owns access changes and device operations. It replaces the directory-card actions, which previously refreshed a different list. The confirmation uses fresh scope details, impact text and a reason. Commands reject stale state and update Audit and change evidence in one transaction. The existing platform.tenants permission controls this operational projection. Full Audit browsing is outside WP5. Existing Device enrolment, Owner recovery and Shop permissions remain separate.

No schema, new grant, offline transport or deployment. Coordinate admin assets with PHP because the previous reason-only command body is no longer accepted. A code rollback does not undo a saved closure or revocation. Preserve existing evidence.

## Engineering checks

- PHP 8.4.28 and the locked Composer dependencies. PHPUnit passed 37 tests and 159 assertions including six WP5 tests. SQLite tests use in-memory databases, simulate the device foreign-key metadata check and omit FOR UPDATE. They cover permission failure, rollback, stale review, transition rules, pagination, scope, retained evidence and proof validation across two resolved hostnames.
- Frontend build and Phase 9 WP2–WP5 Node contracts passed. The WP3 test now locates its existing subscription methods using the next remaining function. Only the relevant generated Admin and API modules are included. The build also produced unrelated differences in Shop and CSS files, which were excluded.
- Manual checks remain necessary for real MySQL lock contention and query plans, live HTTP filters and CSRF, multi-session browser behaviour, accessibility and deployment topology. The Node checks exercise component logic with simulated dependencies.
