<?php

declare(strict_types=1);

namespace App\Validation\Spec;

/** PATCH .../hide with optional {"hidden": true|false} (default true). */
final class HideRequest extends SpecRequest
{
    protected function rules(array $b, bool $partial): array
    {
        $h = $this->flag($b, 'hidden');
        return ['hidden' => $h ?? 1];
    }
}
