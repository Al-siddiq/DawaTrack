# WP11 — Upgrades, lost devices and recovery

[Strategic plan](Phase_10_Strategic_Implementation_Plan.md) · [D08, D11, D12, D17, D26 and D27](Phase_10_Offline_Operations_Decision_Register.md) · [Rehearsal](WP11_Verification.md)

## Compatibility

| Installation | Server | Behaviour |
| --- | --- | --- |
| WP10, Dexie 5, protocol and command 1 | WP11 | Existing v1 routes and readers remain. Finish ordinary uploads before the switch. Older screens cannot reconcile a restore. |
| WP11, existing Dexie 1–5 | WP11 | Apply additive upgrades through 6 in one IndexedDB version change. Verify encrypted work under the original PIN before use. |
| WP11, Dexie 6 | WP11 advertising app 11, schema 6, protocol 1 and command 1 | Check device, current personal provision, generation, sequence and enabled pilot before sending. No new production pilot is enabled. |
| WP11 | Missing check-work, unsupported version or unavailable pilot | Stop before sending a command. Keep all saved work and deploy compatible assets and server together. |
| Any older screen after a restore | New generation | The server rejects the previous generation. Close old tabs and use WP11 for recovery. |

The app number identifies the compatibility contract. The generated service worker release still identifies the exact asset set. WP11 adds no server migration. Check [WP10 setup](WP10_Verification.md) once before rollout. PR #81 landed on the WP9 branch, so this delivery includes its tree in a separate prerequisite commit.

## Staging and rollback

1. Back up the server, retained generation history, keys and matching release. Record each device, user, outstanding count and last acknowledged position. Keep one disposable shop on the previous release for comparison.
2. Deploy server support first. Check the authenticated endpoint and v1 readers. Build with `npm run build`. Stage the complete generated shell and worker together on the original HTTPS origin. Start with one installation and one shared phone.
3. Finish entry and close all shop tabs. The worker waits for old clients. A version change closes the old database connection. An active sender lease stops migration. Wait a minute and reopen. An interrupted transaction leaves the previous database available.
4. The migration checks draft references against outbox IDs, ordered sequences against counters and delivery envelopes against operations. First use after PIN unlock authenticates drafts, commands and terminal results, checks grant references and earlier dependencies, then clears the verification flag. A failed check keeps work inaccessible for investigation. Never skip a missing parent or build a new command from a slip.
5. Compare pending and unknown outcomes, grant versions, IDs, counters, dependencies, draft revisions and counts with the inventory. Verify a lost reply uses its original ID. Repeat offline startup and online refresh before expanding.
6. On failure stop expansion. Before database activation retain the known compatible release. After activation keep schema 6 and the recovery gate. Roll forward with corrected code supporting that schema. If the server rolls back, suspend sending until compatibility returns. Never downgrade IndexedDB, clear site data, delete a lease, reset counters or force worker activation.

## Domain transition checklist

- [ ] List old and new scheme, host and port, tenant, shop, installation ID, assigned people, last contact, acknowledged position, local drafts, unsent work, unresolved slips, open counts, reviewer and disposition. Keep this register private. A stale zero is only the last report.
- [ ] Keep the original host reachable. Stop new entries at an agreed time. Have each person sign in there, check replies, send in order, review declined work, finish counts and refresh through acknowledgement. Confirm receipts and shop records against slips. Mark missing phones UNKNOWN.
- [ ] Prepare the new address online with a new installation, password check, personal PIN and full download for each person. Verify the shop name, permissions, balances, offline restart and online acknowledgement. A different origin has separate storage. Never move cookies, keys or database exports.
- [ ] Retire the old host only after every affected identity is accounted for. If loss forces an emergency cutover, record which users and dates remain unknown, revoke affected access and assign each exception to the owner. Record the owner's decision and evidence before reopening the affected work.

## Recovery decision tree

1. **Same phone and origin, forgotten PIN.** Confirm the original account online and save a new PIN. The existing key must open the stored check. A changed device, provision or key stops replacement. Prior grants remain with their operations. Revoked grant versions cannot be reissued against earlier work.
2. **Missing browser proof.** Use the existing owner recovery action only for the same known installation and record the reason. Revalidate each person. A lost phone, empty browser or new origin requires a separately prepared installation. Revoke the missing device. Offline access may persist until its existing deadline. Unsent work held only there may be permanently lost.
3. **Server restored.** Pause writes during restore. Retain original generation rows, keys, business records, receipts, decisions and audit history. Activate a distinct generation through the controlled server recovery process before reopening. Reusing the original UUID can conceal a restore. Revalidate access and choose **Check saved work** under Offline PIN and shop records for each affected profile.
4. **Evidence agrees.** RecoveryCheck compares up to 50 original IDs and canonical command digests per request under the current shop, user, membership, provision and device. Accepted work needs its scoped business row. A refusal needs its recorded decision and any linked correction or payment. Old receipt positions never advance the new download cursor. Only a contiguous receipt history covering previous pushed positions can seed a new device cursor.
5. **Anything unknown.** Keep the original phone intact. Review the displayed IDs with the owner against receipts, shop records, bank evidence, stock and paper slips. Record uncertainty even if no ID survives. A receipt gap stops recovery. With a continuous history but an ambiguous local result the new pages can be staged but cannot replace the old base. Missing evidence never authorises replay. The recovery screen cannot manufacture a missing receipt or waive a conflict. Restore trustworthy evidence and run the check again. If impossible, quarantine that installation and reconcile independently through authorised, audited corrections before using a replacement.
6. **Resume.** Every affected profile must match its saved work and verify the device sequence. Install the complete authorised snapshot and matched outcomes atomically. Only acknowledgement removes that profile's hold. Other users' recovery holds and physical count holds remain effective. Recheck unresolved count sheets with the owner. Never carry a previous generation's count into a new session.
