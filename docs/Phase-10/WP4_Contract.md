# WP4 — Local database and working balances

[Plan](Phase_10_Strategic_Implementation_Plan.md) · [WP1](WP1_Protocol.md) · [WP3 acceptance](../acceptance/2026-12-30-phase-10-wp3-owner-acceptance.md)

Baseline 6761dbe7. D01, D07, D10–16, D19, D21, D23, D25–27. Extend the Dexie schema in shared/offline-trust.js without rewriting old profiles or grants. ShopContext and OfflineTrust bind a permanent provision to one device and membership. The unlocked profile key protects all business facts. Keep the locked page free of business records until an authorised dataset exists. No server route, migration, real Shop write or network sync in this package.

## Invariants before implementation

- Draft edits use revision checks. Only confirmation freezes commands, claims a local slip, allocates contiguous device-wide sequence numbers and writes effects. Roll back the entire confirmation on conflict, storage failure or lost authority. A stale edit cannot reopen a confirmed draft.
- Use fixed-point strings from CommercialDecimal, InventoryDecimal and SaleMoney. Sum rounded lines. Credit means unpaid balance. Keep stock, payment channels and receivables separate. Never display provisional stock as a confirmed server value.
- Require a completed version-bound base with known controls. Rebuild from immutable eligible commands. A covered effect must disappear exactly once. Do not carry authority across generations or expose blocked data. No profit or server cost selectors.
- Browser persistence is best effort. Failed writes must not claim a save or clear older evidence. No sample records in production. Exercise V03, V05, V06, V08, V09, V11 and V16 with isolated fixtures as applicable. Transport and live command validation remain later work.
