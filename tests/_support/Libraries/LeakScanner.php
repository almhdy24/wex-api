<?php

declare(strict_types=1);

namespace Tests\Support\Libraries;

/**
 * Finds keys that expose the internal reference price, the exchange rate or the reference currency
 * anywhere in a decoded JSON payload (any depth). Public API responses must contain none of them:
 * customers only ever see the final SDG price.
 */
final class LeakScanner
{
    /** Exact (lower-case) key names that are always a leak. */
    public const EXACT = [
        'price_aed', 'base_price', 'base_price_aed', 'reference_price', 'reference_currency', 'rate', 'rate_sdg',
        'exchange_rate', 'exchange_rate_sdg', 'rate_sdg_snapshot', 'compare_at_price', 'unit_price_aed',
        'line_total_aed', 'subtotal_aed', 'baseline_price_aed', 'price_usd', 'aed', 'usd', 'final_price_sdg',
        'price_rounding_step', 'rounding_step_sdg',
    ];

    /** Token pattern: a key made of words where any word is a reference-currency or rate word. */
    private const TOKENS = '/(^|[_\-.])(aed|usd|dirham|dirhams|rate|rates|exchange|fx)([_\-.]|$)/';

    /** Only the public shop contract includes the integer SDG grid used by both carts. */
    public static function findInShop(array $payload): array
    {
        $step = $payload['data']['price_rounding_step'] ?? null;
        if (!is_int($step) || $step < 1 || $step > 100000) {
            return ['data.price_rounding_step'];
        }
        unset($payload['data']['price_rounding_step']);

        return self::find($payload);
    }

    /** @return list<string> dotted paths of every offending key */
    public static function find(mixed $data, string $path = ''): array
    {
        $hits = [];
        if (!is_array($data)) {
            return $hits;
        }
        foreach ($data as $k => $v) {
            $p = $path === '' ? (string) $k : $path . '.' . $k;
            if (is_string($k)) {
                $low = strtolower($k);
                if (in_array($low, self::EXACT, true) || preg_match(self::TOKENS, $low) === 1) {
                    $hits[] = $p;
                }
            }
            array_push($hits, ...self::find($v, $p));
        }

        return $hits;
    }
}
