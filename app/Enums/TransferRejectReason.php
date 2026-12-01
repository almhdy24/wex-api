<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Why staff rejected a bank-transfer receipt (POST /admin/orders/{no}/proofs/{id}/review, action=reject).
 * The customer never sees the code: sentence() gives the Arabic text (app/Language/ar/Notify.php, rejectReason.*).
 */
enum TransferRejectReason: string
{
    case UnclearReceipt  = 'unclear_receipt';
    case AmountMismatch  = 'amount_mismatch';
    case WrongAccount    = 'wrong_account';
    case DuplicateReceipt = 'duplicate_receipt';
    case Other           = 'other';

    public const TEXT_MAX = 300;

    /** Fixed sentence for a coded reason; `other` has none (the staff text is the sentence). */
    public function sentence(): ?string
    {
        return $this === self::Other ? null : lang('Notify.rejectReason.' . $this->value);
    }

    /** @return list<string> */
    public static function codes(): array
    {
        return array_map(static fn (self $c): string => $c->value, self::cases());
    }
}
