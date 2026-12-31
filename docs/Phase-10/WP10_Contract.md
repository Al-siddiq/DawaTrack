# WP10 — Reconciliation and controls

[Plan](Phase_10_Strategic_Implementation_Plan.md) · [D25](Phase_10_Offline_Operations_Decision_Register.md) · [WP9 acceptance](../acceptance/2026-12-31-phase-10-wp9-owner-acceptance.md) · [Setup and verification](WP10_Verification.md)

## From preparation to cutoff

1. Use the existing authenticated download path. Send any outstanding work in sequence as its original user. Each installation must complete its download and acknowledgement. Under a single Dexie transaction pause local business access across users, check the outbox and compare the local sequence with the server. An interrupted pause can leave the phone locked. Only a server release ends it.
2. CountReadiness checks all active Shop devices, including those with unknown progress. It requires the active generation, equal delivered and acknowledged positions covering the latest applicable Shop or Tenant change, matching submitted and contiguous receipt sequences, no reported pending work and no unresolved refusals. A WP9 report alone cannot qualify. A pause must be at most five minutes old at start. Older clients must update or have an explicit exclusion.
3. A five-minute ReadinessProof binds the starter, membership, Shop, control ID, scope, generation, target and device evidence. ControlService repeats the checks under the posting locks. A change in device membership, evidence or the relevant target invalidates the plan. The generation watermark is checked again before publication. Concurrent publication anywhere during this transaction can conservatively require a new check.
4. Only the Primary Owner can skip an unavailable device with a reason. Start saves the exclusions and Audit with the snapshot. Remaining devices still acknowledge the actual cutoff online. Acknowledgement and count download require a paused installation. Cash and stock may have separate open checks. To prevent disclosure through sales, saved slips and totals, this version pauses all local business screens until every standard check has ended. Established online rules still apply per scope.

## Physical observations

The counter downloads the verified frozen product names, units and references. Cash uses a blank input. The sheet contains no expected amounts, quantities, costs, differences or other counters’ values. The server authenticates the revision against the actor, provision marker, device, control, cutoff, scope, generation, frozen list and current server counts. Offline edits require a valid grant, matching local pause and edit number. Each explicit save encrypts the copy under the profile key. Retain the original browser, keys and origin.

Upload is a single online transaction. The original control must still be counting. Recheck grant, role, device proof and acknowledgement. Apply only submitted observations through the same cash and stock writers as online counts. Reject the entire stale set. A newer downloaded revision keeps the old copy separate. A lost reply requires checking online. A repeated stale upload cannot overwrite accepted work. Only the existing online commands confirm, review, explain, finish, cancel or adjust. No count enters the business outbox.

If a skipped phone returns before a blocking check ends, eligible pre-cutoff work receives a retryable response. The receipt and sequence roll back. After closure, recheck authority, time, products and normal posting rules. LateOperationAssociation links eligible cash and stock sources to the latest relevant finished cutoff. It never recalculates finished evidence. A timing or permission conflict still follows ordinary review rules.

## Limits

Readiness is based on the cooperating installation and server evidence. A destroyed browser or a disconnected excluded phone cannot certify its missing records. A disconnected counter can keep recording after an unseen cancellation. The server refuses the closed draft. The count list is downloaded and encrypted as one set, with 30 visible rows initially. Exercise realistic large catalogues and slow phones before rollout.
