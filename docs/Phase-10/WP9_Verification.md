# WP9 verification

[Contract](WP9_Contract.md) · [V14](Phase_10_Traceability_and_Verification.md)

Use the disposable WP7 and WP8 installation with two devices, two users, a second shop and a separate tenant. Keep the original encryption key. Use synthetic data. Preserve all receipt and browser evidence.

1. Save work offline. Compare pending totals with confirmed records. Drop a reply and retry the original operation. Check one effect. Interrupt refresh and acknowledgement separately.
2. Leave an earlier record for another user. Check privacy and sign back in as that user to resume. Repeat with a revoked device and a blind count.
3. Change a product from ₦1,000 to ₦1,200 after a staff sale. Check the old and new prices. Attempt staff approval. Change the price again before owner approval. Reload and confirm once. Retry and check one sale, one decision and the original refusal.
4. Collect the same final ₦5,000 on two devices. Verify the second collection has no confirmed effect. Try a foreign, unrelated or reversed payment. Match the correct reference after checking actual cash. Do not allocate the money again.
5. Fail a predecessor. Check the blocked child. Record a reasoned decision. Fail Audit separately and verify rollback. Refresh the original device and verify its decision.
6. Inspect owner and Platform views with missing, old and partial device reports. Check that diagnostics expose no business details. Test phone, tablet, desktop and keyboard navigation.

## Installation and recovery

1. Follow [WP8 setup](WP8_Verification.md). Back up the disposable database and encryption key. Apply the CreateSyncReviews migration once before enabling the new app. For manual installations use [the equivalent SQL](../database/sql/phase-10/20261231_090000_sync_reviews.sql) instead. Check both new tables and both nullable device cursor columns. Do not apply both paths.
2. Keep offline.tradingPilot enabled only in development or testing for sales and matching scenarios. Run npm run build if building locally. Close earlier tabs, reopen under the new worker and use **Download or refresh records** for each profile. Keep the same origin and browser data.
3. In **Shop devices**, use **Check records on this phone** and enter the profile PIN. As the owner use **Check records for review** to compare evidence. Return to the original profile and send or refresh after deciding. Check the original refusal and separate decision. Refresh after a correction to see the confirmed sale.
4. For recovery preserve the browser, keys, receipts, resolutions, audit and schema. Stop new activity and check outstanding records before rolling back compatible app assets. The down migration refuses to discard review data or reports.

## Isolated verification

- PHP 8.4 PHPUnit completed 48 tests and 408 assertions. No coverage driver was available. PlatformAccessTest::testOfflineCreditChain exercises staff denial, price changes during review, Audit rollback, replay, payment matching, disposition, proof and diagnostic separation on SQLite.
- The frontend build and ten Node contract scripts passed. Run node tests/contracts/phase10-wp9.mjs for status wording, retry, cleanup and generated file parity.
- Chromium with simulated HTTP and real IndexedDB exercised the pending acknowledgement, removal of refused effects, receipt of an owner decision, prior-user privacy and resumption. Keyboard review submitted only the action, reference, reason and fingerprint. The form fit 340, 768 and 1280 pixel viewports. WP6–WP8 sender, sales and movement checks also passed.
- V14 remains open for deployment verification. Test native MySQL 8.4 constraints and concurrent decisions, actual authenticated HTTP including tenant isolation, revocation, physical devices and the scenarios above before acceptance. No production rollout.
