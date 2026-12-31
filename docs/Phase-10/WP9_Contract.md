# WP9 — Exceptions, trader status and oversight

[Plan](Phase_10_Strategic_Implementation_Plan.md) · [WP8 acceptance](../acceptance/2026-12-31-phase-10-wp8-owner-acceptance.md) · [Checks](WP9_Verification.md)

Start at c20c5de2. Apply D09, D10, D19, D22, D24 and D28. Use the existing authenticated Shop API, Device proof for progress, Shop roots and existing service permissions for decisions. No production pilot expansion.

- localWork reads only the unlocked profile for cards and totals. Pending effects, accepted work awaiting coverage, refusals, blocked dependencies and owner decisions remain distinct. A lost reply goes through operationSender and the original lookup. Show only a generic earlier-user warning. Never infer current Shop status.
- The Owner sees the last reported installation queue count, delivery and acknowledgement times and outstanding server exceptions. Unknown stays unknown. Platform device diagnostics contain health facts only.
- Decisions are online and Primary Owner only. Require a reason and a scoped terminal refusal. A disposition posts nothing. Matching requires existing posted evidence. A price correction uses a distinct command ID, the original sale identity and exact recorded facts, current authority and normal sale checks. No client-supplied replacement amounts, edits or debt redistribution.
- Preserve original receipts. Recheck review data under lock. A repeated decision must not post twice. Unknown outcomes, changed prices, missing evidence, controls, stale generations, failed Audit and foreign targets must fail safely.

## Storage and recovery

- OperationExchange retains encrypted canonical commands for new refused debt collections and sale price conflicts. ExceptionReview verifies their hashes against the immutable receipts before showing business facts. The evidence excludes the PIN, cookie and grant proof. Preserve the encryption key with backups.
- One sync_resolutions row per original receipt links the reviewer, decision, reason and result. The resolution ID doubles as the command ID for a new sale. Audit ties sync.resolved to the original operation and sale.posted to the new one. The sale uses the original sale and line identities to prevent independent duplicate posting under the same identity. It does not turn the rejected receipt into a success or automatically release dependent payments.
- A pre-upgrade refusal without retained evidence supports reasoned closure only. Compare the original device slip and shop history before taking any action. Never infer a replacement from a hash. Check actual money and stock before approving, including any independently entered sale under a different reference.
- Progress is a dated, client-supplied count across that installation. It is separate from server acknowledgement of a delivered position. Equal positions do not certify receipt of a later download at that same position. The unlocked profile tracks that download's pending acknowledgement. No readiness or reconciliation decision uses this count.
