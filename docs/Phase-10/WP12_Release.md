# WP12 release and closure record

**1 January 2027 · HOLD · Phase 10 remains open**

[WP11 accepted](../acceptance/2027-01-01-phase-10-wp11-owner-acceptance.md) · [Evidence V01–V22](WP12_Evidence.md) · [Measurements](WP12_Capacity.md) · [Test lab](WP12_Lab.md) · [Trader guide](WP12_Trader_Guide.md) · [Backend connectivity](WP12_Connectivity.md)

## Security and privacy review

- DeviceController uses authenticated routes under shop/sync. Config/Filters includes the sync prefix in CSRF coverage. SensitiveRateLimitFilter assigns separate read and submission limits. No new endpoint, production writer or permission was enabled. Recheck real session expiry, cookie attributes, CSRF rotation and rate limiting through both deployed hosts.
- OfflineTrust::confirmedProfile checks device proof, active user and provision, membership binding, marker and permission snapshot. RecoveryCheck uses ControlScopeGuard::lockForExchange. Empty preflight can proceed for an expired period with the original identity. It grants no access to fresh records. Detailed comparison requires a current plan and grant. OperationExchange independently checks immutable evidence, permission, generation and timing. Missing or disputed results cannot be silently reposted.
- The worker only caches listed public assets. Browser checks refused private routes offline. The locked shell clears personal views when hidden. Local ciphertext, PIN controls and grant expiry cannot revoke an isolated phone immediately or replace missing local data. Recheck device loss and shared-phone privacy under field conditions.
- Treat pending counts as last reported. Support may collect shop and installation references, masked actor reference, times, version, original operation IDs and status. Never request passwords, PINs, device proof, evidence tokens, raw IndexedDB, personal customer lists or complete HTTP logs. Inspect server and proxy logs for redaction before pilot. Keep incident evidence restricted. Audit support access, decisions and corrective actions.

## Deployment and stop procedure

1. Confirm backup restoration and retained encryption keys. Verify the migration register in dependency order and the five [Phase 10 SQL equivalents](../database/sql/phase-10). Apply migrations or the matching SQL once. WP11 and WP12 add no server migration. Verify older v1 readers. Keep a compatible release available.
2. Deploy server validation before matching built assets. Start with writes disabled. Validate shell, scoped refresh, blind counts, device recovery and cross-shop denials. Close old tabs naturally. Never downgrade a migrated local database.
3. Close all unresolved integrity, privacy and security issues and the regression gaps in the register. Repeat the full matrix on both intended hosts and real phones. The existing expense, trading, movement and count switches are development/testing only. A production pilot requires a separately authorised rollout path. Do not change the production environment to development.
4. After pilot authorisation identify participating shops, devices, people, escalation contact and stop authority. Verify each installation and person. Reconcile opening stock, debt, cash and transfer evidence. Record outage, recovery, close and final count in each shop before expansion.
5. Stop immediately for disclosure, duplicate or lost effect, invalid authority, inaccessible pending work, broken count locks or altered finalized evidence. Contact operators directly. Pause new entries, preserve pending evidence and retain authorised lookup. Pilot switches can also gate lookup. Do not disable access indiscriminately with outstanding work. A disconnected phone can continue within its existing grant.
6. Restore compatible code and assets together. Reconcile outstanding operations before any data restore. Follow [WP11 recovery](WP11_Contract.md) for a fresh generation. Recheck decisions and balances per shop, document each correction and rerun failing cases before restart.

## Support desk

Ask what was last saved, which phone and user were involved, whether a receipt appeared and whether the phone was online. Check owner device status and receipt by original reference. If another person's record is first, have that person sign in separately. For a missing receipt after restore, quarantine the installation and follow the recovery checklist. For a count hold, let the owner inspect the active session before release. Never suggest a second payment or sale, clearing browser storage, sharing credentials or moving cookies.

## Closure

| Decision | State |
|---|---|
| Engineering evidence | Local runs recorded. Seven legacy scripts and field checks remain open. |
| Pilot, deployment and rollback rehearsal | Pending on intended hosting, both domains and representative hardware |
| Security and integrity sign-off | Pending review and retest |
| Owner acceptance of Phase 10 | Pending explicit decision on the completed register |

Record future run date, revision, people, shop, device, evidence location, discrepancies, reviewer and owner decision in the master register. Merging this package alone does not close the phase.
