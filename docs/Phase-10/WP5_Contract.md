# WP5 — First download, incremental refresh and acknowledgement

[Plan](Phase_10_Strategic_Implementation_Plan.md) · [Protocol](WP1_Protocol.md) · [WP4 acceptance](../acceptance/2026-12-30-phase-10-wp4-owner-acceptance.md)

Baseline 481fcea0. Apply D12, D18–20, D23 and D26. Extend the existing Shop sync routes, Device proof, offline provision, change feed, blind policy and encrypted Dexie database. No server business posting.

- Certify the generation and ordered position on the server. Bind continuation, delivery and acknowledgement to the authenticated membership, Device and current grant.
- Replace only affected data groups. Stage keyset pages privately. Rescan changes after paging and repeat affected groups before activation. Block unknown local submission outcomes until WP6 can prove authoritative inclusion.
- Store local application and outstanding acknowledgement atomically. A retry cannot move progress backwards. Never infer membership coverage from Device progress.
- Verify interruptions, mutations between pages, filters, stale tokens, lost replies, revocation, generation changes and cold launch. No write capabilities.
