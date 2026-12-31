# WP8 — Stock and money movements

[Plan](Phase_10_Strategic_Implementation_Plan.md) · [Commands](WP1_Operation_Catalogue.md) · [WP7 acceptance](../acceptance/2026-12-31-phase-10-wp7-owner-acceptance.md) · [Verification](WP8_Verification.md)

The starting revision was f1dddc21, integrated as 1b8c5c9a. The opt-in verification installation reuses WP4 storage, WP5 download, WP6 exchange and WP7 entry points. Existing online workflows remain available. No migration, new grant or production rollout.

| Command | Authority and local effect | Server handling |
|---|---|---|
| C04 intake.receive | inventory.intake. Add quantities only. | IntakeDraftService::receiveDraft creates a receipt and ordered lines. IntakePostingService::postLocked locks products and positions in ID order, checks observed units and supplied versions, and applies InventoryDecimal costing in line order per product. |
| C05 stock.remove | inventory.adjust. Subtract quantity only. | ManualMovementService::recordLocked accepts damaged, expired or owner stock use from this transport. SensitiveReason and InventoryProjection validate reason and sign. Missing positions or changed products need review. |
| C06 money.expense | financial.view and financial.record. Subtract on the selected channel. | MovementRecordingService::submitMovement uses ExpenseInput normalization and the existing posting participant. |
| C07 money.withdraw and C08 money.introduce | Same financial permissions plus original and current Primary Owner. Subtract or add respectively. | Recheck membership before receipt lookup and again on posting. Use the same type-specific delta and fingerprint as the online actions. |

DeviceController::exchange gates each family independently. OperationEnvelope rejects additional fields and noncanonical precision. OperationExchange owns the transaction, device sequence, grant and dependencies. A business refusal rolls back the complete effect before storing its outcome. Infrastructure failures roll back the receipt too. Retry unchanged after lookup. Generated stock references accompany the local resource ID. Changes and Audit carry the operation ID.

The signed-in LocalTrading dialog and offline unlock shell share movements.js. Only authorised downloaded products appear. The review shows the entered purchase costs to the person receiving stock. localWork.movementHistory projects quantities, channels, references and outcomes without costs, notes or explanations. The encrypted command remains available to its original sender. Working stock uses the existing overlay until a covered refresh. An unknown money base stays unknown.

Excluded offline actions include opening balances, product edits, thresholds, missing stock, corrections, reversals, replacement deliveries and reconciliation adjustments. A sale, stock withdrawal and cash withdrawal remain separate events. WP9 owns exception resolution.
