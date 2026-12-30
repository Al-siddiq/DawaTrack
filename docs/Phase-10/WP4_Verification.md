# WP4 — Local database and working balances

[Scope](WP4_Contract.md) · [Plan](Phase_10_Strategic_Implementation_Plan.md) · [Catalogue](WP1_Operation_Catalogue.md)

WP3 accepted. WP4 is ready for review. Shop screens still require internet to record transactions. There is no live download, uploader, acknowledgement or change to MySQL.

## Storage and upgrade

Build with `npm run build`. Deploy matching assets and worker together. Close older tabs after saving. Opening [DawaTrackTrust](../../resources/js/shared/offline-trust.js) upgrades v1 in place, keeping both original stores. A fresh installation opens at v2. Interrupted IndexedDB upgrades roll back. If opening fails, keep the origin and data intact, close old tabs and restore compatible assets. For rollback disable entry and use a client that understands v2. A v1-only client cannot open v2. Never clear site data to downgrade.

| Store | Primary key | Other indexes | Contents |
|---|---|---|---|
| profiles | id | scope | WP3 local identity, wrapped key and clock |
| grants | id + version | — | WP3 encrypted assertions |
| coverage | profile | — | Encrypted marker, generation, cursor, freshness, controls and operation coverage |
| base | profile + kind + id | profile | Encrypted last complete authorised values |
| drafts | profile + id | profile | Encrypted editable facts and original rights, revision and completion reference |
| counters | device | — | Highest allocated sequence as a decimal string, shared across profiles |
| outbox | operation id | unique device + sequence, profile | Encrypted immutable command including dependencies and original grant version |
| overlay | operation id | profile | Encrypted, disposable effects |

Provision identity binds origin, Device, Tenant, Shop and membership through WP3. Indexes, opaque references, kinds, channel names, sequence and completion metadata are visible locally. The business payload uses the unlocked profile key and authenticated record binding. PIN setup requests persistent storage. Estimates are advisory. On failure keep unsaved input open and free space elsewhere. The repository evicts no business records. Browser removal or loss of the device can destroy unsent work.

## Repository boundary

[localWork](../../resources/js/shared/local-work.js) lives only inside the unlocked session. saveDraft returns id and revision. Pass both for edits, readDraft and confirm. A successful confirm resolves after the IndexedDB transaction commits. A retry uses the original operation reference. The future UI should say “Saved on this phone. Waiting to send.” Separate actors share only the Device sequence. A renewed profile needs new coverage. If original permissions have been lost, keep the draft sealed for recovery.

replaceBase accepts a complete internal handoff only. The caller supplies certified operation IDs already represented in all applicable rows (covered) and terminal ineligible IDs (excluded). Both sets accumulate within a generation. A blocked dependency removes dependent effects on rebuild. Keep accepted but uncovered operations projected. Changing generation requires recovery. WP5 must certify coverage and map local bill keys to authoritative identities before applying replacement rows. WP6 owns transport outcomes. No outcome is inferred from a missing row.

[Working balances](../../resources/js/shared/working-balances.js) use fixed-point integers. Read confirmed, pendingChange and working separately. Unknown bases stay null except for a newly created local customer or bill with a known origin. Return the snapshot time, stale flag, expiry and contributing operation references. Controls suppress affected reads and writes. No cost or profit balance. A sale of 10 at 1.00 with 4.00 cash gives 6.00 owed. Collecting 2.00 gives 4.00 owed and 6.00 cash. Stock receipt adds quantity only. Complete business validation and live entry belong to later packages. Count observations remain separate.

## Repeatable local check

Use a disposable browser profile and a fresh loopback port only. From the repository root run `python -m http.server 8794 --bind 127.0.0.1 --directory public`. Open http://127.0.0.1:8794/assets/pwa/locked.html and run this in developer tools. It uses synthetic data only. Reload and repeat to read the existing result without another sale.

```js
(async () => {
    if (location.origin !== 'http://127.0.0.1:8794') throw Error('Use the isolated test origin');
    const trust = await import('/assets/js/shared/offline-trust.js');
    const { localWork } = await import('/assets/js/shared/local-work.js');
    const id = '40000000-0000-4000-8000-000000000001';
    const product = '30000000-0000-4000-8000-000000000001';
    const profiles = await trust.profiles();
    if (profiles.some(p => p.id !== id)) throw Error('Use an empty test profile');
    if (!profiles.length) await trust.setup(id, 'Fixture', '', '123456', async () => ({
        id, device: crypto.randomUUID(), marker: id, version: '1',
        server_time: '2026-12-30 08:00:00', until: '2027-01-01 08:00:00',
        rights: { permissions: ['inventory.view','inventory.intake','sale.view','sale.record'] },
        profile_key: btoa('A'.repeat(32))
    }));
    const session = await trust.unlock(id, '123456');
    const work = localWork(session, () => true);
    if (!profiles.length) {
        await work.replaceBase({ profile: id, device: session.grant.device, complete: true,
            marker: id, generation: crypto.randomUUID(), cursor: '1', lastSequence: '40',
            asOf: '2026-12-30T08:00:00Z', stock: false, cash: false, covered: [],
            rows: [{ kind: 'stock', id: product, amount: '100.0000' }] });
        for (const n of [5, 3, 20]) {
            const sale = n !== 20;
            const item = { product_public_id: product, quantity: n + '.0000', observed_unit: 'pack' };
            const draft = await work.saveDraft([sale ?
                { type: 'sale.complete', payload: { cash_amount: n + '.00', transfer_amount: '0.00',
                    items: [{ ...item, observed_price: '1.00', unit_selling_price: '1.00' }] } } :
                { type: 'intake.receive', payload: { intake_kind: 'RECEIPT',
                    items: [{ ...item, unit_cost: '0.500000' }] } }]);
            const [x,y] = await Promise.all([work.confirm(draft), work.confirm(draft)]);
            if (x.reference !== y.reference) throw Error('Duplicate slip');
        }
    }
    await work.rebuild();
    return work.balance('stock', product);
})()
```

Expect 100.0000 confirmed, +12.0000 pending change, 112.0000 working and three pending references across both runs. Stop the static server after testing.

## Engineering evidence and review

Chromium on loopback with synthetic grants and built assets passed the following checks.

- Upgrade a v1 profile and grant. Confirm both survive. Leave a sale editable and verify stock stays at 100.
- Confirm one revision in two tabs. Observe one reference. Sell 5 and 3, receive 20. Restart the browser with the server offline and verify 112. Rebuild twice. Apply a base of 95 covering the first sale twice. Verify 112 and cash 8.00.
- Throw QuotaExceededError while adding an effect. Verify three prior commands, sequence 43 and an editable draft. Limit origin quota to one byte and verify a refused save with prior work intact.
- Switch to a second user on the same Device. Verify independent stock of 100 and next sequence 44. Check a private phone is omitted, unknown stock stays null, blind stock is refused and deadline expiry prevents edits.
- Reject stale revisions. Fail the second half of a linked customer and fully paid sale. Verify no partial command. Confirm a valid credit pair, inspect reciprocal links and check bill and customer balances after collection.

PHPUnit passed 44 tests with 216 assertions. Eight existing Phase 8 and 9 contract scripts and the asset build passed. Physical phone storage pressure, power interruption, live server exchange and Owner acceptance remain unverified. Record browser, device, revision and observed results during review. Never use production data for these fixtures.
