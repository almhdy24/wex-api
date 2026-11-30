<?php

declare(strict_types=1);

namespace App\Validation\Store;

use App\Enums\CouponType;

/** POST/PATCH /admin/coupons */
final class CouponAdminRequest extends StoreRequest
{
    protected function rules(array $b, bool $partial): array
    {
        $out = [];
        if (!$partial || array_key_exists('code', $b)) {
            $code = \App\Services\CouponService::normalize((string) ($b['code'] ?? ''));
            if ($code === null) {
                $this->errors['code'] = lang('Store.coupon_code_format');
            } else {
                $out['code'] = $code;
            }
        }
        $type = null;
        if (!$partial || array_key_exists('type', $b)) {
            $type = CouponType::tryFrom((string) ($b['type'] ?? ''));
            if ($type === null) {
                $this->errors['type'] = lang('Store.coupon_type_invalid');
            } else {
                $out['type'] = $type;
            }
        }
        if (!$partial || array_key_exists('value', $b)) {
            $v = $this->int($b['value'] ?? null, 1, 100000000);
            if ($v === null) {
                $this->errors['value'] = lang('Store.coupon_value_invalid');
            } elseif ($type === CouponType::Percent && $v > 90) {
                $this->errors['value'] = lang('Store.coupon_percent_range');
            } else {
                $out['value'] = $v;
            }
        }
        foreach (['min_total' => 0, 'max_uses' => 1, 'per_user_limit' => 1] as $k => $min) {
            if (array_key_exists($k, $b)) {
                if ($b[$k] === null || $b[$k] === '') {
                    $out[$k] = $k === 'min_total' ? 0 : null;
                    continue;
                }
                $v = $this->int($b[$k], $min, 1000000000);
                if ($v === null) {
                    $this->errors[$k] = lang('Store.coupon_number_invalid');
                } else {
                    $out[$k] = $v;
                }
            }
        }
        foreach (['starts_at', 'ends_at'] as $k) {
            if (array_key_exists($k, $b)) {
                if ($b[$k] === null || $b[$k] === '') {
                    $out[$k] = null;
                    continue;
                }
                $ts = is_string($b[$k]) ? strtotime($b[$k]) : false;
                if ($ts === false) {
                    $this->errors[$k] = lang('Store.coupon_date_invalid');
                } else {
                    $out[$k] = gmdate('Y-m-d H:i:s', $ts);
                }
            }
        }
        if (isset($out['starts_at'], $out['ends_at']) && strtotime($out['ends_at']) <= strtotime($out['starts_at'])) {
            $this->errors['ends_at'] = lang('Store.coupon_window');
        }
        if (array_key_exists('active', $b)) {
            if (!is_bool($b['active']) && !in_array($b['active'], [0, 1, '0', '1'], true)) {
                $this->errors['active'] = lang('Store.coupon_flag_invalid');
            } else {
                $out['active'] = (int) (bool) $b['active'];
            }
        } elseif (!$partial) {
            $out['active'] = 1;
        }

        return $out;
    }

    private function int(mixed $v, int $min, int $max): ?int
    {
        if (is_int($v) || (is_string($v) && preg_match('/\A\d{1,10}\z/', $v) === 1)) {
            $i = (int) $v;
            return $i >= $min && $i <= $max ? $i : null;
        }
        return null;
    }
}
