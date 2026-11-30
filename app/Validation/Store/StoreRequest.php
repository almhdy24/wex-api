<?php

declare(strict_types=1);

namespace App\Validation\Store;

use App\Exceptions\ValidationFailedException;

/** Base of the per-request validation classes of the store-feature API (JSON body input). */
abstract class StoreRequest
{
    /** @var array<string,string> */
    protected array $errors = [];

    /** @return array<string,mixed> */
    abstract protected function rules(array $body, bool $partial): array;

    /** @return array<string,mixed> clean values; throws a 422 with per-field messages */
    public static function validated(array $body, bool $partial = false): array
    {
        $r = new static();
        $clean = $r->rules($body, $partial);
        if ($r->errors !== []) {
            throw new ValidationFailedException($r->errors);
        }
        return $clean;
    }

    protected function positiveInt(array $b, string $k, string $msgKey, bool $required = true): ?int
    {
        $v = $b[$k] ?? null;
        if ($v === null || $v === '') {
            if ($required) {
                $this->errors[$k] = lang($msgKey);
            }
            return null;
        }
        if (is_int($v) || (is_string($v) && ctype_digit($v))) {
            $i = (int) $v;
            if ($i >= 1 && $i <= 2147483647) {
                return $i;
            }
        }
        $this->errors[$k] = lang($msgKey);
        return null;
    }

    /** Plain single-line-safe text: control chars stripped, tags removed, whitespace collapsed (newlines kept as one). */
    public static function cleanText(string $s, int $max, bool $multiline = false): string
    {
        $s = strip_tags($s);
        $s = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F\x{200B}-\x{200F}\x{202A}-\x{202E}\x{2066}-\x{2069}]/u', '', $s) ?? '';
        if ($multiline) {
            $s = preg_replace("/\r\n?/", "\n", $s) ?? '';
            $s = preg_replace("/[ \t]+/", ' ', $s) ?? '';
            $s = preg_replace("/\n{3,}/", "\n\n", $s) ?? '';
        } else {
            $s = preg_replace('/\s+/u', ' ', $s) ?? '';
        }
        return mb_substr(trim($s), 0, $max);
    }
}
