# WP11 verification — V18 to V20

[Rollout and recovery](WP11_Contract.md) · [Verification matrix](Phase_10_Traceability_and_Verification.md)

Use disposable shops, synthetic records, two users on one phone, a second phone, and a separate shop. Keep the pilot switches restricted to testing. Preserve the encryption key. Start with [WP10](WP10_Verification.md). Record release, origin, browser, affected profiles, expected and observed IDs, positions, result and reviewer privately. Never collect credentials or raw customer records.

## Repeatable checks

- Run `php vendor/bin/phpunit --no-coverage`. PlatformAccessTest::testRestoreEvidence uses the SQLite fixture to submit an expense, change generation, check surviving evidence, bootstrap the new cursor, alter hash, actor, shop and sequence, then remove the receipt while retaining the movement. No second movement or replacement receipt may appear.
- Run `npm run build` and the Node contracts under tests/contracts/phase10-*.mjs. With Python Playwright and Chromium available, run `python tests/contracts/phase10_wp11_browser.py`. Set CHROMIUM for a custom executable and WP10_REF to the prerequisite commit if the original WP10 commit is unavailable. The test uses loopback, synthetic grants and simulated server responses. It loads the previous local-work and offline-trust modules from Git. It expires only a synthetic lease.
- These tests do not certify MySQL locking, physical devices, live domain retirement or a production restore. Record those results separately before release.

## V18 — Missing phone, new address and credentials

1. Prepare both phones on address A. Save a draft and confirm a sale offline. Leave the second phone unreachable before it reports. Record its last report and outstanding work as unknown. Confirm planned retirement stops.
2. On the available phone renew the PIN with the original account. Verify the old PIN fails, the new PIN opens the same records, the old grant remains and no ID changes. Try a different account and a different installation. Neither may take over the work. Revoke and renew a provision with pending work. Check it before any further sending.
3. Simulate emergency loss of A. Revoke the missing device and follow the domain checklist. Use a separate address B with the same browser. Confirm no inherited PIN, unsent records or trusted cookie. Prepare B online, refresh, acknowledge and restart offline. Verify server-confirmed records only. Compare slips independently and document what cannot be recovered.

## V19 — Upgrade and interruption

1. On WP10 open two tabs. Save a draft, a linked credit sale and an unresolved payment. Interrupt a reply. Note operation IDs, dependency order, sequence and working balances. Keep count sheets in a separate fixture.
2. Start the update with an active sender. Verify migration stops and the old data opens intact. Close tabs, wait for lease expiry and retry. Interrupt again during staging. Verify no partial activation, duplicate sale or lost slip. Simulate insufficient space and repeat after freeing unrelated storage.
3. Unlock each profile. Check the same drafts, dependencies and original outcome lookups. Advertise an unsupported command or schema and observe no push. Restore support, reconnect and confirm the next sequence. Confirm the WP10 client can still read v1 outcomes against the upgraded server.

## V20 — Restore rehearsal

1. In an isolated MySQL copy, preserve a confirmed receipt, one lost reply and an earlier backup. Stop writes. Restore the copy under a fresh generation with one receipt missing but its business row intact. Keep original IDs and keys. Never perform fault injection on a live shop.
2. Reconnect each user. Verify ordinary exchange stops. Choose **Check saved work**. Check the original reference is escalated and there is no push, acknowledgement, balance replacement or guessed correction. Repeat with a missing business row, altered digest, different shop and an interior sequence gap. Check no other person's details appear.
3. Restore complete verified evidence in the fixture and check again. Interrupt the bootstrap and acknowledgement separately. Verify the hold survives both. Confirm one user's success cannot release another person's hold. Check the final stock, debt and cash once, then verify the next command uses the next device number and the new generation. Check old count sheets cannot be uploaded.
