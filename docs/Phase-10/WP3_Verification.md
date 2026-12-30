# WP3 — Device trust, PIN and offline authorisation

[Contract](WP3_Contract.md) · [WP2 acceptance](../acceptance/2026-12-30-phase-10-wp2-owner-acceptance.md) · [Master cases V03–04 and V09](Phase_10_Traceability_and_Verification.md)

## Installation and recovery

1. Back up the database and existing protected encryption configuration together. Rehearse on an isolated MySQL copy with the Phase 7 Device schema. Confirm tenant_memberships and registered_devices have the documented unsigned keys and the Device scope index.
2. Apply 2026-12-30-100000_CreateOfflineUserProvisions via CI4 migrations **or** the [paired SQL](../database/sql/phase-10/20261230_100000_offline_user_provisions.sql) once. Confirm uq_offline_member_identity, both scope foreign keys, the Device/membership unique pair and deadline check. Inspect partial DDL before retry. Preserve populated grants on rollback. Disable setup and restore compatible application assets and server code together. Never clear browser data as a repair.
3. Keep the existing secure CI4 encryption key of at least 32 bytes. Do not generate a replacement for an existing installation. The profile key derives from this secret and the permanent provision UUID. Rotation needs a separate key migration before rollout. A mismatched recovery key refuses local replacement. Retain the original protected configuration and encrypted data for recovery.
4. Build via npm run build and deploy PHP, public assets and worker together over HTTPS. Close previous tabs after saving work. The WP2 four-file cache now includes three additional public files for Dexie, PIN logic and the lock page script. No API or user data is stored in Cache Storage.
5. The Owner registers the browser under Shop devices. Each user signs in on that browser, opens Shop devices and chooses Set, renew or reset my offline PIN. Choose a short non-sensitive nickname visible to others, confirm the account password and enter the same 6–12 digit PIN twice. Only the password goes to Shield. Repeat online to renew or recover after five failed attempts.

## Implementation and limits

DeviceController and OfflineTrust reuse authenticated ShopContext, DeviceQuery, CommercialAccess, AccessGate and transaction-bound Audit. Device revocation, credential recovery, staff deactivation or credential reset, revoked grants, former Owner replacement, Owner recovery and Shop or Tenant restrictions invalidate affected provisions within the administrative transaction. Version markers allow other members of the same browser to learn that an earlier profile is no longer valid without reading its grants. Issuance and renewal are audited. Expiry is enforced locally and logged when an expired active grant is next renewed. There is no scheduled expiry writer.

Dexie DawaTrackTrust v1 stores profiles and versioned grants. A random 16-byte salt and PBKDF2-SHA256 with 600,000 iterations derive a non-exportable AES-GCM wrapping key. Authenticated decryption verifies the PIN. The separate profile key encrypts each grant with an independent random IV and origin/profile/version binding. A password-confirmed reset wraps the same key and preserves older evidence. Public metadata includes nickname, opaque references, time anchors and attempt count. This is limited browser protection. Isolate the phone itself. Local storage deletion can lose data, and a disconnected device cannot learn about server changes immediately.

The earlier of 72 hours or plan end is binding. Status checks on Shop launch, focus and reconnection can lock or shorten access. A clock rollback below the saved checkpoint requires validation. Client time cannot establish transaction eligibility. PIN unlock opens a protected profile only. No business data is downloaded and no offline business operation is enabled. WP4–6 own those capabilities.

## Evidence

PHPUnit passed 44 tests and 216 assertions, including deadline, proof, renewal, evidence recovery, permission marker changes and Platform revocation on an isolated SQLite fixture. This fixture strips MySQL lock syntax. Eight existing Phase 8/9 UI contract scripts passed. Chromium 133 against local generated assets with simulated grants exercised Vue setup and renewal, browser restart, rejection of the old PIN, retained encrypted versions, five failures and persistent lockout, a second user, clock rollback and a known local block. Real Shield, MySQL migration and lock behaviour, actual shared phones and deployment are pending.

## Manual checks

Use synthetic accounts on staging. Record revision, host, UTC, role, Device, result, redacted evidence and reviewer for each case. No credentials in screenshots.

| ID | Exercise | Expected |
|---|---|---|
| 1 | Inspect metadata on migrated MySQL, try foreign membership/device references and duplicate pair. | Invalid combinations refused. |
| 2 | Try unregistered browser, wrong password, other account, missing CSRF and repeated requests. | No grant, no secret disclosure, shared throttle applies. |
| 3 | Register and set a PIN. Inspect network and browser stores. | PIN stays local. No plaintext password, grant or key at rest. |
| 4 | Provision two users, disconnect, restart and switch profiles. | Separate individual PINs. Switching locks previous view. |
| 5 | Fail five attempts across reloads and tabs. Try valid PIN then use online recovery. | Locked user needs password confirmation. Other user unaffected. |
| 6 | Renew, restart and verify previous and replacement PINs. | Only new PIN works. Earlier protected grant retained. |
| 7 | Background the page, return, then stay inactive five minutes. | Private view locks in each case. |
| 8 | Check 72-hour and earlier plan limits, reverse the clock and refresh status. | View only at expiry or uncertainty. No local extension. |
| 9 | Revoke through Owner and Platform separately, then test Device recovery. | Old credentials or grants invalid and prior profiles lock on status refresh. |
| 10 | Remove a grant, deactivate staff, reset credentials or transfer ownership. | Affected old authority cannot be reused after contact. |
| 11 | Suspend then reactivate a Shop or Tenant. | Previous grant stays revoked. Explicit setup required. |
| 12 | Break Audit, interrupt setup, exhaust storage and attempt restoration with mismatched key in isolation. | Audit failure rolls back issuance. No false confirmation or destructive local reset. |
| 13 | Inspect shell cache and attempt offline sale, Admin entry and changing permissions. | Seven public files only. No Shop records, administrative access or trading via PIN. |
