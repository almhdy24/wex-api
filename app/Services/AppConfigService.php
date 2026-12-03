<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\SettingModel;
use App\Validation\Store\AppConfigSettingsRequest;

/**
 * Public, cacheable client configuration. Built only from whitelisted settings with safe defaults:
 * never bank data, exchange rate, reviewer account, tokens or anything staff-only.
 */
class AppConfigService
{
    public const DEFAULT_MAINTENANCE_AR = 'المتجر في صيانة قصيرة. سيعود قريبًا.';

    /** Web policy pages: key => [path on the site, settings key that overrides it]. */
    public const POLICY_PAGES = [
        'privacy'        => ['/privacy', 'policy_url_privacy'],
        'terms'          => ['/terms', 'policy_url_terms'],
        'returns'        => ['/returns', 'policy_url_returns'],
        'delivery'       => ['/delivery', 'policy_url_delivery'],
        'delete_account' => ['/delete-account', 'policy_url_delete_account'],
        'contact'        => ['/contact', 'policy_url_contact'],
    ];

    public function __construct(protected ?SettingModel $settings = null, protected ?string $siteBase = null)
    {
        $this->settings ??= new SettingModel();
        $this->siteBase ??= \App\Libraries\SiteIdentity::baseUrl();
    }

    /** @return array<string,mixed> */
    public function build(): array
    {
        $map = [];
        foreach ($this->settings->findAll() as $s) {
            $map[$s->key] = $s->value;
        }
        $min    = $this->version($map['min_supported_version'] ?? null, '1.0.0');
        $latest = $this->version($map['latest_version'] ?? null, $min);
        if (version_compare($min, $latest, '>')) {
            $latest = $min;
        }
        $msg = trim((string) ($map['maintenance_message_ar'] ?? ''));

        return [
            'min_supported_version' => $min,
            'latest_version'        => $latest,
            'maintenance'           => [
                'enabled'    => SettingService::isOn($map['maintenance_enabled'] ?? null, false),
                'message_ar' => $msg !== '' ? $msg : self::DEFAULT_MAINTENANCE_AR,
            ],
            'store_hours'           => isset($map['store_hours']) && $map['store_hours'] !== '' ? (json_decode((string) $map['store_hours'], true) ?: null) : null,
            'whatsapp_number'       => preg_replace('/\D+/', '', (string) ($map['shop_whatsapp'] ?? '')) ?? '',
            'price_lock_hours'      => isset($map['lock_hours']) ? max(1, (int) $map['lock_hours']) : 4,
            'store_address'         => trim((string) ($map['shop_address'] ?? '')),
            'trust_points'          => TrustPointsService::active($map),
            'feature_flags'         => $this->flags($map['feature_flags'] ?? null),
            'store_url'             => $this->storeUrl($map['store_url'] ?? null),
            'policy_urls'           => $this->policyUrls($map),
            'network'               => $this->network($map['network_config'] ?? null),
            'promotions_version'    => max(0, (int) ($map['promotions_version'] ?? 0)),
        ];
    }

    /** @return array<string,mixed> defaults overridden per key by valid stored values (bad stored data never breaks the config) */
    private function network(mixed $raw): array
    {
        $out    = AppConfigSettingsRequest::networkDefaults();
        $stored = is_string($raw) ? json_decode($raw, true) : null;
        if (!is_array($stored)) {
            return $out;
        }
        foreach ($stored as $k => $v) {
            if (is_string($k) && isset(AppConfigSettingsRequest::NETWORK[$k]) && is_int($v)) {
                [, $min, $max] = AppConfigSettingsRequest::NETWORK[$k];
                if ($v >= $min && $v <= $max) {
                    $out[$k] = $v;
                }
            }
        }
        $probes = $stored['probes'] ?? null;
        if (is_array($probes) && $probes !== [] && count($probes) <= AppConfigSettingsRequest::NETWORK_MAX_PROBES
            && array_is_list($probes) && count(array_filter($probes, static fn ($u) => is_string($u) && AppConfigSettingsRequest::isHttpsUrl($u))) === count($probes)) {
            $out['probes'] = $probes;
        }

        return $out;
    }

    private function version(mixed $v, string $default): string
    {
        $s = is_string($v) ? trim($v) : '';

        return AppConfigSettingsRequest::isVersion($s) ? $s : $default;
    }

    /** One feature flag as clients see it in /app-config (defaults ON until switched off in the admin). */
    public function flagOn(string $name): bool
    {
        $row = $this->settings->where('key', 'feature_flags')->first();

        return $this->flags($row?->value)[$name] ?? false;
    }

    /** @return array<string,bool> every known flag, defaults overridden by the stored JSON */
    private function flags(mixed $raw): array
    {
        $out = AppConfigSettingsRequest::FLAG_DEFAULTS;
        $stored = is_string($raw) ? json_decode($raw, true) : null;
        if (is_array($stored)) {
            foreach ($stored as $k => $on) {
                if (array_key_exists($k, $out) && is_bool($on)) {
                    $out[$k] = $on;
                }
            }
        }

        return $out;
    }

    /** @param array<string,mixed> $map @return array<string,string> */
    private function policyUrls(array $map): array
    {
        $out = [];
        foreach (self::POLICY_PAGES as $name => [$path, $key]) {
            $out[$name] = $this->url($map[$key] ?? null, rtrim((string) $this->siteBase, '/') . $path);
        }

        return $out;
    }

    private function storeUrl(mixed $v): string
    {
        $s = is_string($v) ? trim($v) : '';

        return AppConfigSettingsRequest::isHttpsUrl($s) ? $s : '';
    }

    private function url(mixed $v, string $default): string
    {
        $s = is_string($v) ? trim($v) : '';

        return $s !== '' && \App\Libraries\SafeUrl::isSafeLink($s) ? $s : $default;
    }
}
