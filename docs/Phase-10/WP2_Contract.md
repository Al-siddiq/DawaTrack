# WP2 — Installation and startup contract

The Owner accepted [WP1](WP1_Verification.md) and requested WP2. [Plan](Phase_10_Strategic_Implementation_Plan.md) decisions D04, D08, D11–12, D17, D20 and D26–27 apply. WP1 merged into the planning branch after its merge to main. Restore the three accepted documents unchanged from 83ba1121.

## Boundaries

- Shop sign-in and workspace offer installation on the current origin. Preserve the existing host resolver and root start URL. Platform Admin stays online. Keep login and accounts usable if installation is unsupported or fails.
- Before first launch require HTTPS or a trusted local development origin, static assets and a successful worker installation. Only the exact root Shop navigation may receive the locked fallback on network failure. Do not replace real HTTP responses. Other routes, query-bearing URLs, API, authentication and writes remain network-only.
- Precache the generic locked page, its style and default mark as one integrity-checked release. Never download the authenticated workspace for offline rendering. No profile, CSRF token, credentials, business data, runtime responses, Vue, Dexie or Admin assets in the shell cache. No external fonts or scripts. Use the manifest for public host-specific installation branding. Keep the locked page neutral across host changes.
- A failed update must preserve the working release. Defer takeover until old clients close. No automatic reload, storage clearing or upgrade of user records.
- WP3 owns unlock, WP4 local records and WP5 scoped readiness. No offline transaction or preparation claim here. See [verification](WP2_Verification.md) for release checks.
