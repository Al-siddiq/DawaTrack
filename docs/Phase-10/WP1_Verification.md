# WP1 — Delivery report and manual verification guide

29 December 2026 · Contract review pending

The Owner approved the [Phase 10 strategic plan](Phase_10_Strategic_Implementation_Plan.md) and directed WP1 to begin. This records approval of the plan only. [Operation catalogue](WP1_Operation_Catalogue.md) · [Protocol and transaction boundary](WP1_Protocol.md) · [Phase verification register](Phase_10_Traceability_and_Verification.md)

## Baseline and findings

At review, main was 7f23d864. Accepted Phase 9 WP7 remained on 85d9e7f8 (#69). The approved plan was on ed7aa764 (#70). This documentation depends on #70. The reviewed WP7 changes include Admin filters, Shop assets and documentation. They do not replace the inspected transaction services. Compare the integrated tree again before WP2. No merge, runtime changes, migrations, live device tests or performance claims are part of WP1.

- [CommercialAccess::mutate](../../app/Modules/Sales/Application/CommercialAccess.php) checks transaction depth, locks roots and evaluates [AccessGate](../../app/Modules/Access/Application/AccessGate.php). [ControlScopeGuard::lockRoots](../../app/Modules/Reconciliation/Application/ControlScopeGuard.php) also evaluates access. Both checks must use the same narrowly scoped historical eligibility decision. DeviceService::validateCurrent itself uses mutate. A read-only plan must still allow scoped authentication, outcome checks and evidence recovery without opening the ordinary write path.
- [DeviceService](../../app/Modules/Device/Application/DeviceService.php) registers, validates, revokes and rotates proof on recovery. Invalidate old grants on recovery and both revocation paths. Validate notification, grant and sequence evidence before reusing a Device identity.
- Existing [debt](../../app/Modules/CustomerDebt/Application/DebtPaymentService.php) and [financial](../../app/Modules/FinancialMovement/Application/MovementRecordingService.php) reviews use different fingerprints. A command hash cannot replace either review. Intake and manual movement services commit internally. Split shared participants before allowing receipt-driven posting.
- [ControlService](../../app/Modules/Reconciliation/Application/ControlService.php) compares actual observations and protects revisions. [ReadinessProof](../../app/Modules/Reconciliation/Application/ReadinessProof.php) is not evidence of an empty outbox. A cutoff requires all relevant users, local work, target generation and server position to be checked.

## Named fixtures

Synthetic only. Use two origin-bound installations P and Q in Shop North and an unrelated Shop South. Amina is Primary Owner. Musa has ordinary sale, customer management, debt collection, intake and expense rights, without private contact, explicit allocation or price override. Binta adds override, explicit allocation and count permissions. Give each required view permission. Record the actual effective grants before each run.

- PACK has stock 10.0000, unit packet, last price ₦1,000.00. SECOND is active unless a case states otherwise.
- NEW is a local customer. BILL is an existing ₦5,000.00 obligation with nothing collected. Use a fresh copy per run.
- P starts at sequence 40 with grant v3 in generation G. Q has its own sequence. Normal tests use an active plan and no controls. Restore fixtures between scenarios.
- WINDOW has trusted validation 29 December at 09:00 UTC and plan expiry 30 December at 09:00 UTC, earlier than the 72-hour deadline. CONTROL has an online-started COUNTING session and captured revisions.

## Contract walkthroughs

These are design results from tracing the sources. They are not live passes. For review follow each input through the named command, confirm the expected evidence and challenge the denial branch. Repeat on the actual implementation in the indicated packages.

| Case | Inputs and action | Expected contract result | Later verification |
|---|---|---|---|
| W1 | Musa sells one PACK at ₦1,000 offline. Server changes to ₦1,200. Repeat separately with Binta. | C02 checks sale.price_override. Musa gets NEEDS_ATTENTION / SALE_PRICE_PERMISSION_REQUIRED with no posting. Binta can post at ₦1,000 if other guards pass. Stock 9, cash +₦1,000. | WP7, V10 |
| W2 | Create NEW at 41, sell two PACK at 42 with ₦500 cash and collect ₦500 against that sale at 43. Lose reply 42. | C01 → C02 → C03. Resolve original 42 to one sale and bill. Stock 8, receipts ₦1,000, remaining debt ₦1,000. Fail 41 separately and verify no dependent effects. | WP6–7, V08/V11 |
| W3 | Receive 2.5000 PACK at 100.125000 and a SECOND line with an invalid product. Repeat with a corrected new command after disposition. | C04 rolls back both lines and internal draft. Corrected PACK line rounds to ₦250.31. Stock 12.5000 when accepted, no expense. | WP8, V12 |
| W4 | P and Q collect BILL in full. Retry the second command, then try EXPLICIT as Musa. | One ₦5,000 collection, zero owed. Other collection preserved for review without reallocating. Replay unchanged. Explicit mode denied without debt.payment.allocate. | WP7, V11 |
| W5 | Attempt sale reversal offline and submit an unsupported reverse command. | No local effect or sequence allocation through the UI. Server rejects unsupported type before dispatch. Existing authorised reversal stays online and preserves original evidence. | WP1/WP8, V01/V13 |
| W6 | With WINDOW save before cutoff, reconnect after expiry, renew grant and try entering another sale with a rolled-back clock. | Original grant evidence retained. Prior receipt replays, uncertain time goes to review. No automatic write on client time alone. Expired plan blocks new entries even after PIN unlock. | WP3/WP6, V04 |
| W7 | Record damage, expiry and Owner stock use separately. Attempt MISSING_LOSS and correction. | C05 reduces quantities only for the three allowed kinds. No cash movement, no offline correction. | WP8, V13 |
| W8 | Enter ₦1,250 delivery expense, then Owner introduction and withdrawal. Retry in transfer channel. | C06–C08 signs −, +, −. Cash controls apply to cash. Staff cannot issue Owner commands. | WP8, V13 |
| W9 | With CONTROL record zero stock offline, restart, change revision elsewhere, then close the session. | C09 retains zero, hides expected quantities, rejects stale conflicting values and never rewrites closed evidence. | WP10, V16/V17 |

## Evidence and readiness

Use separate rows for document review and runtime verification. Record actor, scope, date, revision, steps, actual result, issue, redacted evidence and reviewer in the [master register](Phase_10_Traceability_and_Verification.md). Runtime cases remain pending. No acceptance is inferred.

Proposed pilot measurement budgets for WP12, not measured results. Benchmark a representative affordable Android phone and desktop against a restored baseline, using 1,000 products, 200 customers, 100 open bills, two active devices and 100 independent queued commands. Compare one cold start and 20 repeat launches, 100 local saves and three complete synchronization runs on a controlled 1 Mbps connection with 200 ms round-trip latency. Record browser, storage, CPU, response sizes, query plans and lock waits. Target p95 local confirmation within 500 ms, offline launch within 5 seconds and 100 independent commands drained and acknowledged within 5 minutes without faults. Measure bootstrap bytes and time before setting production limits. Investigate missed targets before pilot. Never relax integrity for speed.

**Next boundary.** Owner review of WP1 precedes WP2 shell work. Before enabling writes, demonstrate savepoint rollback with CI4 and MySQL, old-grant recovery, consistent snapshot paging and online parity on the integrated revision. No existing service is declared offline-ready by these design walkthroughs.
