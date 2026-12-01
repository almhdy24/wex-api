<?php

declare(strict_types=1);

namespace App\Validation\Order;

use App\Validation\Store\StoreRequest;
use Config\Wex;

/** PATCH /admin/orders/{no}/status {status, note?, courier_name?, courier_phone?, cancelled_reason?} (R-07). */
final class UpdateOrderStatusRequest extends StoreRequest
{
    protected function rules(array $body, bool $partial): array
    {
        $status = $body['status'] ?? null;
        if (!is_string($status) || trim($status) === '') {
            $this->errors['status'] = 'حقل الحالة مطلوب.';
        } else {
            $status = trim($status) === 'delivered' ? Wex::ORDER_STATUS_COMPLETED : trim($status);
            if (!in_array($status, Wex::ORDER_STATUSES, true)) {
                $this->errors['status'] = 'الحالة المحددة غير معروفة.';
            }
        }
        $text = function (string $k, int $max, bool $multi = false) use ($body): ?string {
            $v = $body[$k] ?? null;
            if ($v === null || $v === '') {
                return null;
            }
            if (!is_scalar($v) || is_bool($v)) {
                $this->errors[$k] = 'قيمة غير صالحة.';

                return null;
            }
            $clean = self::cleanText((string) $v, $max, $multi);
            if (in_array($k, ['note', 'cancelled_reason'], true) && ($bad = \App\Libraries\ReferenceCurrencyWords::check($clean)) !== null) {
                $this->errors[$k] = $bad; // the customer reads both on the order timeline
            }

            return $clean === '' ? null : $clean;
        };
        $phone = $text('courier_phone', 20);
        if ($phone !== null && !preg_match('/^\+?[0-9 \-]{7,20}$/', $phone)) {
            $this->errors['courier_phone'] = 'رقم هاتف المندوب غير صالح.';
        }

        return [
            'status'           => $status,
            'note'             => $text('note', 500, true),
            'courier_name'     => $text('courier_name', 100),
            'courier_phone'    => $phone,
            'cancelled_reason' => $text('cancelled_reason', 255),
        ];
    }
}
