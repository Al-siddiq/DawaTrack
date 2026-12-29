# WP2 — Delivery and verification

[Contract](WP2_Contract.md) · [WP1 accepted](../acceptance/2026-12-29-phase-10-wp1-owner-acceptance.md) · [Master cases](Phase_10_Traceability_and_Verification.md)

## What ships

Shop sign-in provides browser installation instructions and a native button when offered. Signed-in users can find instructions under Shop devices. Installation does not register a trusted Device or authorise offline entry. The manifest uses verified host branding with same-origin 192 and 512 pixel fallback icons. The original green and gold D mark is a default, replaceable through existing Shop branding. Admin does not receive Shop install controls.

The manual worker is built from resources/pwa via npm run build. The build hashes the worker source and four public files. Install uses one cache batch with exact content integrity, omitted credentials and no redirects. Only static CSS and icon requests can use those cached assets directly. A failed GET navigation to the exact root can display the cached neutral lock screen. The hash fragment is client-side, so opening a saved Shop tab also works. The screen contains no scripts, account state or saved Shop information. Try again navigates to the server. No PIN, business data, synchronization or offline entry ships here.

Deploy the worker and assets together at the origin root over HTTPS. Serve the worker as JavaScript with revalidation and the files unchanged. Disable CDN transformations that alter decoded bytes. Leave /manifest.webmanifest and /brand-assets/ available on the same host. Keep authentication, API and Admin network-only. Do not cache redirects or personalized pages at the proxy. If an update fails, restore a matched release and close old tabs once work is safe. Do not clear browser storage. An existing working worker stays active while a replacement waits. The first visit must be online. Browser removal of cached files can require a new online visit.

## Engineering checks

- PHP 8.4, PHPUnit 42 tests and 203 assertions passed. The eight existing Phase 8/9 UI scripts passed. Built frontend assets and checked PHP syntax.
- Invoked the manifest controller with an isolated SQLite in-memory fixture. Verified default icons and a verified North Shop host with a versioned custom 192 icon and same-origin 512 fallback. Confirmed manifest MIME and absence of the CSRF header on that public response.
- Exercised real generated assets with a synthetic loopback Shop page in Chromium 133. Installed, inspected exactly four cache entries, returned a real 403, corrupted a CSS update, closed the browser, restarted the same profile without a responding server and opened /#sales at 340×600. The previous styled lock page and icon loaded. Login, Admin, API, unknown and query-bearing navigation did not receive the fallback. Restoring connectivity and pressing Try again reopened the online fixture.

These checks do not certify live Shield sessions, real host mapping, physical-device installation prompts, iOS behaviour or full application startup against production infrastructure. No migrations. V02 is partial until Owner checks. WP5 owns the complete data-readiness portion.

## Manual checklist — pending

Use a test Shop on the platform and a verified custom domain with different branding. Record revision, UTC, host, OS/browser, role, outcome, redacted evidence and reviewer per run.

| ID | Action | Expected result |
|---|---|---|
| 1 | Open /login in a supported secure browser. Expand the install instructions. Cancel the prompt and sign in. | Prompt cancellation does not interrupt sign-in. Browser-menu instructions remain available. |
| 2 | Install from each host using Android and desktop. Check Safari Share on iPhone. Open the shortcut online. | Name, icon and launch origin match that host. Normal authentication still applies. |
| 3 | Remove custom icons on a test Shop or use one without them. Inspect the manifest. | Both default sizes load on the current origin. Public metadata carries no CSRF header. |
| 4 | After successful preparation close all windows, disconnect and reopen from the shortcut. Repeat at phone and tablet widths. | A readable locked screen appears. No user details, Shop balances, PIN or offline sales promise. |
| 5 | Press Try again offline, then reconnect and retry with an expired session. | Still locked on network failure. Online sign-in is required when the session expired. |
| 6 | Test login, MFA, Admin, API, unknown paths, root with a query and POST while disconnected. Check Cache Storage after logout. | No fallback for those requests and no stored credentials or API responses. Only four public files in the active shell cache. |
| 7 | Open Admin login and workspace. Test an unsupported browser or insecure non-local test host. | No Admin install controls. Normal online use is independent of installation. |
| 8 | In staging break one new asset, then repair it while a Shop tab remains open. Close tabs and relaunch. | Bad release does not displace the current worker. Good release waits without forced reload and activates after old clients close. |
| 9 | Test first visit without internet, then online with blocked storage. | No promise of availability before a successful install. Online sign-in can continue when storage fails. |
| 10 | Change Shop branding on a test host and refresh after manifest revalidation. | Correct new versioned URLs and host identity. Installed icon refresh timing depends on the browser. |
