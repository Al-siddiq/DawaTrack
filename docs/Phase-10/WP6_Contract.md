# WP6 — Ordered submission and durable outcomes

[Plan](Phase_10_Strategic_Implementation_Plan.md) · [Protocol](WP1_Protocol.md) · [WP5 acceptance](../acceptance/2026-12-30-phase-10-wp5-owner-acceptance.md)

Start from PR #75 at 1a593659. Exercise C06 money.expense only on a deliberately enabled isolated installation. Retain online entry. No trader expense form changes.

- Match the original encrypted assertion and current online authority. Keep a revocation floor across renewal. No client clock can grant authority after cutoff.
- One Device sequence across profiles, one terminal receipt per identity and position. Commit expense, Audit, publication and receipt together. Fail closed on unknown gaps, generation changes or uncertain commit.
- Store protected delivery state, serialize tabs, check outcomes after lost replies and retire effects only on confirmed coverage. Verify V04 and V07–09. Production stays disabled pending native verification and later work packages.
