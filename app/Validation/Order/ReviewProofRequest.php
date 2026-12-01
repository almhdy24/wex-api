<?php

declare(strict_types=1);

namespace App\Validation\Order;

use App\Enums\TransferRejectReason;
use App\Libraries\BannedPhrases;
use App\Libraries\ReferenceCurrencyWords;
use App\Validation\Store\StoreRequest;

/**
 * POST /admin/orders/{no}/proofs/{id}/review
 *   approve: {action:"approve", note?}
 *   reject:  {action:"reject", reason_code: unclear_receipt|amount_mismatch|wrong_account|duplicate_receipt|other, reason_text?}
 *            reason_text is required for `other`; at most 300 characters. Legacy `note` is read as reason_text.
 */
final class ReviewProofRequest extends StoreRequest
{
    protected function rules(array $body, bool $partial): array
    {
        $action = $body['action'] ?? null;
        $action = is_string($action) ? trim($action) : '';
        if (!in_array($action, ['approve', 'reject'], true)) {
            $this->errors['action'] = lang('Notify.reviewActionInvalid');
        }

        $note = null;
        $code = null;
        $text = null;

        if ($action === 'approve') {
            $raw = $body['note'] ?? null;
            if (is_string($raw) && trim($raw) !== '') {
                $note = self::cleanText($raw, 500, true);
                if (($bad = ReferenceCurrencyWords::check($note)) !== null) {
                    $this->errors['note'] = $bad;
                }
            }
        }

        if ($action === 'reject') {
            $rawCode = $body['reason_code'] ?? null;
            $reason  = is_string($rawCode) ? TransferRejectReason::tryFrom(trim($rawCode)) : null;
            if ($reason === null) {
                $this->errors['reason_code'] = lang('Notify.rejectReasonRequired');
            } else {
                $code = $reason->value;
            }

            $rawText = $body['reason_text'] ?? $body['note'] ?? null;
            if ($rawText !== null && !is_string($rawText)) {
                $this->errors['reason_text'] = lang('Notify.rejectTextInvalid');
            } elseif (is_string($rawText)) {
                $text = self::cleanText($rawText, 100000);
                if (mb_strlen($text) > TransferRejectReason::TEXT_MAX) {
                    $this->errors['reason_text'] = lang('Notify.rejectTextTooLong', ['max' => TransferRejectReason::TEXT_MAX]);
                } elseif ($text === '') {
                    $text = null;
                } elseif (($banned = BannedPhrases::check($text) ?? ReferenceCurrencyWords::check($text)) !== null) {
                    $this->errors['reason_text'] = $banned;
                }
            }
            if ($reason === TransferRejectReason::Other && $text === null && !isset($this->errors['reason_text'])) {
                $this->errors['reason_text'] = lang('Notify.rejectTextRequired');
            }
        }

        return ['action' => $action, 'note' => $note, 'reason_code' => $code, 'reason_text' => $text];
    }
}
