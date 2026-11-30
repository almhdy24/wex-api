# WEX order and money logic audit (Phase 1.7)

Source of truth in code: `app/Services/OrderStateMachine.php` (table), `OrderService`, `PaymentProofService`, `CouponService`.
Every rule below names the test that proves it. Tests were mutation-checked (the rule was broken once and the named test failed).

## 1. Order state machine: ONE transition table

Statuses (8): `pending_payment`, `payment_review`, `confirmed`, `ready_for_pickup`, `out_for_delivery`, `completed`, `cancelled`, `expired`.
Terminal: `completed`, `cancelled`, `expired` (no exit). Every transition is a compare-and-set on the previous status inside a transaction, writes an `order_events` row, and (for admin changes) an audit log entry.

| # | From | To | Actor | Trigger | Side effects |
|---|---|---|---|---|---|
| 1 | (new) | pending_payment | customer | POST /orders | atomic stock decrement (`stock_quantity >= qty` conditional UPDATE), price + rate snapshot, `lock_expires_at = now + lock_hours` (default 4 h), coupon use claimed, event `order_created`, notification |
| 2 | pending_payment | payment_review | customer | POST /orders/{no}/payment-proof (lock still open) | private proof file (re-encoded, EXIF stripped), event, customer notification "proof received" |
| 3 | payment_review | payment_review | customer | replacement proof while review is pending (lock still open, max 5 uploads/h) | new proof row, event; no status change |
| 4 | payment_review | confirmed | admin, staff | POST /admin/orders/{no}/proofs/{id}/review approve (or PATCH status, see gap G1) | proof marked approved, event `payment_approved`, notification + email, stock stays reserved |
| 5 | payment_review | pending_payment | admin, staff | proof rejected while lock still open | proof rejected with note, event `payment_rejected`, customer can upload again |
| 6 | payment_review | expired | admin, staff | proof rejected after lock expired | stock restored, coupon use released, event `payment_rejected` |
| 7 | payment_review | pending_payment / expired | admin | POST /admin/orders/{no}/reset-orphan (review state without any pending proof) | to pending_payment if lock open, else expired + stock restored; events `orphan_order_reset` / `orphan_order_expired` |
| 8 | pending_payment | expired | system | lazy check on any read/act, or `orders:expire` cron, when `lock_expires_at` passed | stock restored, coupon use released, event `order_expired` |
| 9 | pending_payment | cancelled | customer | POST /orders/{no}/cancel | stock restored, coupon use released, `cancelled_reason` |
| 10 | pending_payment, payment_review | cancelled | admin, staff | PATCH /admin/orders/{no}/status | stock restored once, coupon use released, notification |
| 11 | confirmed | ready_for_pickup | admin, staff | PATCH status (pickup orders only) | notification + email |
| 12 | confirmed | out_for_delivery | admin, staff | PATCH status (delivery orders only) | courier name/phone stored, notification + email |
| 13 | confirmed | completed | admin, staff | PATCH status (skips fulfilment step, see G2) | notification + email |
| 14 | ready_for_pickup, out_for_delivery | completed | admin, staff | PATCH status | notification + email |
| 15 | confirmed, ready_for_pickup, out_for_delivery | cancelled | admin, staff | PATCH status | stock restored once, coupon use released, notification |

Illegal everywhere else, including every move out of a terminal state and `pending_payment -> confirmed/completed` (review cannot be skipped by transition table; see G1 for the PATCH caveat), `confirmed -> pending_payment`, pickup -> `out_for_delivery`, delivery -> `ready_for_pickup`. Illegal moves return 409 `CONFLICT` and change neither status nor stock.

Enforcement: `OrderService::updateOrderStatus`, `casStatus`, lazy expiry and customer cancel all call `OrderStateMachine::assertCanTransition` (added in Phase 1.6; before that only the admin PATCH path used the table and the other paths hard-coded their source status).

Proof: `tests/unit/OrderStateMachineTest.php` (all 64 from/to pairs against the table above, stock-restore matrix, delivery-type rule); `tests/feature/OrderLockAndTransitionTest.php` (HTTP 409 + contract, terminal orders stay closed, no double restore); `tests/feature/OrderIntegrityTest.php` (concurrent cancel restores once, pickup cannot go out for delivery, cannot approve proof of cancelled order).

## 2. Price lock

- Prices are snapshotted at order time (unit price SDG, AED rate, discount); later rate or product price edits never change an existing order. Proof: `OrderLockAndTransitionTest::testPlacedOrderKeepsItsPricesWhenRateAndProductChange`, `OrderTotalsCharacterizationTest`.
- Lock window = setting `lock_hours` (default 4). Expiry is evaluated lazily (every read/act on the order) and by cron `orders:expire`. Proof: `OrderTest::testPriceLockLazyExpiryRestoresStock`.
- Admin extension: 1 to 72 h, counted from max(now, current expiry), only while `pending_payment`/`payment_review`; an expired order cannot be revived. Proof: `OrderLockAndTransitionTest::testExpiredLockCannotBeExtendedOrRevived`, `testLockStillOpenExtendsFromNow`, `OrderTest::testAdminCanExtendPriceLock`.
- Proof upload after expiry is refused (409). Proof: `OrderLockAndTransitionTest::testProofUploadAfterLockExpiryIsRefused`.

## 3. Stock

- Reservation at order creation, inside the transaction, with a conditional `UPDATE ... WHERE stock_quantity >= ?` (takes the row write lock on MySQL; no oversell under concurrency). Insufficient stock -> 409, nothing reserved. Proof: `OrderTest::testCreateOrderPickupWithAtomicStockReservation`, `testInsufficientStockRejectsOrderWithConflict`.
- Release exactly once on cancel/expire from any non-terminal status (CAS on status guards double restore). Proof: `OrderStateMachineTest::testStockRestoreMatrix`, `OrderLockAndTransitionTest::testCancelRestoresStockExactlyOnce`, `OrderIntegrityTest::testConcurrentCancelDoesNotRestoreStockTwice`, `testCancelFromReadyForPickupRestoresStock`.

## 4. Idempotency

`Idempotency-Key` header (8-64 chars `[A-Za-z0-9_-]`), unique per user (unique index `user_id, idempotency_key`). Replay returns the original order, reserves stock once and consumes no second coupon use; a concurrent duplicate is stopped by the unique index. Proof: `OrderNotesIdempotencyTest::testReplayReturnsOriginalAndReservesStockOnce`, `testSameKeyForAnotherUserIsAnotherOrder`, `testBadKeyIsRejected`, `testUniqueIndexBlocksConcurrentDuplicate`, `OrderIntegrityTest::testDoubleSubmitWithSameIdempotencyKeyCreatesOneOrder`, `CouponsTest::testIdempotentReplayDoesNotConsumeASecondUse`.

## 5. Coupons

`total = roundUp(subtotal - app_discount - coupon_discount + delivery_fee, step)`; percent applies on top of the app discount; fixed never takes an order to 0 (at most base-1). Code normalised upper case, unique. Rules: active flag, start/end window, minimum total, global `max_uses` and per-user limit; redemption is inside the order transaction (conditional `used_count < max_uses` UPDATE), rollback gives the use back, cancel/expire releases once (`released_at`). `/coupons/validate` is throttled 20/60 s (code guessing). Admin delete is refused once redeemed. Proof: `CouponsTest` (percent, fixed, quote equals order, validate endpoint, min total/window/inactive, max uses across users, per-user limit, rollback, cancel releases once, idempotent replay, admin CRUD), `SecurityHardeningTest::testRouteHasThrottleFilter` (coupon validate).

## 6. Other rules with tests

Error contract `ErrorContractTest`, `tests/error_contract_check.php`; spec validation `SpecValidatorTest`, `SpecEngineTest`; search normaliser `ArabicNormalizationTest`, `ArabicSearchTest`; deletion/purge `AccountDeletionRequestTest`, `AccountDeletionTest`, `AccountPurgeTest`, `AccountExportTest`; reviewer account `ReviewerAccountTest`; N+1 guards `QueryCountTest`; uploads `UploadSafetyTest`, `ImageUploadHardeningTest`; CORS/cookie CSRF/throttles `SecurityHardeningTest`.

## 7. Logic gaps (status after the Phase 1 review round)

- G1 FIXED (R-04): the status PATCH refuses `payment_review -> confirmed` unless an approved proof exists; cancelling closes pending proofs. Proof: `OrderLockAndTransitionTest::testPatchCannotConfirmWithoutApprovedProofAndCancelClosesPendingProof`.
- G2 (low, open): `confirmed -> completed` is allowed directly (walk-in sales); the customer gets no "ready" notification.
- G3 FIXED (R-05): `payment_review` orders unanswered for `review_sla_hours` (default 72) are cancelled by cron task `orders:review-timeout` (stock, coupon released, proof closed); one account can hold at most `max_open_orders` (default 10) unpaid orders. Proof: `OrderLockAndTransitionTest::testReviewLeftUnansweredPastTheSlaIsCancelledAndStockReleased`, `OrderNotesIdempotencyTest::testOpenUnpaidOrdersAreCapped`.
- G4 FIXED (R-06): the request body is fingerprinted (`orders.idempotency_hash`); the same key with another body returns 409 `IDEMPOTENCY_KEY_REUSED`; replays carry `Idempotent-Replayed: true`; `/reorder` accepts the header too. Proof: `OrderNotesIdempotencyTest::testReplayAddsHeaderAndDifferentBodyIsRejected`.
- G5 (low, open): customers cannot cancel once a proof is uploaded (`payment_review`); product decision.
- G6 (low, open): no refund state or ledger.
- G7 (low, open): order statuses are `Config\Wex` string constants, not a PHP 8.1 enum; the table above is test-locked.
- G8 (info): product price is read before the atomic stock UPDATE without `FOR UPDATE`; always snapshotted consistently on the order.
- G9 FIXED (R-03): account purge defers while an order is confirmed/ready/out for delivery, cancels unpaid orders through OrderService first, and retention only reduces completed/cancelled/expired orders. Proof: `AccountPurgeTest::testPurgeIsDeferredWhileAnOrderIsBeingFulfilled`, `testUnpaidOrdersAreCancelledWithStockRestored`, `testReduceOnlyTouchesFinishedOrders`.

## Round C 5.1: leak test injection proof
tests/feature/PublicPriceLeakTest.php scans every public and customer response with Tests\Support\Libraries\LeakScanner.
Proof it fails on a leak: a temporary `'price_aed' => 1` added to PublicProductPresenter made it fail with
"GET /api/v1/products leaks a reference price / rate key"; the presenter was restored and the test is green.
Rounding behaviour change (reviewed): final price = reference x rate rounded to the NEAREST price_rounding_step (default 5000, was: round up to 100);
the app discount is applied as "amount after discount rounded to the grid" so subtotal - discount - coupon + delivery = total exactly.
