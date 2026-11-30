<?php

declare(strict_types=1);

namespace App\Validation\Catalog;

use App\Exceptions\ValidationFailedException;

/** Base of the per-request validation classes of the public catalog API (query-string input). */
abstract class CatalogRequest
{
    /** @var array<string,string> */
    protected array $errors = [];

    /** @return array<string,mixed> */
    abstract protected function rules(array $query): array;

    /** @return array<string,mixed> clean values; throws a 422 with per-field messages */
    public static function validated(array $query): array
    {
        $r = new static();
        $clean = $r->rules($query);
        if ($r->errors !== []) {
            throw new ValidationFailedException($r->errors);
        }
        return $clean;
    }

    protected function scalar(array $q, string $k): ?string
    {
        $v = $q[$k] ?? null;
        return is_string($v) && trim($v) !== '' ? trim($v) : null;
    }
}
