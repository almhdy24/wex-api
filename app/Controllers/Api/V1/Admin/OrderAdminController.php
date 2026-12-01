<?php

namespace App\Controllers\Api\V1\Admin;

use App\Controllers\Api\V1\BaseApiController;
use App\Exceptions\ValidationFailedException;
use App\Validation\Order\AdminOrderListRequest;
use App\Presenters\AdminOrderPresenter;
use App\Services\OrderService;
use CodeIgniter\HTTP\ResponseInterface;
use Config\Wex;

/**
 * OrderAdminController
 *
 * Admin and Staff management for customer orders, transitions, and price lock extensions.
 * Responses are filtered through AdminOrderPresenter.
 */
class OrderAdminController extends BaseApiController
{
    protected OrderService $orderService;

    public function __construct(?OrderService $orderService = null)
    {
        $this->orderService = $orderService ?? new OrderService();
    }

    /**
     * GET /api/v1/admin/orders
     *
     * Filters: status, delivery_type, q, date_from/date_to (Khartoum days), lock_before, sla_hours, has_coupon.
     * Paging: page/per_page, or cursor/limit (meta.next_cursor). meta.total is always present.
     */
    public function index(): ResponseInterface
    {
        [$page, $perPage] = $this->getPaginationParams();
        $filters = AdminOrderListRequest::validated($this->request->getGet() ?? []);

        $result = $this->orderService->listAdminOrders($filters, $page, $perPage);
        $presentedItems = AdminOrderPresenter::presentCollection($result['items']);

        return $this->respondSuccess(
            $presentedItems,
            'قائمة طلبات العملاء',
            ResponseInterface::HTTP_OK,
            $result['meta']
        );
    }

    /**
     * GET /api/v1/admin/orders/{order_number}
     *
     * View detailed order data including audit trail, proofs, and customer info.
     */
    public function show(string $orderNumber): ResponseInterface
    {
        $order = $this->orderService->getOrder($orderNumber, null, true);
        $presented = AdminOrderPresenter::present($order);

        return $this->respondSuccess($presented, 'تفاصيل الطلب');
    }

    /**
     * PATCH /api/v1/admin/orders/{order_number}/status
     *
     * Transition order status (confirmed, ready_for_pickup, out_for_delivery, completed, cancelled).
     */
    public function updateStatus(string $orderNumber): ResponseInterface
    {
        $raw = $this->request->getJSON(true) ?? $this->request->getRawInput();
        $in  = \App\Validation\Order\UpdateOrderStatusRequest::validated(is_array($raw) ? $raw : []);

        $newStatus = $in['status'];
        $user      = $this->currentUser();
        $note      = $in['note'];
        $payload   = $in;

        $updated = $this->orderService->updateOrderStatus(
            orderNumber: $orderNumber,
            newStatus: $newStatus,
            actorUserId: (int) $user->id,
            note: $note,
            extra: $payload
        );
        $presented = AdminOrderPresenter::present($updated);

        return $this->respondSuccess($presented, 'تم تحديث حالة الطلب بنجاح');
    }

    /** POST /api/v1/admin/orders/{order_number}/notes — staff-only note, hidden from the customer. */
    public function addNote(string $orderNumber): ResponseInterface
    {
        $raw     = $this->request->getJSON(true) ?? $this->request->getPost();
        $in      = \App\Validation\Order\AddOrderNoteRequest::validated(is_array($raw) ? $raw : []);
        $updated = $this->orderService->addInternalNote($orderNumber, (int) $this->currentUser()->id, $in['note']);

        return $this->respondSuccess(AdminOrderPresenter::present($updated), 'تمت إضافة الملاحظة', ResponseInterface::HTTP_CREATED);
    }

    /**
     * POST /api/v1/admin/orders/{order_number}/lock
     *
     * Extend price lock for an order by N hours.
     */
    public function extendLock(string $orderNumber): ResponseInterface
    {
        $payload = $this->request->getJSON(true) ?? $this->request->getPost();
        $hours = (int) ($payload['hours'] ?? 4);

        if ($hours < 1 || $hours > 72) {
            throw new ValidationFailedException('فترة التمديد يجب أن تكون بين ساعة و 72 ساعة.', [
                'hours' => 'قيمة الساعات غير صالحة.',
            ]);
        }

        $user = $this->currentUser();
        $updated = $this->orderService->extendLock($orderNumber, $hours, (int) $user->id);
        $presented = AdminOrderPresenter::present($updated);

        return $this->respondSuccess($presented, 'تم تمديد فترة تثبيت السعر بنجاح');
    }

    /**
     * POST /api/v1/admin/orders/{order_number}/extend-lock {hours: 1|2|4}
     *
     * Extends the price lock (awaiting payment / receipt review only), audited, notifies the customer.
     */
    public function extendLockStrict(string $orderNumber): ResponseInterface
    {
        $payload = $this->request->getJSON(true) ?? $this->request->getPost();
        $hours   = filter_var($payload['hours'] ?? null, FILTER_VALIDATE_INT);
        $user    = $this->currentUser();
        $updated = $this->orderService->extendPriceLock($orderNumber, $hours === false ? 0 : (int) $hours, (int) $user->id);

        return $this->respondSuccess(AdminOrderPresenter::present($updated), 'تم تمديد فترة تثبيت السعر بنجاح');
    }

    /**
     * POST /api/v1/admin/orders/{order_number}/reset-orphan
     *
     * Reset or expire an orphan order stuck in payment_review without proofs.
     */
    public function resetOrphan(string $orderNumber): ResponseInterface
    {
        $user = $this->currentUser();
        $updated = $this->orderService->resetOrphanOrder($orderNumber, (int) $user->id);
        $presented = AdminOrderPresenter::present($updated);

        return $this->respondSuccess($presented, 'تمت معالجة الطلب وإعادته إلى حالته الصحيحة');
    }
}
