<?php

namespace App\Services;

use App\Entities\Order;
use App\Entities\OrderEvent;
use App\Entities\OrderItem;
use App\Exceptions\ApiException;
use App\Exceptions\ConflictException;
use App\Exceptions\ForbiddenException;
use App\Exceptions\NotFoundException;
use App\Exceptions\ValidationFailedException;
use App\Libraries\PhoneValidator;
use App\Libraries\OrderEventTypes;
use App\Models\OrderEventModel;
use App\Models\OrderItemModel;
use App\Models\OrderModel;
use App\Models\PaymentProofModel;
use App\Models\ProductModel;
use App\Models\ShippingZoneModel;
use App\Models\UserModel;
use Config\Database;
use Config\Wex;

/**
 * OrderService
 *
 * Handles order creation, atomic stock reservations, dual price-lock enforcement,
 * status transitions, reorders, and order timelines.
 */
class OrderService
{
    /** Customer order note cap (characters), after sanitising. */
    public const NOTE_MAX = 500;

    protected OrderModel $orders;
    protected OrderItemModel $orderItems;
    protected OrderEventModel $orderEvents;
    protected ProductModel $products;
    protected ShippingZoneModel $shippingZones;
    protected PaymentProofModel $paymentProofs;
    protected UserModel $users;
    protected PricingService $pricingService;
    protected SettingService $settingService;
    protected NotificationService $notificationService;
    protected PaymentAccountService $paymentAccountService;
    protected CouponService $couponService;

    public function __construct(
        ?OrderModel $orders = null,
        ?OrderItemModel $orderItems = null,
        ?OrderEventModel $orderEvents = null,
        ?ProductModel $products = null,
        ?ShippingZoneModel $shippingZones = null,
        ?PaymentProofModel $paymentProofs = null,
        ?UserModel $users = null,
        ?PricingService $pricingService = null,
        ?SettingService $settingService = null,
        ?NotificationService $notificationService = null,
        ?PaymentAccountService $paymentAccountService = null,
        ?CouponService $couponService = null
    ) {
        $this->orders                = $orders ?? new OrderModel();
        $this->orderItems            = $orderItems ?? new OrderItemModel();
        $this->orderEvents           = $orderEvents ?? new OrderEventModel();
        $this->products              = $products ?? new ProductModel();
        $this->shippingZones         = $shippingZones ?? new ShippingZoneModel();
        $this->paymentProofs         = $paymentProofs ?? new PaymentProofModel();
        $this->users                 = $users ?? new UserModel();
        $this->pricingService        = $pricingService ?? new PricingService();
        $this->settingService        = $settingService ?? new SettingService();
        $this->notificationService   = $notificationService ?? new NotificationService();
        $this->paymentAccountService = $paymentAccountService ?? new PaymentAccountService();
        $this->couponService         = $couponService ?? new CouponService();
    }

    /**
     * Create a new customer order with atomic stock reservation and price lock.
     *
     * @param int $userId Authenticated customer ID
     * @param array<string, mixed> $data Request payload
     * @throws ValidationFailedException|ConflictException
     */
    public function createOrder(int $userId, array $data): array
    {
        // Guard 1: Are orders enabled?
        // '' (a bug-era JSON false) must also close ordering, not only '0'.
        if (!SettingService::isOn($this->settingService->get('orders_enabled', '1'), true)) {
            $msg = (string) $this->settingService->get('orders_disabled_message', 'استقبال الطلبات متوقف مؤقتًا.');
            throw new ValidationFailedException($msg, ['orders' => $msg]);
        }

        // Guard 2: Are there active payment accounts?
        $activeAccounts = $this->paymentAccountService->getActiveAccounts();
        if (empty($activeAccounts)) {
            throw new ValidationFailedException('لا يتوفر حساب دفع حالياً. اتصل بالمحل لإتمام الطلب.', [
                'payment_accounts' => 'لا توجد حسابات دفع مفعلة حالياً.',
            ]);
        }

        $orderType = $data['order_type'] ?? null;
        if (!in_array($orderType, Wex::DELIVERY_TYPES, true)) {
            throw new ValidationFailedException('اختر الاستلام من المحل أو التوصيل.', [
                'order_type' => 'نوع الطلب مطلوب ويجب أن يكون pickup أو delivery.',
            ]);
        }

        // Validate items
        $items = $data['items'] ?? [];
        if (!is_array($items) || empty($items)) {
            throw new ValidationFailedException('يجب إضافة منتج واحد على الأقل للطلب.', [
                'items' => 'قائمة المنتجات فارغة.',
            ]);
        }

        // Contact phone
        $rawPhone = $data['contact_phone'] ?? '';
        $normalizedPhone = PhoneValidator::normalizeSudanPhone($rawPhone);
        if (!$normalizedPhone) {
            throw new ValidationFailedException('رقم الهاتف للتواصل غير صحيح.', [
                'contact_phone' => 'أدخل رقمًا سودانيًا صحيحًا (09 أو 01).',
            ]);
        }

        // Delivery specifics
        $shippingZone = null;
        $deliveryFeeSdg = 0;
        $deliveryAddress = null;

        if ($orderType === Wex::DELIVERY_TYPE_DELIVERY) {
            $zoneId = (int) ($data['shipping_zone_id'] ?? 0);
            $shippingZone = $this->shippingZones->find($zoneId);
            if (!$shippingZone || !$shippingZone->is_active) {
                throw new ValidationFailedException('منطقة التوصيل المحددة غير متوفرة حالياً.', [
                    'shipping_zone_id' => 'منطقة التوصيل غير صالحة.',
                ]);
            }

            $deliveryAddress = trim((string) ($data['delivery_address'] ?? ''));
            if (mb_strlen($deliveryAddress) < 5) {
                throw new ValidationFailedException('أدخل عنوان التوصيل بالتفصيل.', [
                    'delivery_address' => 'أدخل عنوان التوصيل بالتفصيل.',
                ]);
            }

            $deliveryFeeSdg = (int) $shippingZone->fee_sdg;
        }

        $couponCode = isset($data['coupon_code']) && is_string($data['coupon_code']) && trim($data['coupon_code']) !== ''
            ? $data['coupon_code'] : null;

        $customerNote = isset($data['customer_notes']) && is_scalar($data['customer_notes'])
            ? (\App\Validation\Store\StoreRequest::cleanText((string) $data['customer_notes'], self::NOTE_MAX, true) ?: null)
            : null;

        // Consolidate duplicate products if any
        $consolidatedItems = [];
        foreach ($items as $item) {
            $productId = (int) ($item['product_id'] ?? 0);
            $qty = (int) ($item['quantity'] ?? 1);
            if ($productId <= 0 || $qty <= 0) {
                continue;
            }
            if (($consolidatedItems[$productId] ?? 0) + $qty > Wex::MAX_QUANTITY_PER_PRODUCT) {
                throw new ValidationFailedException('الحد الأقصى للكمية لكل منتج هو 10 قطع.', [
                    'quantity' => 'لا يمكن طلب أكثر من 10 قطع من نفس المنتج.',
                ]);
            }
            $consolidatedItems[$productId] = ($consolidatedItems[$productId] ?? 0) + $qty;
        }

        if (empty($consolidatedItems)) {
            throw new ValidationFailedException('قائمة المنتجات في الطلب غير صالحة.');
        }

        // Canonical fingerprint of the request: the same Idempotency-Key must always carry the same checkout.
        $canon = $consolidatedItems;
        ksort($canon);
        $requestHash = hash('sha256', json_encode([
            $canon, (string) ($data['order_type'] ?? ''), (int) ($data['shipping_zone_id'] ?? 0),
            strtoupper(trim((string) ($data['coupon_code'] ?? ''))), trim((string) ($data['delivery_address'] ?? '')),
            trim((string) ($data['contact_phone'] ?? '')),
        ], JSON_UNESCAPED_UNICODE));

        // Idempotency: a replay of the same checkout returns the original order.
        $idempotencyKey = isset($data['idempotency_key']) ? trim((string) $data['idempotency_key']) : '';
        if ($idempotencyKey !== '') {
            if (!preg_match('/^[A-Za-z0-9_-]{8,64}$/', $idempotencyKey)) {
                throw new ValidationFailedException('مفتاح منع التكرار غير صالح.', [
                    'idempotency_key' => 'يجب أن يتكون المفتاح من 8 إلى 64 حرفًا أو رقمًا.',
                ]);
            }
            $existing = $this->findByIdempotencyKey($userId, $idempotencyKey);
            if ($existing) {
                return $this->replayOrder($existing, $userId, $requestHash);
            }
        } else {
            $idempotencyKey = null;
        }

        // R-05: bound how much stock one account can hold with unpaid orders.
        $maxOpen = max(1, (int) $this->settingService->get('max_open_orders', 10));
        if ($this->orders->where('user_id', $userId)->whereIn('status', [Wex::ORDER_STATUS_PENDING_PAYMENT, Wex::ORDER_STATUS_PAYMENT_REVIEW])->countAllResults() >= $maxOpen) {
            throw new ConflictException('لديك عدد كبير من الطلبات غير المكتملة. أكمل الدفع أو ألغِ بعضها أولًا.');
        }

        // DB Transaction for atomic stock reservation and order creation
        $db = OrderTransaction::begin();

        try {
            // Snapshot rate and pricing parameters
            $rateSdg         = $this->pricingService->getCurrentRateSdg();
            $discountPercent = $this->pricingService->getAppDiscountPercent();
            $roundingStep    = $this->pricingService->getRoundingStepSdg();

            $orderItemsToInsert = [];
            $lowStockProducts = [];
            $lowStockThreshold = (int) $this->settingService->get('low_stock_threshold', 2);
            $subtotalAed = 0;
            $subtotalSdg = 0;

            foreach ($consolidatedItems as $productId => $qty) {
                // Fetch product with lock/check
                $product = $this->products->find($productId);
                if (!$product || !$product->is_active) {
                    throw new ConflictException("أحد الأجهزة في طلبك غير متوفر حالياً.");
                }

                // Atomic stock decrement: UPDATE products SET stock_quantity = stock_quantity - ? WHERE id = ? AND stock_quantity >= ?
                $db->query(
                    'UPDATE products SET stock_quantity = stock_quantity - ?, updated_at = ? WHERE id = ? AND stock_quantity >= ?',
                    [$qty, gmdate('Y-m-d H:i:s'), $productId, $qty]
                );

                if ($db->affectedRows() !== 1) {
                    throw new ConflictException("الكمية المطلوبة من «{$product->name}» غير متوفرة.");
                }

                $newStock = (int) $product->stock_quantity - $qty;
                if ((int) $product->stock_quantity > $lowStockThreshold && $newStock <= $lowStockThreshold) {
                    $lowStockProducts[] = [
                        'id'   => (int) $productId,
                        'name' => (string) $product->name,
                    ];
                }

                $unitPriceAed = (int) $product->price_aed;
                $itemPricing = $this->pricingService->calculateOrderItemPrices(
                    priceAed: $unitPriceAed,
                    rateSdg: $rateSdg,
                    quantity: $qty,
                    roundingStep: $roundingStep
                );

                $subtotalAed += $itemPricing['line_total_aed'];
                $subtotalSdg += $itemPricing['line_total_sdg'];

                $orderItemsToInsert[] = [
                    'product_id'            => $productId,
                    'product_name_snapshot' => $product->name,
                    'product_type_snapshot' => $product->type,
                    'unit_price_aed'        => $unitPriceAed,
                    'quantity'              => $qty,
                    'line_total_aed'        => $itemPricing['line_total_aed'],
                    'unit_price_sdg'        => $itemPricing['unit_price_sdg'],
                    'line_total_sdg'        => $itemPricing['line_total_sdg'],
                ];
            }

            $totals = $this->pricingService->calculateOrderTotals(
                subtotalAed: $subtotalAed,
                rateSdg: $rateSdg,
                discountPercent: $discountPercent,
                deliveryFeeSdg: $deliveryFeeSdg,
                roundingStep: $roundingStep,
                subtotalSdg: $subtotalSdg
            );

            // Coupon: claims a use under the coupon row lock inside THIS transaction (rolled back with the order).
            $coupon = null;
            if ($couponCode !== null) {
                $coupon = $this->couponService->redeem($couponCode, $userId, $totals['subtotal_sdg'], $totals['subtotal_sdg'] - $totals['discount_sdg']);
                $totals = $this->pricingService->calculateOrderTotals(
                    subtotalAed: $subtotalAed,
                    rateSdg: $rateSdg,
                    discountPercent: $discountPercent,
                    deliveryFeeSdg: $deliveryFeeSdg,
                    roundingStep: $roundingStep,
                    subtotalSdg: $subtotalSdg,
                    couponDiscountSdg: $coupon['discount_sdg']
                );
            }

            // Compute price lock expiry time
            $lockHours = (int) $this->settingService->get('lock_hours', 4);
            $nowTime = time();
            $lockExpiresAt = gmdate('Y-m-d H:i:s', $nowTime + ($lockHours * 3600));

            // Generate unique readable order number: WEX-YYMMDD-XXXX
            $orderNumber = $this->generateOrderNumber();

            // Insert Order
            $order = new Order([
                'order_number'                  => $orderNumber,
                'user_id'                       => $userId,
                'status'                        => Wex::ORDER_STATUS_PENDING_PAYMENT,
                'delivery_type'                 => $orderType,
                'shipping_zone_id'              => $shippingZone?->id,
                'delivery_address'              => $deliveryAddress,
                'delivery_phone'                => $normalizedPhone,
                'customer_note'                 => $customerNote,
                'rate_sdg_snapshot'             => $rateSdg,
                'app_discount_percent_snapshot' => $discountPercent,
                'subtotal_aed'                  => $totals['subtotal_aed'],
                'subtotal_sdg'                  => $totals['subtotal_sdg'],
                'discount_sdg'                  => $totals['discount_sdg'],
                'delivery_fee_sdg'              => $totals['delivery_fee_sdg'],
                'total_sdg'                     => $totals['total_sdg'],
                'coupon_id'                     => $coupon['coupon_id'] ?? null,
                'coupon_code'                   => $coupon['code'] ?? null,
                'coupon_discount_sdg'           => $totals['coupon_discount_sdg'],
                'lock_expires_at'               => $lockExpiresAt,
                'idempotency_key'               => $idempotencyKey,
                'idempotency_hash'              => $idempotencyKey !== null ? $requestHash : null,
                'created_at'                    => gmdate('Y-m-d H:i:s', $nowTime),
                'updated_at'                    => gmdate('Y-m-d H:i:s', $nowTime),
            ]);

            $orderId = $this->orders->insert($order);
            // In a transaction a duplicate key can return false without throwing.
            if (!$orderId || !$db->transStatus()) {
                throw new \RuntimeException('Could not save order');
            }
            if ($coupon !== null) {
                $this->couponService->recordRedemption($coupon['coupon_id'], $userId, (int) $orderId, $totals['coupon_discount_sdg']);
            }

            // Insert Order Items
            foreach ($orderItemsToInsert as $itemData) {
                $itemData['order_id'] = $orderId;
                if (!$this->orderItems->insert(new OrderItem($itemData))) {
                    throw new \RuntimeException('Could not save order item');
                }
            }

            // Insert initial timeline event
            $eventMeta = [
                'lock_hours'      => (int) $lockHours,
                'lock_expires_at' => gmdate('Y-m-d\TH:i:s\Z', strtotime($lockExpiresAt)),
            ];
            $this->orderEvents->record(new OrderEvent([
                'order_id'      => $orderId,
                'from_status'   => null,
                'to_status'     => Wex::ORDER_STATUS_PENDING_PAYMENT,
                'actor_user_id' => $userId,
                'event_type'    => \App\Libraries\OrderEventTypes::STORED_ORDER_CREATED,
                'meta'          => json_encode($eventMeta),
                'note'          => 'أُنشئ الطلب وثُبّت السعر لمدة ' . \App\Libraries\ArabicDuration::hours($lockHours),
                'created_at'    => gmdate('Y-m-d H:i:s', $nowTime),
            ]));

            OrderTransaction::commit($db);
        } catch (\Throwable $e) {
            if (!$db->transRollback()) {
                throw $e;
            }

            // A concurrent request with the same key won the unique index: return its order.
            if ($idempotencyKey !== null) {
                $winner = $this->findByIdempotencyKey($userId, $idempotencyKey);
                if ($winner) {
                    return $this->replayOrder($winner, $userId, $requestHash);
                }
            }
            throw $e;
        }

        // Send order created notification
        try {
            $tpl = \Config\PushTemplates::render('order_created', ['order_number' => $orderNumber]);
            $this->notificationService->notify(
                userId: $userId,
                type: 'order_created',
                title: $tpl['title'],
                body: $tpl['body'],
                orderId: (int) $orderId,
                emailTemplate: 'order_created',
                emailPayload: [
                    'order_number'        => $orderNumber,
                    'delivery_type'       => $orderType,
                    'total_sdg'           => $totals['total_sdg'],
                    'lock_expires_at'     => gmdate('Y-m-d H:i', strtotime($lockExpiresAt)),
                    'bank_account_name'   => $this->settingService->get('bank_account_name'),
                    'bank_account_number' => $this->settingService->get('bank_account_number'),
                ],
                pushOptions: [
                    'order_number'          => $orderNumber,
                    'url'                   => "/orders/{$orderNumber}",
                    'expected_order_status' => Wex::ORDER_STATUS_PENDING_PAYMENT,
                ]
            );

            $pushService = new PushService();
            $adminTpl = \Config\PushTemplates::render('admin_new_order', ['order_number' => $orderNumber]);
            $pushService->sendToRole([Wex::ROLE_ADMIN, Wex::ROLE_STAFF], [
                'type'          => 'admin_new_order',
                'title'         => $adminTpl['title'],
                'body'          => $adminTpl['body'],
                'order_id'      => (int) $orderId,
                'order_number'  => $orderNumber,
                'url'           => "/admin/orders/{$orderNumber}",
                'actor_user_id' => $userId,
            ]);

            foreach ($lowStockProducts as $ls) {
                $lsTpl = \Config\PushTemplates::render('admin_low_stock', ['product_name' => $ls['name']]);
                $pushService->sendToRole([Wex::ROLE_ADMIN, Wex::ROLE_STAFF], [
                    'type'  => 'admin_low_stock',
                    'title' => $lsTpl['title'],
                    'body'  => $lsTpl['body'],
                    'url'   => '/admin/products',
                    'tag'   => 'low-stock-' . $ls['id'],
                ]);
            }
        } catch (\Throwable $e) {
            log_message('warning', 'Failed to dispatch order_created notification: {msg}', ['msg' => $e->getMessage()]);
        }

        // Return order detail structure with bank transfer instructions
        return $this->getOrder($orderNumber, $userId);
    }

    private function replayOrder(Order $existing, int $userId, string $requestHash): array
    {
        if (!empty($existing->idempotency_hash) && !hash_equals((string) $existing->idempotency_hash, $requestHash)) {
            throw new \App\Exceptions\IdempotencyKeyReusedException();
        }
        $replayed = $this->getOrder($existing->order_number, $userId);
        $replayed['idempotent_replayed'] = true;

        return $replayed;
    }

    protected function findByIdempotencyKey(int $userId, string $key): ?Order
    {
        return $this->orders
            ->where('user_id', $userId)
            ->where('idempotency_key', $key)
            ->first();
    }

    /**
     * Lazy lock expiry check.
     * If order is pending_payment and current time is past lock_expires_at,
     * atomically marks order as expired, restores reserved stock, and logs timeline event.
     *
     * @return bool True if order was transitioned to expired, false otherwise.
     */
    public function refreshExpiry(Order $order): bool
    {
        if ($order->status !== Wex::ORDER_STATUS_PENDING_PAYMENT) {
            return false;
        }

        $now = time();
        $expiresAt = strtotime($order->lock_expires_at);

        if ($now <= $expiresAt) {
            return false;
        }

        // Atomically update status, restore stock and log the event in ONE transaction:
        // a failure half-way must not leave an expired order whose stock was never released.
        $nowStr = gmdate('Y-m-d H:i:s', $now);

        OrderStateMachine::assertCanTransition(Wex::ORDER_STATUS_PENDING_PAYMENT, Wex::ORDER_STATUS_EXPIRED);
        $db = OrderTransaction::begin();
        try {
            $db->query(
                "UPDATE orders SET status = ?, updated_at = ? WHERE id = ? AND status = ?",
                [Wex::ORDER_STATUS_EXPIRED, $nowStr, $order->id, Wex::ORDER_STATUS_PENDING_PAYMENT]
            );
            $expired = $db->affectedRows() === 1;

            if ($expired) {
                $this->restoreStockForOrder((int) $order->id);

                $this->orderEvents->record(new OrderEvent([
                    'order_id'      => $order->id,
                    'from_status'   => Wex::ORDER_STATUS_PENDING_PAYMENT,
                    'to_status'     => Wex::ORDER_STATUS_EXPIRED,
                    'actor_user_id' => null, // system
                    'event_type'    => \App\Libraries\OrderEventTypes::STORED_ORDER_EXPIRED,
                    'meta'          => json_encode(['reason' => 'lock_expired']),
                    'note'          => 'انتهت فترة تثبيت السعر المحددة للطلب وتم إلغاء التثبيت وإعادة المنتجات إلى المخزون.',
                    'created_at'    => $nowStr,
                ]));
            }

            OrderTransaction::commit($db);
        } catch (\Throwable $e) {
            $db->transRollback();
            throw $e;
        }

        if ($expired) {
            $order->status = Wex::ORDER_STATUS_EXPIRED;
            $order->updated_at = $nowStr;

            // Send notification for expired order
            try {
                $tpl = \Config\PushTemplates::render('order_expired', ['order_number' => $order->order_number]);
                $this->notificationService->notify(
                    userId: (int) $order->user_id,
                    type: 'order_expired',
                    title: $tpl['title'],
                    body: $tpl['body'],
                    orderId: (int) $order->id,
                    emailTemplate: 'order_expired',
                    emailPayload: [
                        'order_number' => $order->order_number,
                    ],
                    pushOptions: [
                        'order_number'          => $order->order_number,
                        'url'                   => "/orders/{$order->order_number}",
                        'expected_order_status' => Wex::ORDER_STATUS_EXPIRED,
                    ]
                );
            } catch (\Throwable $e) {
                log_message('warning', 'Failed to dispatch order_expired notification: {msg}', ['msg' => $e->getMessage()]);
            }

            return true;
        }

        return false;
    }

    /**
     * Finds and expires all overdue orders across the system.
     * Executed by the cron worker `orders:expire`.
     *
     * @return int Count of newly expired orders
     */
    public function expireOverdueOrders(int $limit = 100): int
    {
        $nowStr = gmdate('Y-m-d H:i:s');
        $overdueOrders = $this->orders
            ->where('status', Wex::ORDER_STATUS_PENDING_PAYMENT)
            ->where('lock_expires_at <', $nowStr)
            ->orderBy('id', 'ASC')
            ->findAll(max(1, $limit));

        $count = 0;
        foreach ($overdueOrders as $order) {
            if ($this->refreshExpiry($order)) {
                $count++;
            }
        }

        return $count;
    }

    /**
     * R-05: a payment_review order nobody reviewed within `review_sla_hours` (default 72) is cancelled so its
     * stock is not held forever (pending proofs are closed, stock and coupon use released).
     */
    public function expireStaleReviews(int $limit = 50): int
    {
        $hours = max(1, (int) $this->settingService->get('review_sla_hours', 72));
        $cut   = gmdate('Y-m-d H:i:s', time() - $hours * 3600);
        $rows  = $this->orders->where('status', Wex::ORDER_STATUS_PAYMENT_REVIEW)->where('updated_at <', $cut)->orderBy('id', 'ASC')->findAll($limit);
        $n = 0;
        foreach ($rows as $o) {
            try {
                $this->updateOrderStatus(
                    (string) $o->order_number,
                    Wex::ORDER_STATUS_CANCELLED,
                    null, // system actor, no user foreign key
                    'إلغاء تلقائي: لم تتم مراجعة إشعار التحويل خلال المهلة',
                    ['cancelled_reason' => 'review_timeout'],
                    reviewCutoff: $cut,
                );
                $n++;
            } catch (\Throwable $e) {
                log_message('warning', 'review timeout cancel failed for order {id}', ['id' => $o->id]);
            }
        }

        return $n;
    }

    /**
     * Customer cancels an order. Allowed only while status is pending_payment.
     *
     * @throws NotFoundException|ForbiddenException|ConflictException
     */
    public function cancelOrder(string $orderNumber, int $userId, ?string $reason = null): array
    {
        $order = $this->orders->where('order_number', $orderNumber)->first();
        if (!$order) {
            throw new NotFoundException('الطلب غير موجود.');
        }

        if ((int) $order->user_id !== $userId) {
            throw new NotFoundException('الطلب غير موجود.'); // not the caller's order: same answer as a missing one
        }

        // Lazy expiry check
        $this->refreshExpiry($order);

        if ($order->status !== Wex::ORDER_STATUS_PENDING_PAYMENT) {
            throw new ConflictException('يمكن إلغاء الطلب فقط وهو في انتظار التحويل البنكي.');
        }

        $nowStr = gmdate('Y-m-d H:i:s');
        $cancelReason = $reason ? mb_substr(trim($reason), 0, 255) : 'إلغاء من قبل العميل';

        OrderStateMachine::assertCanTransition(Wex::ORDER_STATUS_PENDING_PAYMENT, Wex::ORDER_STATUS_CANCELLED);
        $db = OrderTransaction::begin();

        try {
            $db->query(
                "UPDATE orders SET status = ?, cancelled_reason = ?, updated_at = ? WHERE id = ? AND status = ?",
                [Wex::ORDER_STATUS_CANCELLED, $cancelReason, $nowStr, $order->id, Wex::ORDER_STATUS_PENDING_PAYMENT]
            );

            if ($db->affectedRows() !== 1) {
                throw new ConflictException('تعذّر إلغاء الطلب، قد تكون حالته قد تغيرت بالفعل.');
            }

            // Restore reserved stock
            $this->restoreStockForOrder((int) $order->id);

            // Add timeline event
            $this->orderEvents->record(new OrderEvent([
                'order_id'      => $order->id,
                'from_status'   => Wex::ORDER_STATUS_PENDING_PAYMENT,
                'to_status'     => Wex::ORDER_STATUS_CANCELLED,
                'actor_user_id' => $userId,
                'note'          => 'أُلغي الطلب بطلب من العميل: ' . $cancelReason,
                'created_at'    => $nowStr,
            ]));

            OrderTransaction::commit($db);
        } catch (\Throwable $e) {
            $db->transRollback();
            throw $e;
        }

        return $this->getOrder($orderNumber, $userId);
    }

    /**
     * Reorder from an expired or cancelled order.
     * Creates a fresh new order using current active exchange rate and stock.
     */
    public function reorder(string $orderNumber, int $userId, ?string $idempotencyKey = null): array
    {
        $oldOrder = $this->orders->where('order_number', $orderNumber)->first();
        if (!$oldOrder) {
            throw new NotFoundException('الطلب غير موجود.');
        }

        if ((int) $oldOrder->user_id !== $userId) {
            throw new NotFoundException('الطلب غير موجود.');
        }

        $oldItems = $this->orderItems->where('order_id', $oldOrder->id)->findAll();
        if (empty($oldItems)) {
            throw new ConflictException('لا توجد عناصر في هذا الطلب لإعادة طلبها.');
        }

        $itemsPayload = [];
        foreach ($oldItems as $item) {
            $itemsPayload[] = [
                'product_id' => $item->product_id,
                'quantity'   => $item->quantity,
            ];
        }

        $payload = [
            'order_type'       => $oldOrder->delivery_type,
            'shipping_zone_id' => $oldOrder->shipping_zone_id,
            'delivery_address' => $oldOrder->delivery_address,
            'contact_phone'    => $oldOrder->delivery_phone,
            'customer_notes'   => $oldOrder->customer_note,
            'items'            => $itemsPayload,
        ];
        if ($idempotencyKey !== null && $idempotencyKey !== '') {
            // namespaced by the source order so one key cannot collide with a normal checkout
            $payload['idempotency_key'] = $idempotencyKey;
        }

        return $this->createOrder($userId, $payload);
    }

    /**
     * Retrieve complete order details, items, timeline, and bank transfer info.
     *
     * @throws NotFoundException|ForbiddenException
     */
    public function getOrder(string $orderNumber, ?int $userId = null, bool $isAdminOrStaff = false): array
    {
        $order = $this->orders->where('order_number', $orderNumber)->first();
        if (!$order) {
            throw new NotFoundException('الطلب غير موجود.');
        }

        // Ownership authorization check
        if (!$isAdminOrStaff && (int) $order->user_id !== $userId) {
            throw new NotFoundException('الطلب غير موجود.');
        }

        // Check lazy lock expiry
        $this->refreshExpiry($order);

        // Fetch items
        $items = $this->orderItems->where('order_id', $order->id)->findAll();
        $formattedItems = array_map(function (OrderItem $item) use ($order) {
            $unitPriceSdg = (int) ($item->unit_price_sdg ?? 0);
            $lineTotalSdg = (int) ($item->line_total_sdg ?? 0);
            if ($unitPriceSdg === 0 && !empty($item->unit_price_aed)) {
                $rate = (int) ($order->rate_sdg_snapshot ?? 650);
                $step = $this->pricingService->getRoundingStepSdg();
                $unitPriceSdg = $this->pricingService->convertAedToSdg((int) $item->unit_price_aed, $rate, $step);
                $lineTotalSdg = $unitPriceSdg * (int) $item->quantity;
            }

            return [
                'id'             => $item->id,
                'product_id'     => $item->product_id,
                'name'           => $item->product_name_snapshot,
                'type'           => $item->product_type_snapshot,
                'unit_price_aed' => (int) $item->unit_price_aed,
                'quantity'       => (int) $item->quantity,
                'line_total_aed' => (int) $item->line_total_aed,
                'unit_price_sdg' => $unitPriceSdg,
                'line_total_sdg' => $lineTotalSdg,
            ];
        }, $items);

        // Fetch events timeline
        $events = $this->orderEvents
            ->where('order_id', $order->id)
            ->orderBy('id', 'ASC')
            ->findAll();

        // Admin timeline: who acted (staff name, never a customer's) and the canonical type.
        $actors = [];
        if ($isAdminOrStaff) {
            $actorIds = array_values(array_unique(array_filter(array_map(static fn (OrderEvent $e) => $e->actor_user_id, $events))));
            if ($actorIds !== []) {
                foreach ($this->users->select('id, name, role')->whereIn('id', $actorIds)->findAll() as $a) {
                    $actors[(int) $a->id] = $a;
                }
            }
        }

        $formattedEvents = array_map(function (OrderEvent $e) use ($isAdminOrStaff, $actors) {
            $metaData = null;
            if (!empty($e->meta)) {
                $metaData = is_string($e->meta) ? json_decode($e->meta, true) : $e->meta;
            }
            $stored = (string) ($e->event_type ?: OrderEventTypes::STORED_STATUS_CHANGED);
            $row = [
                'id'          => (int) $e->id,
                'from_status' => $e->from_status,
                'to_status'   => $e->to_status,
                'status_text' => OrderStateMachine::getStatusLabel($e->to_status),
                'type'        => $stored,
                'event_type'  => $stored,
                'meta'        => $metaData,
                'note'        => (string) $e->note,
                'created_at'  => $e->created_at ? gmdate('Y-m-d\TH:i:s\Z', strtotime($e->created_at)) : null,
            ];
            if ($isAdminOrStaff) {
                $actor            = $e->actor_user_id ? ($actors[(int) $e->actor_user_id] ?? null) : null;
                $row['type']       = OrderEventTypes::canonical($stored, (string) $e->to_status);
                $row['actor_type'] = OrderEventTypes::actorType($actor?->role, $actor !== null);
                $row['actor_name'] = $row['actor_type'] === 'staff' ? ((string) $actor->name !== '' ? (string) $actor->name : null) : null;
            }

            return $row;
        }, $events);

        // Staff-only notes, newest first (the customer payload never has this key).
        $notes = [];
        if ($isAdminOrStaff) {
            foreach (array_reverse($formattedEvents) as $fe) {
                if ($fe['event_type'] !== OrderEventTypes::STORED_INTERNAL_NOTE) {
                    continue;
                }
                $notes[] = [
                    'id'          => $fe['id'],
                    'author_name' => $fe['actor_name'],
                    'text'        => $fe['note'],
                    'created_at'  => $fe['created_at'],
                ];
            }
        }

        // Fetch payment proofs
        $proofs = $this->paymentProofs
            ->where('order_id', $order->id)
            ->orderBy('id', 'DESC')
            ->findAll();

        $formattedProofs = array_map(function ($p) use ($order) {
            return [
                'id'               => (int) $p->id,
                'status'           => (string) $p->status,
                'sender_name'      => $p->sender_name,
                'reference_number' => $p->reference_number,
                'review_note'      => $p->review_note,
                'image_url'        => "/api/v1/orders/{$order->order_number}/payment-proof/{$p->id}/image",
                'created_at'       => $p->created_at ? gmdate('Y-m-d\TH:i:s\Z', strtotime($p->created_at)) : null,
                'uploaded_at'      => $p->created_at ? gmdate('Y-m-d\TH:i:s\Z', strtotime($p->created_at)) : null,
                'reviewed_at'      => $p->reviewed_at ? gmdate('Y-m-d\TH:i:s\Z', strtotime($p->reviewed_at)) : null,
            ];
        }, $proofs);

        // Compute unified payment state block
        $paymentBlock = PaymentStateService::computePaymentBlock($order, $formattedProofs);

        // Resolve customer details
        $userObj = $order->user_id ? $this->users->find((int) $order->user_id) : null;
        $customerName = trim((string) ($userObj?->name ?? ''));
        if ($customerName === '') {
            $customerName = trim((string) ($order->delivery_name ?? ''));
        }
        if ($customerName === '') {
            $customerName = trim((string) ($userObj?->phone ?? $order->delivery_phone ?? ''));
        }
        if ($customerName === '') {
            $email = (string) ($userObj?->email ?? '');
            if ($email !== '' && str_contains($email, '@')) {
                $customerName = explode('@', $email)[0];
            }
        }
        if ($customerName === '') {
            $customerName = 'مستخدم #' . ($userObj?->id ?? $order->user_id);
        }
        $customerPhone = trim((string) ($userObj?->phone ?? $order->delivery_phone ?? ''));

        // Calculate lock seconds remaining
        $now = time();
        $expiresAt = strtotime($order->lock_expires_at);
        $secondsRemaining = ($order->status === Wex::ORDER_STATUS_PENDING_PAYMENT)
            ? max(0, $expiresAt - $now)
            : 0;

        // Payment accounts for customer view
        $activeAccounts = $this->paymentAccountService->getActiveAccounts();
        $formattedAccounts = array_map(static function ($acc) {
            return [
                'id'             => (int) $acc->id,
                'bank_name'      => (string) $acc->bank_name,
                'account_name'   => (string) $acc->account_name,
                'account_number' => (string) $acc->account_number,
                'branch'         => $acc->branch ? (string) $acc->branch : null,
                'notes'          => $acc->notes ? (string) $acc->notes : null,
            ];
        }, $activeAccounts);

        $firstAccount = !empty($activeAccounts) ? $activeAccounts[0] : null;

        // Public bank details for payment (backward compatibility)
        $bankDetails = [
            'bank_name'           => $firstAccount ? $firstAccount->bank_name : $this->settingService->get('bank_name', ''),
            'bank_account_name'   => $firstAccount ? $firstAccount->account_name : $this->settingService->get('bank_account_name', ''),
            'bank_account_number' => $firstAccount ? $firstAccount->account_number : $this->settingService->get('bank_account_number', ''),
            'amount_sdg'          => (int) $order->total_sdg,
            'order_number'        => $order->order_number,
        ];

        return [
            'order_number'                  => $order->order_number,
            'user_id'                       => (int) $order->user_id,
            'customer_name'                 => $customerName,
            'customer_phone'                => $customerPhone,
            'customer'                      => [
                'name'  => $customerName,
                'phone' => $customerPhone,
                'email' => $userObj?->email ?? null,
            ],
            'user'                          => $userObj ? [
                'id'    => (int) $userObj->id,
                'name'  => $customerName,
                'email' => $userObj->email,
                'phone' => $customerPhone,
            ] : null,
            'status'                        => $order->status,
            'status_label'                  => OrderStateMachine::getStatusLabel($order->status),
            'delivery_type'                 => $order->delivery_type,
            'delivery_phone'                => $order->delivery_phone,
            'delivery_address'              => $order->delivery_address,
            'shipping_zone_name'            => $order->shipping_zone_id
                ? ($this->shippingZones->find((int) $order->shipping_zone_id)?->state_name_ar)
                : null,
            'customer_note'                 => $order->customer_note,
            'payment'                       => $paymentBlock,
            'rate_sdg_snapshot'             => (int) $order->rate_sdg_snapshot,
            'app_discount_percent_snapshot' => (int) $order->app_discount_percent_snapshot,
            'subtotal_aed'                  => (int) $order->subtotal_aed,
            'subtotal_sdg'                  => (int) $order->subtotal_sdg,
            'discount_sdg'                  => (int) $order->discount_sdg,
            'coupon_code'                   => $order->coupon_code ?? null,
            'coupon_discount_sdg'           => (int) ($order->coupon_discount_sdg ?? 0),
            'delivery_fee_sdg'              => (int) $order->delivery_fee_sdg,
            'total_sdg'                     => (int) $order->total_sdg,
            'lock_expires_at'               => gmdate('Y-m-d\TH:i:s\Z', $expiresAt),
            'seconds_remaining'             => $secondsRemaining,
            'courier_name'                  => $order->courier_name,
            'courier_phone'                 => $order->courier_phone,
            'cancelled_reason'              => $order->cancelled_reason,
            'bank_details'                  => $bankDetails,
            'payment_accounts'              => $formattedAccounts,
            'payment_general_notes'         => (string) $this->settingService->get('payment_general_notes', ''),
            'items'                         => $formattedItems,
            'timeline'                      => $formattedEvents,
        ] + ($isAdminOrStaff ? ['notes' => $notes] : []) + [
            'proofs'                        => $formattedProofs,
            'payment_proofs'                => $formattedProofs,
            'created_at'                    => $order->created_at ? gmdate('Y-m-d\TH:i:s\Z', strtotime($order->created_at)) : null,
            'updated_at'                    => $order->updated_at ? gmdate('Y-m-d\TH:i:s\Z', strtotime($order->updated_at)) : null,
        ];
    }

    /**
     * List authenticated customer orders.
     */
    public function listOrders(int $userId, int $page = 1, int $perPage = 20): array
    {
        $page    = max(1, $page);
        $perPage = max(1, min(50, $perPage));

        $builder = $this->orders->where('user_id', $userId);
        $total   = $builder->countAllResults(false);
        $offset  = ($page - 1) * $perPage;

        $orders = $builder->orderBy('id', 'DESC')->findAll($perPage, $offset);

        $orderIds = array_map(static fn($o) => (int) $o->id, $orders);
        $proofsByOrderId = [];
        if (!empty($orderIds)) {
            $proofRows = $this->paymentProofs->whereIn('order_id', $orderIds)->orderBy('id', 'DESC')->findAll();
            foreach ($proofRows as $p) {
                $proofsByOrderId[$p->order_id][] = $p;
            }
        }

        // Summary for the orders list: item count + first item (name + thumbnail), one query each.
        $summaryByOrder = [];
        if (!empty($orderIds)) {
            $rows = Database::connect()->table('order_items')
                ->select('order_id, product_id, product_name_snapshot, quantity')
                ->whereIn('order_id', $orderIds)->orderBy('id', 'ASC')->get()->getResultArray();
            $productIds = array_values(array_unique(array_map(static fn ($r) => (int) $r['product_id'], $rows)));
            $thumbs = [];
            if ($productIds !== []) {
                foreach ((new \App\Models\ProductImageModel())->whereIn('product_id', $productIds)
                    ->orderBy('is_primary', 'DESC')->orderBy('sort_order', 'ASC')->orderBy('id', 'ASC')->findAll() as $img) {
                    $thumbs[(int) $img->product_id] ??= $img->thumb_path ?: $img->path;
                }
            }
            foreach ($rows as $r) {
                $oid = (int) $r['order_id'];
                $summaryByOrder[$oid]['items_count'] = ($summaryByOrder[$oid]['items_count'] ?? 0) + (int) $r['quantity'];
                $summaryByOrder[$oid]['lines_count'] = ($summaryByOrder[$oid]['lines_count'] ?? 0) + 1;
                $summaryByOrder[$oid]['first_item'] ??= [
                    'name'       => (string) $r['product_name_snapshot'],
                    'image_path' => $thumbs[(int) $r['product_id']] ?? null,
                ];
            }
        }

        $items = [];
        foreach ($orders as $order) {
            $this->refreshExpiry($order);

            $orderProofs = $proofsByOrderId[$order->id] ?? [];
            $paymentBlock = PaymentStateService::computePaymentBlock($order, $orderProofs);

            $expiresAt = strtotime($order->lock_expires_at);
            $secondsRemaining = ($order->status === Wex::ORDER_STATUS_PENDING_PAYMENT)
                ? max(0, $expiresAt - time())
                : 0;

            $items[] = [
                'order_number'      => $order->order_number,
                'status'            => $order->status,
                'status_label'      => OrderStateMachine::getStatusLabel($order->status),
                'delivery_type'     => $order->delivery_type,
                'payment'           => $paymentBlock,
                'total_sdg'         => (int) $order->total_sdg,
                'total_amount_sdg'  => (int) $order->total_sdg,
                'lock_expires_at'   => gmdate('Y-m-d\TH:i:s\Z', $expiresAt),
                'expires_at'        => gmdate('Y-m-d\TH:i:s\Z', $expiresAt),
                'seconds_remaining' => $secondsRemaining,
                'items_count'       => $summaryByOrder[(int) $order->id]['items_count'] ?? 0,
                'lines_count'       => $summaryByOrder[(int) $order->id]['lines_count'] ?? 0,
                'first_item'        => $summaryByOrder[(int) $order->id]['first_item'] ?? null,
                'created_at'        => $order->created_at ? gmdate('Y-m-d\TH:i:s\Z', strtotime($order->created_at)) : null,
            ];
        }

        return [
            'items' => $items,
            'meta'  => [
                'page'        => $page,
                'per_page'    => $perPage,
                'total'       => $total,
                'total_pages' => (int) ceil($total / $perPage),
            ],
        ];
    }

    /**
     * List all orders for Admin / Staff with filtering and search.
     *
     * Filters (all optional, validated by AdminOrderListRequest): status, delivery_type, q, created_from_utc,
     * created_before_utc, lock_before_utc, sla_hours, has_coupon. Cursor mode (cursor_mode=true, id DESC, signed
     * cursor) or page mode. meta.total is always present. Every filter hits an index: orders (status, created_at),
     * lock_expires_at, created_at, user_id; payment_proofs (order_id, created_at); users.name_search LIKE only runs
     * on the short users table inside a subquery.
     */
    public function listAdminOrders(array $filters, int $page = 1, int $perPage = 20): array
    {
        $page    = max(1, $page);
        $perPage = max(1, min(50, $perPage));
        $cursorMode = !empty($filters['cursor_mode']);
        if ($cursorMode) {
            $perPage = max(1, min(50, (int) ($filters['limit'] ?? 20)));
        }

        $builder = $this->orders;

        if (!empty($filters['status']) && in_array($filters['status'], Wex::ORDER_STATUSES, true)) {
            $builder->where('status', $filters['status']);
        }

        if (!empty($filters['delivery_type']) && in_array($filters['delivery_type'], Wex::DELIVERY_TYPES, true)) {
            $builder->where('delivery_type', $filters['delivery_type']);
        }

        if (!empty($filters['created_from_utc'])) {
            $builder->where('created_at >=', $filters['created_from_utc']);
        }
        if (!empty($filters['created_before_utc'])) {
            $builder->where('created_at <', $filters['created_before_utc']);
        }
        if (!empty($filters['lock_before_utc'])) {
            $builder->where('status', Wex::ORDER_STATUS_PENDING_PAYMENT)->where('lock_expires_at <', $filters['lock_before_utc']);
        }
        if (isset($filters['has_coupon'])) {
            $filters['has_coupon'] ? $builder->where('coupon_id IS NOT NULL') : $builder->where('coupon_id IS NULL');
        }
        if (!empty($filters['sla_hours'])) {
            $cut = gmdate('Y-m-d H:i:s', time() - ((int) $filters['sla_hours']) * 3600);
            $builder->where('status', Wex::ORDER_STATUS_PAYMENT_REVIEW)->whereIn('id', static function (\CodeIgniter\Database\BaseBuilder $b) use ($cut) {
                return $b->select('order_id')->from('payment_proofs')->groupBy('order_id')->having('MAX(created_at) <', $cut);
            });
        }

        if (!empty($filters['q'])) {
            $q    = trim((string) $filters['q']);
            $norm = \App\Libraries\ArabicSearch::normalize($q);
            $builder->groupStart()
                ->like('order_number', $q)
                ->orLike('delivery_phone', $q);
            if ($norm !== '') {
                $builder->orWhereIn('user_id', static function (\CodeIgniter\Database\BaseBuilder $b) use ($norm, $q) {
                    return $b->select('id')->from('users')->groupStart()
                        ->like('name_search', $norm)
                        ->orLike('phone', $q)
                        ->groupEnd();
                });
            }
            $builder->groupEnd();
        }

        $total = $builder->countAllResults(false);

        $hasMore    = false;
        $nextCursor = null;
        if ($cursorMode) {
            $cursorFilters = array_diff_key($filters, ['cursor' => 1, 'limit' => 1, 'cursor_mode' => 1]);
            if (!empty($filters['cursor'])) {
                $dec = \App\Libraries\CatalogCursor::decode((string) $filters['cursor'], 'admin_orders', $cursorFilters);
                if ($dec === null) {
                    throw new ValidationFailedException(['cursor' => lang('AdminList.cursor_invalid')]);
                }
                $builder->where('id <', $dec['id']);
            }
            $orders  = $builder->orderBy('id', 'DESC')->findAll($perPage + 1);
            $hasMore = count($orders) > $perPage;
            $orders  = array_slice($orders, 0, $perPage);
            if ($hasMore && $orders !== []) {
                $nextCursor = \App\Libraries\CatalogCursor::encode((int) end($orders)->id, 'admin_orders', $cursorFilters);
            }
        } else {
            $offset = ($page - 1) * $perPage;
            // The review queue must start with the oldest orders across the entire backlog.
            $direction = ($filters['sort'] ?? '') === 'oldest' ? 'ASC' : 'DESC';
            $orders = $builder->orderBy('id', $direction)->findAll($perPage, $offset);
        }

        $userIds = array_filter(array_unique(array_map(static fn($o) => (int) $o->user_id, $orders)));
        $usersById = [];
        if (!empty($userIds)) {
            $userRows = $this->users->whereIn('id', $userIds)->findAll();
            foreach ($userRows as $u) {
                $usersById[$u->id] = $u;
            }
        }

        $orderIds = array_map(static fn($o) => (int) $o->id, $orders);
        $proofsByOrderId = [];
        if (!empty($orderIds)) {
            $proofRows = $this->paymentProofs->whereIn('order_id', $orderIds)->orderBy('id', 'DESC')->findAll();
            foreach ($proofRows as $p) {
                $proofsByOrderId[$p->order_id][] = [
                    'id'               => (int) $p->id,
                    'status'           => (string) $p->status,
                    'sender_name'      => $p->sender_name,
                    'reference_number' => $p->reference_number,
                    'review_note'      => $p->review_note,
                    'created_at'       => $p->created_at ? gmdate('Y-m-d\TH:i:s\Z', strtotime($p->created_at)) : null,
                    'uploaded_at'      => $p->created_at ? gmdate('Y-m-d\TH:i:s\Z', strtotime($p->created_at)) : null,
                    'reviewed_at'      => $p->reviewed_at ? gmdate('Y-m-d\TH:i:s\Z', strtotime($p->reviewed_at)) : null,
                ];
            }
        }

        $items = [];
        foreach ($orders as $order) {
            $this->refreshExpiry($order);

            $expiresAt = strtotime($order->lock_expires_at);
            $secondsRemaining = ($order->status === Wex::ORDER_STATUS_PENDING_PAYMENT)
                ? max(0, $expiresAt - time())
                : 0;

            $userObj = $usersById[$order->user_id] ?? null;
            $customerName = trim((string) ($userObj?->name ?? ''));
            if ($customerName === '') {
                $customerName = trim((string) ($order->delivery_name ?? ''));
            }
            if ($customerName === '') {
                $customerName = trim((string) ($userObj?->phone ?? $order->delivery_phone ?? ''));
            }
            if ($customerName === '') {
                $email = (string) ($userObj?->email ?? '');
                if ($email !== '' && str_contains($email, '@')) {
                    $customerName = explode('@', $email)[0];
                }
            }
            if ($customerName === '') {
                $customerName = 'مستخدم #' . ($userObj?->id ?? $order->user_id);
            }
            $customerPhone = trim((string) ($userObj?->phone ?? $order->delivery_phone ?? ''));

            $orderProofs = $proofsByOrderId[$order->id] ?? [];
            foreach ($orderProofs as &$pr) {
                $pr['image_url'] = "/api/v1/orders/{$order->order_number}/payment-proof/{$pr['id']}/image";
                $pr['uploaded_at'] = $pr['created_at'] ?? null;
            }
            unset($pr);

            $paymentBlock = PaymentStateService::computePaymentBlock($order, $orderProofs);

            $items[] = [
                'id'                => (int) $order->id,
                'order_number'      => $order->order_number,
                'user_id'           => (int) $order->user_id,
                'customer_name'     => $customerName,
                'customer_phone'    => $customerPhone,
                'customer'          => [
                    'name'  => $customerName,
                    'phone' => $customerPhone,
                    'email' => $userObj?->email ?? null,
                ],
                'amount'            => (int) $order->total_sdg,
                'expected_amount'   => (int) $order->total_sdg,
                'payment_proofs'    => $orderProofs,
                'proofs'            => $orderProofs,
                'payment'           => $paymentBlock,
                'status'            => $order->status,
                'status_label'      => OrderStateMachine::getStatusLabel($order->status),
                'delivery_type'     => $order->delivery_type,
                'delivery_phone'    => $order->delivery_phone,
                'rate_sdg_snapshot' => (int) $order->rate_sdg_snapshot,
                'subtotal_aed'      => (int) $order->subtotal_aed,
                'total_sdg'         => (int) $order->total_sdg,
                'total_amount_sdg'  => (int) $order->total_sdg,
                'lock_expires_at'   => gmdate('Y-m-d\TH:i:s\Z', $expiresAt),
                'expires_at'        => gmdate('Y-m-d\TH:i:s\Z', $expiresAt),
                'seconds_remaining' => $secondsRemaining,
                'created_at'        => $order->created_at ? gmdate('Y-m-d\TH:i:s\Z', strtotime($order->created_at)) : null,
            ];
        }

        return [
            'items' => $items,
            'meta'  => $cursorMode
                ? ['limit' => $perPage, 'next_cursor' => $nextCursor, 'has_more' => $hasMore, 'total' => $total]
                : [
                    'page'        => $page,
                    'per_page'    => $perPage,
                    'total'       => $total,
                    'total_pages' => (int) ceil($total / $perPage),
                ],
        ];
    }

    /**
     * Admin/Staff updates order status.
     *
     * @throws NotFoundException|ConflictException
     */
    public function updateOrderStatus(
        string $orderNumber,
        string $newStatus,
        ?int $actorUserId,
        ?string $note = null,
        array $extra = [],
        ?string $reviewCutoff = null,
    ): array {
        $order = $this->orders->where('order_number', $orderNumber)->first();
        if (!$order) {
            throw new NotFoundException('الطلب غير موجود.');
        }

        // Lazy expiry first so an admin never acts on a stale pending order.
        $this->refreshExpiry($order);

        $fromStatus = $order->status;
        if ($reviewCutoff !== null && $fromStatus !== Wex::ORDER_STATUS_PAYMENT_REVIEW) {
            throw new ConflictException('تغيّرت حالة الطلب أثناء المعالجة.');
        }
        // Confirming an order that is already confirmed (the approval was just done) changes nothing.
        if ($fromStatus === Wex::ORDER_STATUS_CONFIRMED && $newStatus === Wex::ORDER_STATUS_CONFIRMED) {
            return $this->getOrder($orderNumber, null, true);
        }
        OrderStateMachine::assertCanTransition($fromStatus, $newStatus);
        OrderStateMachine::assertMatchesDeliveryType((string) $order->delivery_type, $newStatus);

        // R-04: a payment_review order is confirmed only through proof review (approval); the generic status
        // PATCH may confirm it only when an approved proof already exists.
        if ($fromStatus === Wex::ORDER_STATUS_PAYMENT_REVIEW && $newStatus === Wex::ORDER_STATUS_CONFIRMED
            && $this->paymentProofs->where('order_id', $order->id)->where('status', 'approved')->countAllResults() === 0) {
            throw new ConflictException('يجب مراجعة إشعار التحويل واعتماده أولًا.');
        }

        $nowStr = gmdate('Y-m-d H:i:s');
        $db = OrderTransaction::begin();

        try {
            $updateData = [
                'status'     => $newStatus,
                'updated_at' => $nowStr,
            ];

            if ($newStatus === Wex::ORDER_STATUS_OUT_FOR_DELIVERY) {
                if (!empty($extra['courier_name'])) {
                    $updateData['courier_name'] = trim((string) $extra['courier_name']);
                }
                if (!empty($extra['courier_phone'])) {
                    $updateData['courier_phone'] = trim((string) $extra['courier_phone']);
                }
            }

            if ($newStatus === Wex::ORDER_STATUS_CANCELLED && !empty($extra['cancelled_reason'])) {
                $updateData['cancelled_reason'] = trim((string) $extra['cancelled_reason']);
            }

            // Compare-and-set on the status we validated: concurrent transitions (two admins,
            // admin vs customer cancel, expiry worker) must not both succeed, or stock would be
            // restored twice.
            $update = $this->orders->builder()
                ->where('id', $order->id)
                ->where('status', $fromStatus);
            if ($reviewCutoff !== null) {
                $update->where('updated_at <', $reviewCutoff);
            }
            $update->update($updateData);

            if ($db->affectedRows() !== 1) {
                throw new ConflictException('تغيّرت حالة الطلب أثناء المعالجة. حدّث الصفحة وحاول مجددًا.');
            }

            // R-04: a closed order must not keep a proof waiting in the review queue
            if (in_array($newStatus, [Wex::ORDER_STATUS_CANCELLED, Wex::ORDER_STATUS_EXPIRED], true)) {
                $db->table('payment_proofs')->where('order_id', $order->id)->where('status', 'pending')
                    ->update(['status' => 'rejected', 'review_note' => 'closed_with_order', 'reviewed_at' => $nowStr]);
            }

            // Restore stock if needed
            if (OrderStateMachine::shouldRestoreStock($fromStatus, $newStatus)) {
                $this->restoreStockForOrder((int) $order->id);
            }

            // Timeline event
            $eventNote = $note ?? ('صارت حالة الطلب: ' . OrderStateMachine::getStatusLabel($newStatus));
            $eventMeta = [
                'from_status' => $fromStatus,
                'to_status'   => $newStatus,
            ];
            $this->orderEvents->record(new OrderEvent([
                'order_id'      => $order->id,
                'from_status'   => $fromStatus,
                'to_status'     => $newStatus,
                'actor_user_id' => $actorUserId,
                'event_type'    => \App\Libraries\OrderEventTypes::STORED_STATUS_CHANGED,
                'meta'          => json_encode($eventMeta),
                'note'          => $eventNote,
                'created_at'    => $nowStr,
            ]));

            OrderTransaction::commit($db);
        } catch (\Throwable $e) {
            $db->transRollback();
            throw $e;
        }

        $this->audit($actorUserId, 'order_status_changed', (int) $order->id, [
            'order_number' => $orderNumber,
            'from'         => $fromStatus,
            'to'           => $newStatus,
            'note'         => $note,
        ]);

        // Send status change notification
        try {
            $pushOpts = [
                'order_number'          => $orderNumber,
                'url'                   => "/orders/{$orderNumber}",
                'actor_user_id'         => $actorUserId,
                'expected_order_status' => $newStatus,
            ];

            if ($newStatus === Wex::ORDER_STATUS_CONFIRMED) {
                $tpl = \Config\PushTemplates::render('order_confirmed', ['order_number' => $orderNumber]);
                $this->notificationService->notify(
                    userId: (int) $order->user_id,
                    type: 'order_confirmed',
                    title: $tpl['title'],
                    body: $tpl['body'],
                    orderId: (int) $order->id,
                    emailTemplate: 'payment_approved',
                    emailPayload: [
                        'order_number'  => $orderNumber,
                        'total_sdg'     => (int) $order->total_sdg,
                        'delivery_type' => $order->delivery_type,
                    ],
                    pushOptions: $pushOpts
                );
            } elseif ($newStatus === Wex::ORDER_STATUS_READY_FOR_PICKUP) {
                $tpl = \Config\PushTemplates::render('order_ready_pickup', ['order_number' => $orderNumber]);
                $this->notificationService->notify(
                    userId: (int) $order->user_id,
                    type: 'order_ready_pickup',
                    title: $tpl['title'],
                    body: $tpl['body'],
                    orderId: (int) $order->id,
                    emailTemplate: 'ready_for_pickup',
                    emailPayload: [
                        'order_number' => $orderNumber,
                        'shop_phone'   => $this->settingService->get('shop_phone'),
                    ],
                    pushOptions: $pushOpts
                );
            } elseif ($newStatus === Wex::ORDER_STATUS_OUT_FOR_DELIVERY) {
                $tpl = \Config\PushTemplates::render('order_out_delivery', ['order_number' => $orderNumber]);
                $this->notificationService->notify(
                    userId: (int) $order->user_id,
                    type: 'order_out_delivery',
                    title: $tpl['title'],
                    body: $tpl['body'],
                    orderId: (int) $order->id,
                    emailTemplate: 'out_for_delivery',
                    emailPayload: [
                        'order_number'     => $orderNumber,
                        'courier_name'     => $updateData['courier_name'] ?? null,
                        'courier_phone'    => $updateData['courier_phone'] ?? null,
                        'delivery_address' => $order->delivery_address,
                    ],
                    pushOptions: $pushOpts
                );
            } elseif ($newStatus === Wex::ORDER_STATUS_COMPLETED) {
                $tpl = \Config\PushTemplates::render('order_completed', ['order_number' => $orderNumber]);
                $this->notificationService->notify(
                    userId: (int) $order->user_id,
                    type: 'order_completed',
                    title: $tpl['title'],
                    body: $tpl['body'],
                    orderId: (int) $order->id,
                    emailTemplate: 'order_completed',
                    emailPayload: [
                        'order_number' => $orderNumber,
                        'total_sdg'    => (int) $order->total_sdg,
                    ],
                    pushOptions: $pushOpts
                );
            } elseif ($newStatus === Wex::ORDER_STATUS_CANCELLED) {
                $tpl = \Config\PushTemplates::render('order_cancelled', ['order_number' => $orderNumber]);
                $this->notificationService->notify(
                    userId: (int) $order->user_id,
                    type: 'order_cancelled',
                    title: $tpl['title'],
                    body: $tpl['body'],
                    orderId: (int) $order->id,
                    pushOptions: $pushOpts
                );
            }
        } catch (\Throwable $e) {
            log_message('warning', 'Failed to dispatch status update notification: {msg}', ['msg' => $e->getMessage()]);
        }

        return $this->getOrder($orderNumber, null, true);
    }

    /**
     * Admin extends price lock expiry for an order.
     *
     * @throws NotFoundException|ConflictException
     */
    public function extendLock(string $orderNumber, int $extraHours, int $actorUserId): array
    {
        $order = $this->orders->where('order_number', $orderNumber)->first();
        if (!$order) {
            throw new NotFoundException('الطلب غير موجود.');
        }

        $this->refreshExpiry($order);

        if (!in_array($order->status, [Wex::ORDER_STATUS_PENDING_PAYMENT, Wex::ORDER_STATUS_PAYMENT_REVIEW], true)) {
            throw new ConflictException('يمكن تمديد تثبيت السعر فقط للطلبات في انتظار التحويل البنكي أو قيد المراجعة.');
        }

        $extraHours = max(1, min(72, $extraHours));
        $currentExpiry = strtotime($order->lock_expires_at);
        $baseTime = max(time(), $currentExpiry);
        $newExpiry = gmdate('Y-m-d H:i:s', $baseTime + ($extraHours * 3600));

        $this->orders->builder()
            ->where('id', $order->id)
            ->where('status', $order->status)
            ->update([
                'lock_expires_at' => $newExpiry,
                'updated_at'      => gmdate('Y-m-d H:i:s'),
            ]);
        if ($this->orders->db->affectedRows() !== 1) {
            throw new ConflictException('تغيّرت حالة الطلب أثناء المعالجة. حدّث الصفحة وحاول مجددًا.');
        }

        $this->audit($actorUserId, 'order_lock_extended', (int) $order->id, [
            'order_number' => $orderNumber,
            'from'         => $order->lock_expires_at,
            'to'           => $newExpiry,
            'extra_hours'  => $extraHours,
        ]);

        $eventMeta = [
            'extra_hours'     => (int) $extraHours,
            'lock_expires_at' => gmdate('Y-m-d\TH:i:s\Z', strtotime($newExpiry)),
        ];

        $this->orderEvents->insert(new OrderEvent([
            'order_id'      => $order->id,
            'from_status'   => $order->status,
            'to_status'     => $order->status,
            'actor_user_id' => $actorUserId,
            'event_type'    => \App\Libraries\OrderEventTypes::STORED_LOCK_EXTENDED,
            'meta'          => json_encode($eventMeta),
            'note'          => 'مُدّد تثبيت السعر لمدة ' . \App\Libraries\ArabicDuration::hours($extraHours),
            'created_at'    => gmdate('Y-m-d H:i:s'),
        ]));

        return $this->getOrder($orderNumber, null, true);
    }

    /**
     * Admin price-lock extension by 1, 2 or 4 hours (POST /admin/orders/{no}/extend-lock): same rules, audit and
     * timeline event as extendLock(), plus the customer notification notify.lockExtended (in-app + push, no email).
     *
     * @throws ValidationFailedException when hours is not 1, 2 or 4
     */
    public function extendPriceLock(string $orderNumber, int $hours, int $actorUserId): array
    {
        if (!in_array($hours, self::LOCK_EXTENSION_HOURS, true)) {
            throw new ValidationFailedException('مدة التمديد غير صالحة.', ['hours' => lang('Notify.lockHoursInvalid')]);
        }
        $result = $this->extendLock($orderNumber, $hours, $actorUserId);
        $order  = $this->orders->where('order_number', $orderNumber)->first();
        if ($order) {
            try {
                $tpl = \Config\PushTemplates::render('price_lock_extended', ['time' => self::khartoumClock((string) $order->lock_expires_at)]);
                $this->notificationService->notify(
                    userId: (int) $order->user_id,
                    type: 'price_lock_extended',
                    title: $tpl['title'],
                    body: $tpl['body'],
                    orderId: (int) $order->id,
                    pushOptions: ['order_number' => $orderNumber, 'url' => "/orders/{$orderNumber}", 'tag' => 'lock-ext-' . $order->id . '-' . substr((string) strtotime((string) $order->lock_expires_at), -6)]
                );
            } catch (\Throwable $e) {
                log_message('warning', 'Failed to dispatch price_lock_extended notification: {msg}', ['msg' => $e->getMessage()]);
            }
        }

        return $result;
    }

    public const LOCK_EXTENSION_HOURS = [1, 2, 4];

    /** UTC "Y-m-d H:i:s" -> Khartoum (UTC+2) clock: "H:i" today, "d/m H:i" on another day. */
    public static function khartoumClock(string $utc): string
    {
        $ts = strtotime($utc . ' UTC') + 7200;
        $same = gmdate('Y-m-d', $ts) === gmdate('Y-m-d', time() + 7200);

        return $same ? gmdate('H:i', $ts) : gmdate('d/m H:i', $ts);
    }

    /**
     * Staff-only note on an order. Stored as an `internal_note` event (no schema change); the
     * customer presenter filters this event type out of the timeline.
     */
    public function addInternalNote(string $orderNumber, int $actorUserId, string $text): array
    {
        $text = trim($text);
        if ($text === '' || mb_strlen($text) > \App\Validation\Order\AddOrderNoteRequest::MAX) {
            throw new ValidationFailedException(['note' => lang('Notify.noteRequired')]);
        }
        $order = $this->orders->where('order_number', $orderNumber)->first();
        if (!$order) {
            throw new NotFoundException('الطلب غير موجود.');
        }
        $this->orderEvents->insert(new OrderEvent([
            'order_id'      => $order->id,
            'from_status'   => $order->status,
            'to_status'     => $order->status,
            'actor_user_id' => $actorUserId,
            'event_type'    => \App\Libraries\OrderEventTypes::STORED_INTERNAL_NOTE,
            'note'          => $text,
            'created_at'    => gmdate('Y-m-d H:i:s'),
        ]));

        return $this->getOrder($orderNumber, null, true);
    }

    /**
     * Admin/Staff recovers an orphan order stuck in payment_review with zero proofs.
     *
     * @throws NotFoundException|ConflictException
     */
    public function resetOrphanOrder(string $orderNumber, int $actorUserId): array
    {
        $order = $this->orders->where('order_number', $orderNumber)->first();
        if (!$order) {
            throw new NotFoundException('الطلب غير موجود.');
        }

        if ($order->status !== Wex::ORDER_STATUS_PAYMENT_REVIEW) {
            throw new ConflictException('الطلب ليس قيد المراجعة.');
        }

        $pendingCount = $this->paymentProofs->where('order_id', $order->id)->where('status', Wex::PROOF_STATUS_PENDING)->countAllResults();
        if ($pendingCount > 0) {
            throw new ConflictException('الطلب يحتوي على إشعار تحويل قيد المراجعة ولا يعتبر يتيمًا.');
        }

        $now = time();
        $expiresAt = strtotime($order->lock_expires_at);
        $nowStr = gmdate('Y-m-d H:i:s');
        $db = OrderTransaction::begin();

        try {
            if ($expiresAt > $now) {
                $newStatus = Wex::ORDER_STATUS_PENDING_PAYMENT;
                $this->casStatus($order, Wex::ORDER_STATUS_PAYMENT_REVIEW, $newStatus, $nowStr);

                $this->orderEvents->record(new OrderEvent([
                    'order_id'      => $order->id,
                    'from_status'   => Wex::ORDER_STATUS_PAYMENT_REVIEW,
                    'to_status'     => $newStatus,
                    'actor_user_id' => $actorUserId,
                    'event_type'    => \App\Libraries\OrderEventTypes::STORED_ORPHAN_ORDER_RESET,
                    'meta'          => json_encode(['reason' => 'zero_proofs_in_review']),
                    'note'          => 'إعادة الطلب إلى حالة «في انتظار التحويل البنكي» لعدم وجود إشعار مرفوع',
                    'created_at'    => $nowStr,
                ]));
            } else {
                $newStatus = Wex::ORDER_STATUS_EXPIRED;
                $this->casStatus($order, Wex::ORDER_STATUS_PAYMENT_REVIEW, $newStatus, $nowStr);

                $this->restoreStockForOrder((int) $order->id);

                $this->orderEvents->record(new OrderEvent([
                    'order_id'      => $order->id,
                    'from_status'   => Wex::ORDER_STATUS_PAYMENT_REVIEW,
                    'to_status'     => $newStatus,
                    'actor_user_id' => $actorUserId,
                    'event_type'    => \App\Libraries\OrderEventTypes::STORED_ORPHAN_ORDER_EXPIRED,
                    'meta'          => json_encode(['reason' => 'lock_expired_without_proof']),
                    'note'          => 'إلغاء الطلب لانتهاء مهلة تثبيت السعر بدون إشعار تحويل',
                    'created_at'    => $nowStr,
                ]));
            }

            OrderTransaction::commit($db);
        } catch (\Throwable $e) {
            $db->transRollback();
            throw $e;
        }

        $this->audit($actorUserId, 'order_orphan_reset', (int) $order->id, [
            'order_number' => $orderNumber,
            'from'         => Wex::ORDER_STATUS_PAYMENT_REVIEW,
            'to'           => $newStatus,
        ]);

        return $this->getOrder($orderNumber, null, true);
    }

    /**
     * Compare-and-set an order status. Throws ConflictException when another request
     * already moved the order away from $expectedStatus.
     *
     * @throws ConflictException
     */
    public function casStatus(Order $order, string $expectedStatus, string $newStatus, string $nowStr): void
    {
        OrderStateMachine::assertCanTransition($expectedStatus, $newStatus);
        $this->orders->builder()
            ->where('id', $order->id)
            ->where('status', $expectedStatus)
            ->update(['status' => $newStatus, 'updated_at' => $nowStr]);

        if ($this->orders->db->affectedRows() !== 1) {
            throw new ConflictException('تغيّرت حالة الطلب أثناء المعالجة. حدّث الصفحة وحاول مجددًا.');
        }
    }

    /**
     * Writes an admin audit entry; never lets an audit failure break the business action.
     */
    protected function audit(?int $actorUserId, string $action, int $entityId, array $details): void
    {
        try {
            (new AuditLogService())->log($actorUserId, $action, 'order', $entityId, $details);
        } catch (\Throwable $e) {
            log_message('error', 'Audit log write failed for {action}: {msg}', ['action' => $action, 'msg' => $e->getMessage()]);
        }
    }

    /**
     * Restores reserved stock for an order (public for PaymentProofService).
     */
    public function restoreStock(int $orderId): void
    {
        $this->restoreStockForOrder($orderId);
    }

    /**
     * Helper to restore reserved stock for an order's items.
     */
    protected function restoreStockForOrder(int $orderId): void
    {
        // A cancelled/expired order gives its coupon use back (once; idempotent).
        $this->couponService->releaseForOrder($orderId);

        $items = $this->orderItems->where('order_id', $orderId)->findAll();
        $db = Database::connect();
        $now = gmdate('Y-m-d H:i:s');

        foreach ($items as $item) {
            $db->query(
                'UPDATE products SET stock_quantity = stock_quantity + ?, updated_at = ? WHERE id = ?',
                [$item->quantity, $now, $item->product_id]
            );
        }
    }

    /**
     * Vowel-free, unambiguous alphabet (no 0/O/1/I/L): random suffixes can never spell
     * words, and never "AED" (hex suffixes did, leaking the internal currency to customers).
     */
    public const ORDER_SUFFIX_ALPHABET = '23456789BCFGHJKMNPQRSTVWXYZ';

    /**
     * Generate unique readable order number: WEX-YYMMDD-XXXXX
     */
    protected function generateOrderNumber(): string
    {
        $prefix = 'WEX-' . gmdate('ymd') . '-';
        for ($i = 0; $i < 5; $i++) {
            $candidate = $prefix . self::randomSuffix(5);
            if (!$this->orders->where('order_number', $candidate)->first()) {
                return $candidate;
            }
        }
        return $prefix . self::randomSuffix(8);
    }

    public static function randomSuffix(int $length): string
    {
        $alphabet = self::ORDER_SUFFIX_ALPHABET;
        $max      = strlen($alphabet) - 1;
        $out      = '';
        for ($i = 0; $i < $length; $i++) {
            $out .= $alphabet[random_int(0, $max)];
        }

        return $out;
    }
}
