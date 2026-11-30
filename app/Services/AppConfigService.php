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
    public const DEFAULT_MAINTENANCE_AR = 'المتجر في صيانة قصيرة. نعود قريباً.';

    public function __construct(protected ?SettingModel $settings = null)
    {
        $this->settings ??= new SettingModel();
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
            'feature_flags'         => $this->flags($map['feature_flags'] ?? null),
            'policy_urls'           => [
                'privacy' => $this->url($map['policy_url_privacy'] ?? null, '/privacy-policy'),
                'terms'   => $this->url($map['policy_url_terms'] ?? null, '/terms'),
                'returns' => $this->url($map['policy_url_returns'] ?? null, '/returns'),
            ],
        ];
    }

    private function version(mixed $v, string $default): string
    {
        $s = is_string($v) ? trim($v) : '';

        return AppConfigSettingsRequest::isVersion($s) ? $s : $default;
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

    private function url(mixed $v, string $default): string
    {
        $s = is_string($v) ? trim($v) : '';

        return $s !== '' && \App\Libraries\SafeUrl::isSafeLink($s) ? $s : $default;
    }
}
