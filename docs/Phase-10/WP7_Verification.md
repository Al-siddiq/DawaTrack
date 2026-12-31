# WP7 — Sales, credit and debt payments

[Contract](WP7_Contract.md) · [V08–V13](Phase_10_Traceability_and_Verification.md) · [Permissions](../security/permission-catalogue.md)

## Prepare a disposable shop

1. Start from [WP6](WP6_Verification.md) with the receipt migration, MySQL 8.4, existing sales, debt and inventory tables, the original encryption key and a finalised opening cash count. WP7 adds no migration. Use synthetic data and a separate database. These commands write real transactions to that database.
2. Set `offline.tradingPilot = true` only on a dedicated development or testing installation. The switch applies to the installation. Production rejects the commands. The expense switch is independent. Build with `npm run build`, serve over HTTPS or localhost, close old tabs and reopen after installation.
3. Prepare two registered devices and profiles with sale, inventory, customer and debt rights. Set each PIN. In **Shop devices**, choose **Download or refresh records** and wait for confirmation. Repeat after enabling the flag or changing access. Use an active bag of rice priced at ₦1,000 with 10 in stock and a known cost.
4. Open the app at the shop root without internet and unlock. Alternatively, open **Test shop · Open saved records** from unfinished sales or a new customer payment on a prepared, controlled page. The signed-in pilot sends while open. The cold shell locks on reconnection. Sign in as the original user and use **Shop devices** to check and send, then refresh. A review notice may require another refresh. Never re-enter a pending record through the ordinary online form.

## Record actual results before acceptance

| Check | Expected evidence |
|---|---|
| Save a basket with two lines, close, unlock and resume. Edit and review. | No receipt, stock or money before confirmation. One sale after confirmation. A reprint creates no new command. |
| Sell 7 bags for ₦7,000. Take ₦1,000 cash and ₦1,000 by transfer. Create a customer for the balance. | Two receipts in order for customer then sale. Two tender rows and a ₦5,000 bill. No bank settlement claim. Fully paid sales cannot create a customer. |
| Collect ₦2,000 before sending the sale. Refresh twice. | One collection follows its sale. The operation maps to the server bill. ₦3,000 remains each time. Reopen the local slip to check its confirmed reference. |
| Select an existing bill, then change the amount due elsewhere before sending. Try an inactive customer with an outstanding bill. | Changed allocations need review. No redistribution. Existing debt can still be repaid by an inactive customer. Without allocation permission only a single unambiguous open bill is offered per customer. |
| Have both devices collect the same final ₦5,000. Repeat a successful request after losing its reply. | One settlement. The competing payment stays available for review. Replay returns the original result. |
| Submit a failed customer, then separately accept a customer and deactivate the product before the sale arrives. | Failed dependencies cannot post. An accepted customer survives a failed sale. Refresh and reuse that customer. No partial draft or movement. |
| Change price to ₦1,200 after saving at ₦1,000. Repeat with and without original and current override rights. Change bag to carton separately. | Only authorised prices survive. No silent repricing or incompatible unit posting. |
| From 10 bags sell 7 and 6 on different devices. Compare with online sales in a fresh fixture. | Both post. Stock ends at −3. Compare sale lines, cost snapshots, movements, cash, transfers, receivables, payment allocations, Audit and change feed. |
| Interrupt Audit and publication separately. Retry after restoring service. Test blocked devices, another user, expired access and open controls. | No partial posting, skipped sequence, cross-profile disclosure or control bypass. Reconcile by original ID. |
| Disable the pilot, refresh and repeat in production configuration with test data. | Trading commands unavailable. Normal online forms remain independent. Corrections stay online. |

## Evidence and recovery

The automated PHP suite uses a SQLite adapter with decimal formatting for small fixtures. PlatformAccessTest::testOfflineCreditChain exercises the real exchange and participants serially. Browser checks used Chromium with simulated API responses. Native MySQL locking, simultaneous physical devices, authenticated deployment and printer behaviour remain manual checks. Record only redacted references, outcomes and counts.

Drain and check pending work before disabling the pilot. Preserve the key, v4 stores, receipts, evidence and sequences. If sending is interrupted, restore compatible assets and pilot configuration on the same isolated origin. Do not clear data or submit a second copy.
