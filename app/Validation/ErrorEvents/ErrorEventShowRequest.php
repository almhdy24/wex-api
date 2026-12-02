<?php

declare(strict_types=1);

namespace App\Validation\ErrorEvents;

use App\Validation\Catalog\CatalogRequest;

/** GET /admin/error-events/{ref}: the ref is trimmed and lowercased, then must be exactly 32 hex characters. */
final class ErrorEventShowRequest extends CatalogRequest
{
    protected function rules(array $query): array
    {
        $ref = strtolower(trim((string) ($query['ref'] ?? '')));
        if (preg_match('/\A[0-9a-f]{32}\z/', $ref) !== 1) {
            $this->errors['ref'] = lang('ErrorLookup.ref_invalid');
        }

        return ['ref' => $ref];
    }
}
