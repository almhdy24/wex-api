<?php

declare(strict_types=1);

namespace App\Validation\Store;

/**
 * Order-handling limits written through PATCH /admin/settings:
 * review_sla_hours (1..720, default 72: a payment_review order nobody reviewed in that time is cancelled by cron) and
 * max_open_orders (1..50, default 10: open orders one customer may hold; OrderService::createOrder reads it).
 */
final class OpsSettingsRequest
{
    public const RANGES   = ['review_sla_hours' => [1, 720], 'max_open_orders' => [1, 50]];
    public const DEFAULTS = ['review_sla_hours' => 72, 'max_open_orders' => 10];
    public const KEYS     = ['review_sla_hours', 'max_open_orders'];

    /**
     * @param array<string,mixed> $data
     * @return array{0:array<string,string>,1:array<string,string>}
     */
    public static function check(array $data): array
    {
        $clean = [];
        $err   = [];
        foreach (self::RANGES as $k => [$min, $max]) {
            if (!array_key_exists($k, $data)) {
                continue;
            }
            $n = is_bool($data[$k]) ? false : filter_var($data[$k], FILTER_VALIDATE_INT);
            if ($n === false || $n < $min || $n > $max) {
                $err[$k] = lang('AdminList.setting_range', [$min, $max]);
            } else {
                $clean[$k] = (string) $n;
            }
        }

        return [$clean, $err];
    }
}
