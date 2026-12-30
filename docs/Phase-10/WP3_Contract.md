# WP3 — Trust and offline authorisation

The Owner accepted [WP2](WP2_Verification.md) on 30 December 2026. Baseline main 460f89bf. Apply D02, D03, D07, D17–19 and the [WP1 protocol](WP1_Protocol.md). Use ShopContext, Shield password confirmation, DeviceQuery proof, CommercialAccess root locks, AccessGate entitlement and Audit. Never accept a browser role or Device UUID as authority. Keep PIN verification local. Provision and renew only after fresh online authentication. Invalidate on Device recovery and both revoke paths.

Store isolated encrypted metadata per provision. PIN reset must rewrap the same protected key. Reject replacement on key mismatch. No destructive reset, raw password storage, new online session via PIN, business data, outbox or offline trading. Known loss of authority locks affected local access. Ordinary expiry preserves protected read access. See WP3_Verification.md for tests.
