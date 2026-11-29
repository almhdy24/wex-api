<?php

declare(strict_types=1);

namespace App\Validation\Spec;

use App\Exceptions\ValidationFailedException;

/** Base of the per-request validation classes of the spec admin API. */
abstract class SpecRequest
{
    /** @var array<string,string> */
    protected array $errors = [];

    /** @return array<string,mixed> clean values (only keys that passed / were present) */
    abstract protected function rules(array $body, bool $partial): array;

    /** @return array<string,mixed> */
    public static function validated(array $body, bool $partial = false): array
    {
        $r = new static();
        $clean = $r->rules($body, $partial);
        if ($r->errors !== []) {
            throw new ValidationFailedException($r->errors);
        }
        return $clean;
    }

    protected function has(array $b, string $k, bool $partial): bool
    {
        return !$partial || array_key_exists($k, $b);
    }

    protected function str(array $b, string $k, int $max, bool $required, bool $partial, string $msg): ?string
    {
        if (!$this->has($b, $k, $partial)) {
            return null;
        }
        $v = $b[$k] ?? null;
        if ($v === null || $v === '') {
            if ($required) {
                $this->errors[$k] = $msg;
            }
            return null;
        }
        if (!is_string($v) || mb_strlen(trim($v)) > $max || ($required && trim($v) === '')) {
            $this->errors[$k] = $msg;
            return null;
        }
        return trim($v);
    }

    protected function flag(array $b, string $k): ?int
    {
        if (!array_key_exists($k, $b)) {
            return null;
        }
        $v = $b[$k];
        if (is_bool($v) || in_array($v, [0, 1, '0', '1'], true)) {
            return (int) (bool) $v;
        }
        $this->errors[$k] = 'القيمة يجب أن تكون نعم أو لا';
        return null;
    }

    protected function int(array $b, string $k, int $min, int $max): ?int
    {
        if (!array_key_exists($k, $b) || $b[$k] === null) {
            return null;
        }
        $v = filter_var($b[$k], FILTER_VALIDATE_INT, ['options' => ['min_range' => $min, 'max_range' => $max]]);
        if ($v === false) {
            $this->errors[$k] = "أدخل رقماً صحيحاً بين $min و$max";
            return null;
        }
        return $v;
    }

    protected function key(array $b, string $k, bool $partial): ?string
    {
        $v = $this->str($b, $k, 40, true, $partial, 'المعرّف مطلوب: حروف إنجليزية صغيرة وأرقام و_ فقط');
        if ($v !== null && !preg_match('/^[a-z][a-z0-9_]{1,39}$/', $v)) {
            $this->errors[$k] = 'المعرّف يجب أن يبدأ بحرف إنجليزي صغير ويحوي حروفاً وأرقاماً و_ فقط';
            return null;
        }
        return $v;
    }
}
