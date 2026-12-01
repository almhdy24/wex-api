<?php

declare(strict_types=1);

namespace App\Validation\Order;

use App\Validation\Store\StoreRequest;

/** POST /admin/orders/{no}/notes {note}: staff-only note, 1 to 1000 characters after tags and control characters are stripped. */
final class AddOrderNoteRequest extends StoreRequest
{
    public const MAX = 1000;

    protected function rules(array $body, bool $partial): array
    {
        $raw  = $body['note'] ?? null;
        $note = '';
        if (!is_string($raw)) {
            $this->errors['note'] = lang('Notify.noteRequired');
        } else {
            $note = self::cleanText($raw, self::MAX + 1, true);
            if ($note === '') {
                $this->errors['note'] = lang('Notify.noteRequired');
            } elseif (mb_strlen($note) > self::MAX) {
                $this->errors['note'] = lang('Notify.noteTooLong', ['max' => self::MAX]);
            }
        }

        return ['note' => $note];
    }
}
