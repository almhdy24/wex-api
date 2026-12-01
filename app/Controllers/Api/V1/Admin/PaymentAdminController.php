<?php

namespace App\Controllers\Api\V1\Admin;

use App\Controllers\Api\V1\BaseApiController;
use App\Validation\Order\ReviewProofRequest;
use App\Presenters\AdminOrderPresenter;
use App\Services\PaymentProofService;
use CodeIgniter\HTTP\ResponseInterface;

/**
 * PaymentAdminController
 *
 * Review customer bank transfer receipts (approve / reject). Accessible by Admin and Staff.
 */
class PaymentAdminController extends BaseApiController
{
    protected PaymentProofService $proofService;

    public function __construct(?PaymentProofService $proofService = null)
    {
        $this->proofService = $proofService ?? new PaymentProofService();
    }

    /**
     * POST /api/v1/admin/orders/{order_number}/proofs/{id}/review
     *
     * Review receipt screenshot: approve (confirms order) or reject (returns to pending or expires).
     * reject needs reason_code (unclear_receipt|amount_mismatch|wrong_account|duplicate_receipt|other) and, for other, reason_text.
     */
    public function review(string $orderNumber, int $proofId): ResponseInterface
    {
        $raw = $this->request->getJSON(true) ?? $this->request->getPost();
        $in  = ReviewProofRequest::validated(is_array($raw) ? $raw : []);
        $user   = $this->currentUser();
        $action = $in['action'];

        $result = $this->proofService->reviewProof(
            orderNumber: $orderNumber,
            proofId: $proofId,
            action: $action,
            note: $in['note'],
            reviewerUserId: (int) $user->id,
            reasonCode: $in['reason_code'],
            reasonText: $in['reason_text']
        );

        $msg = ($action === 'approve')
            ? 'تم قبول إشعار التحويل البنكي وتأكيد الطلب بنجاح'
            : 'تم رفض إشعار التحويل البنكي وتحديث حالة الطلب';

        $presented = AdminOrderPresenter::present($result);

        return $this->respondSuccess($presented, $msg);
    }
}
