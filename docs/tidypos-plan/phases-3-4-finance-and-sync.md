# Phases 3–4 — Financial Integrity, Concurrency, and Synchronization

Status: Phase 3 `[~]` In progress and authorized; Phase 4 `[ ]` not started or authorized.

## Phase 3 durable activity log

- 2026-10-21: user explicitly authorized Phase 3 after the broader payment-void browser acceptance passes.
- 2026-10-22: focused real-browser payment-void scenario passed (1 test; 11.7 seconds test time, 28.8 seconds total), satisfying the transition condition. The transition is synchronized in `docs/tidypos-plan/phase-2-status-addendum.md` and `docs/engineering-roadmap.md`.
- Phase 3 starts with section 3.1 contract discovery and explicit approval. No invariant, historical-pricing, or concurrency implementation will be marked complete before the applicable contract decision is documented and verified.
- 2026-10-22 initial five-action audit: `CalculateCartTotals` currently computes tax on pre-discount gross (`sub_total + addon_total`) and subtracts discount afterward for both exclusive and inclusive modes; monetary outputs are rounded to two decimals only at return boundaries. `CalculateSecureOrderMathAction` reconstructs prices/line totals for callers that invoke it, but `CreateOrderAction` and `UpdateOrderAction` themselves persist DTO totals and prices without recalculation.
- 2026-10-22 initial ledger/concurrency audit: `CreateOrderAction` validates only proposed payment sum against DTO total; `UpdateOrderAction` appends new payments without checking persisted-plus-new payments and does not lock the order; `ProcessPaymentAction` calculates balance and inserts outside a database transaction and without an order lock. Existing payment rows are preserved during update, which is the correct ledger-history direction but is not yet sufficient for concurrent safety.
- 2026-10-22 caller audit: online POS and offline synchronization invoke secure recalculation before persistence. Pending order requests store that secured payload and acceptance later persists the approved snapshot with acceptance date. Direct action invocation remains an unsafe boundary, so centralization must preserve approved-request/historical snapshots rather than blindly applying current catalog prices.
- 2026-10-22 rule-source audit: current UI/helper semantics define payment types `1..5` as Cash, UPI, Card, Cheque, and Bank Transfer, but persistence actions do not enforce the set. `resolveFinancialYearId()` uses the transaction date's configured range and falls back to the configured default. Status 4 is Returned/Voided: new positive collection is blocked; negative refund still requires `payment_refund` and an existing store-owed ledger balance.
- 2026-10-22 parity discovery: Vue and PHP intentionally calculate tax on gross before discount. However, Vue submits `taxable_amount = cartTotal - cartTax`, which includes the discount effect, while authoritative PHP stores pre-discount taxable gross. Secure recalculation currently masks this at sync time, but preview/payload semantics are inconsistent and require alignment after contract approval.
- Characterization command `herd php artisan test tests/Unit/CalculateCartTotalsTest.php tests/Feature/CreateOrderActionTest.php` passed on 2026-10-22: 5 tests, 24 assertions, 10.70 seconds. This proves the current baseline only, not Phase 3 correctness.
- 2026-10-22 schema/edit audit: monetary columns are existing `DOUBLE(15,2)` fields. Existing edits load historical values, but secure math reprices lines from the current catalog for users without override permission. Paid-order customer/date edits can currently create inconsistent attribution.
- 2026-10-24 approval: after the assistant stated that the user's instruction to “continue” would be treated as approval of the recommended contract, the user said “continue.” The contract below is therefore approved for Phase 3 implementation.
- 2026-10-24 first payment-boundary batch: `ProcessPaymentAction` now centrally requires `payment_create`, additionally requires `payment_refund` for negative amounts, rejects non-finite/zero amounts and payment types outside 1–5, rounds payment/balance values half-up to two decimals, and performs order lock, payment read-lock, balance validation, and insertion in one database transaction. Syntax passed, and `herd php artisan test tests/Feature/Livewire/OrderMutationAuthorizationTest.php` passed 20 tests and 39 assertions in 50.10 seconds.
- 2026-10-24 direct action evidence: added `ProcessPaymentActionTest` for missing `payment_create`, unsupported type, zero amount, and half-up rounding with persisted metadata. `herd php artisan test tests/Feature/ProcessPaymentActionTest.php tests/Feature/Livewire/OrderMutationAuthorizationTest.php` passed 24 tests and 48 assertions in 14.98 seconds; both changed PHP files passed syntax checks. This verifies the standalone payment/refund boundary only; creation/update aggregate payment checks remain open.
- 2026-10-24 totals-engine batch: `CalculateCartTotals` now validates tax mode/rate, finite non-negative prices/add-ons/discount, and positive quantities; rounds unit, extended-line, aggregate tax, discount, and final values half-up to two decimals; and caps discount at the pre-discount payable amount. Existing tax-on-pre-discount behavior remains unchanged. Syntax passed and the pre-existing calculator suite passed 3 tests and 18 assertions in 7.58 seconds.
- 2026-10-24 totals edge evidence: added line half-up rounding, negative-discount rejection, payable-amount discount cap, and non-positive quantity tests. Calculator suite passed 7 tests and 26 assertions in 8.22 seconds. Combined payment/totals checkpoint passed 31 tests and 74 assertions in 15.97 seconds.
- 2026-10-24 creation-boundary first run: pre-transaction empty-line, quantity, price, creation-payment amount/type, rounded aggregate, and overpayment validation was added. Syntax passed. Existing `CreateOrderActionTest` then had 1 pass and 1 failure because its deliberately negative-payment fixture also has no details, so the new empty-order message preceded the established negative-payment message. No persistence defect was reported.
- 2026-10-24 creation compatibility correction: payment validation now precedes line validation while all checks remain before transaction/sequence writes, preserving the established negative-payment message. `CreateOrderActionTest` passed 2 tests and 6 assertions in 8.38 seconds. The combined Phase 3 checkpoint passed 33 tests and 80 assertions in 23.75 seconds.
- 2026-10-24 creation invariant evidence: attempted additions to the existing creation test were reverted before execution, so no coverage was claimed from that attempt. Added isolated `CreateOrderFinancialInvariantTest`; together with `CreateOrderActionTest`, 6 tests and 14 assertions passed in 9.63 seconds, covering empty-order rejection before persistence, non-positive quantity, unsupported payment type, half-up overpayment comparison, normal creation, and negative creation payment.
- 2026-10-24 restored focused checkpoint: after restoring and verifying the missing roadmap evidence, `herd php artisan test tests/Feature/CreateOrderActionTest.php tests/Feature/CreateOrderFinancialInvariantTest.php tests/Feature/ProcessPaymentActionTest.php tests/Feature/Livewire/OrderMutationAuthorizationTest.php tests/Unit/CalculateCartTotalsTest.php` passed 37 tests and 88 assertions in 16.77 seconds.
- 2026-10-24 update-boundary audit: `UpdateOrderAction` has one caller (`PosScreen`) and no dedicated tests. It updates an unlocked passed model, trusts client `payment_id` markers, allows paid-order customer/date changes and status-4 financial edits, appends payment types without aggregate balance validation, and uses order date rather than posting date for new payments. This batch will lock order then persisted payments, enforce paid-order attribution/date immutability and status-4 edit rejection, validate lines and only genuinely new payment rows, require `payment_create` for appended collections, validate persisted-plus-new balance, update unpaid order financial year with order date, and post new payments today. Historical line matching/pricing remains a separate batch because detail DTOs have no stable detail ID.
- 2026-12-31 recovery checkpoint: migration to a new laptop revealed that the Phase 1–3 working tree had never been committed beyond `890976a` on `phase-1/customer-identity`. Created `recovery/old-laptop-phase1-3` without resetting, pulling, cleaning, or stashing. Recovery staging will preserve tracked source/tests/docs and intentional untracked production files, including tracked build output, while excluding accidental PsySH captures `all())`/`count())`, stale `PHASE1_EMERGENCY_HANDOFF.md`, and local one-off `phase1_inventory.php`. Changed/untracked-file secret-pattern scan reported no credential material; verification and staged review are required before commit/push.
- 2026-12-31 recovery build verification: `npm run build` passed with Vite 6.4.3, 97 transformed modules, and 57 PWA precache entries; tracked production assets were regenerated from the recovered source before staging.











## Approved Phase 3 financial contract

1. Retain existing tax-on-pre-discount-gross behavior. Exclusive total is gross plus tax minus discount; inclusive total is gross minus discount with tax extracted from gross. Reject negative discount and cap it at the pre-discount payable amount.
2. Use two-decimal business values with finite numeric validation and half-up rounding at authoritative unit/add-on, extended-line, aggregate tax/discount/total, payment, and balance boundaries; do not perform schema-wide conversion.
3. Allow only payment IDs 1 Cash, 2 UPI, 3 Card, 4 Cheque, and 5 Bank Transfer.
4. Positive collection requires `payment_create`; negative amount is an actual refund and additionally requires `payment_refund`; zero is rejected. Refunds cannot exceed the authoritative store-owed balance. Persisted payment history is authoritative and immutable. Balance validation and insertion occur in one transaction under an order lock.
5. Returned/voided status 4 blocks positive collection and financial/cart edits, but permits authorized, bounded append-only refunds. Payment voids remain linked equal-and-opposite reversals.
6. Order financial year derives from effective order date; each payment/refund/reversal derives from its posting date. Date-range resolution is authoritative with existing default fallback. Once a payment exists, order date and order financial year are immutable.
7. Unchanged historical lines preserve stored price and tax basis; quantity changes retain stored unit price. New lines/add-ons use current catalog price. Explicit price changes require `order_price_override`. Existing tax snapshot is retained on edit; deliberate authorized discount/cart changes recalculate with the stored tax mode/rate. Historical inactive/deleted items remain displayable but cannot be newly added.
8. New offline lines use current server price unless override is authorized. Server repricing must be surfaced as an adjustment; approved request snapshots survive acceptance. Detailed queue conflict outcomes remain Phase 4 scope.
9. Once any payment exists, order customer is immutable. New payment/refund rows snapshot current order customer; historical payment rows are never rewritten. Before payment, authorized editing may change customer.
10. A negative computed balance is a refund obligation, not a refund. Only an authorized negative append-only payment row is an actual refund. Forged negative creation payments are rejected.
11. Writers lock order first and payments second. Aggregate edits use a revision token covering header, lines, add-ons, and payments; stale edits conflict. Financial side effects use idempotency keys for safe lost-response replay.





# Phase 3 — Unify Financial Rules and Protect Concurrent Writes

Main areas: `CreateOrderAction.php`, `UpdateOrderAction.php`, `ProcessPaymentAction.php`, `CalculateSecureOrderMathAction.php`, `CalculateCartTotals.php`.

## 3.1 Approve the financial contract first

- [x] Discount application approved: tax is calculated on pre-discount gross.
- [x] Inclusive-tax treatment approved: extract tax from gross, then subtract discount.
- [x] Exclusive-tax treatment approved: add tax to gross, then subtract discount.
- [x] Rounding precision approved: two-decimal business values under the existing schema.
- [x] Rounding points approved: half-up at authoritative unit/add-on, line, aggregate, payment, and balance boundaries.
- [x] Allowed payment types approved: IDs 1–5 only (Cash, UPI, Card, Cheque, Bank Transfer).
- [x] Refund authorization approved: `payment_create` plus `payment_refund` for negative entries.
- [x] Refund limits approved: no more than the authoritative store-owed balance.
- [x] Voided-order behavior approved: no positive collection or cart/financial edits; bounded authorized refunds remain allowed.
- [x] Financial-year assignment approved: order effective date for header; posting date for each ledger entry.
- [x] Historical-price treatment approved: preserve stored basis for unchanged/quantity-changed historical lines; current price for new lines.
- [x] Stale catalog pricing approved: current server price for new offline lines unless an authorized override applies.
- [x] Customer changes on paid orders approved: immutable after any payment exists.
- [x] Accounting-date changes on paid orders approved: immutable after any payment exists.
- [x] Refund obligation distinguished from actual refund: negative computed balance is an obligation; negative ledger row is the refund.


## 3.2 Common financial invariants

- [ ] Recalculate authoritative values on server.
- [x] Reject empty orders at both shared totals and creation persistence boundaries; verified no order is inserted.
- [x] Reject invalid quantities at shared totals and creation persistence boundaries.

- [ ] Reject invalid references.
- [ ] Reject unsupported payment types.
- [ ] Validate persisted payment history plus proposed new payments.
- [ ] Never trust client-submitted historical payments.
- [ ] Put balance checks and payment insertion in one transaction.
- [ ] Lock order during balance-sensitive operations.
- [ ] Use consistent locking order/protocol across writers.
- [ ] Preserve payment history.
- [ ] Define customer attribution after edits.
- [ ] Define financial-year attribution after edits.
- [x] Document money representation without schema-wide conversion: approved two-decimal half-up business values over existing `DOUBLE(15,2)` storage; verified calculator/payment boundaries, with no schema conversion.


## 3.3 Historical pricing

- [ ] Unchanged historical line preserves approved basis.
- [!] Approve quantity-change historical pricing.
- [ ] New line uses approved current pricing.
- [ ] Explicit override requires permission and validation.
- [!] Approve existing-discount preservation/change rule.
- [ ] Display inactive/deleted items historically and control further changes.
- [!] Approve historical-tax preservation/recalculation rule.
- [ ] Frontend preview matches backend contract.

## 3.4 Concurrency and safe retries

- [ ] Test two cashiers collecting same remaining balance.
- [ ] Test edit racing with payment.
- [ ] Test two editors saving same order.
- [ ] Test request edit racing with approval.
- [ ] Test commit followed by lost response.
- [!] Design revision mechanism covering order aggregate, related lines, and payments.
- [ ] Do not rely only on top-level timestamp if children can change independently.
- [ ] Add safe retry semantics for financial/workflow side effects.

## Phase 3 completion gate

- [ ] Creation, editing, payments, and refunds use one approved contract.
- [ ] Contract holds under normal use, retries, and concurrency.

# Phase 4 — Complete the Offline Synchronization Lifecycle

Improve existing batching, UUID, retry, and cross-tab locking rather than replacing them.

## 4.1 Structured processing

- [ ] Validate order batches explicitly.
- [ ] Validate nested payloads explicitly.
- [ ] Return per-item success outcome.
- [ ] Return per-item approval-required outcome.
- [ ] Return per-item validation-failure outcome.
- [ ] Return per-item permission-failure outcome.
- [ ] Return per-item conflict outcome.
- [ ] Return per-item retryable-server-failure outcome.
- [ ] Do not convert every server error into permanent failure.
- [!] Define supported older payload/client window.
- [ ] Preserve compatibility for supported queued payloads.
- [ ] Concurrent duplicate submissions remain idempotent.
- [!] Define replay behavior for soft-deleted orders.
- [ ] Preserve UUIDs through request editing/approval.
- [!] Define local `pending_approval` resolution.
- [ ] Retain queue ownership/work after auth expiry.
- [ ] Add request timeouts.
- [ ] Add server-reachability checks.
- [ ] Treat `navigator.onLine` as a hint only.
- [ ] Verify cross-tab lock renewal.
- [ ] Verify cross-tab lock expiration.
- [ ] Verify cross-tab lock recovery.
- [ ] Provide manual recovery for exhausted retries.

## 4.2 Coordinate online editing and offline records

- [ ] Older queued request cannot overwrite newer server edit.
- [ ] Approved request resolves to resulting order consistently.
- [ ] Rejected Sync Manager request uses online-only editor.
- [ ] Server-backed request never reopens through creation checkout.
- [ ] Unsynchronized new-order correction remains a distinct creation workflow.

## 4.3 Essential scenarios

- [ ] Server commits and response is lost.
- [ ] Connection drops midway through batch.
- [ ] Token expires during synchronization.
- [ ] Two tabs synchronize together.
- [ ] Customer succeeds but order fails.
- [ ] Rejected request is edited online and resubmitted.
- [ ] Approved record receives replay.
- [ ] Deleted record receives replay.
- [ ] Browser upgrade encounters legacy unowned work.

## Phase 4 completion gate

- [ ] Every queue state has a defined meaning.
- [ ] Every queue state has a safe recovery path.