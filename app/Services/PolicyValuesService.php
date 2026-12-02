<?php

declare(strict_types=1);

namespace App\Services;

use App\Libraries\PolicyValues;
use App\Models\SettingModel;

/**
 * The 13 owner policy values: defaults in code (PolicyValues::defaults) < stored `policy_values` setting (JSON) <
 * the two live settings account_deletion_grace_days / order_retention_days for grace_days / retention_days
 * (those settings are the single source of truth the purge and deletion jobs read).
 */
class PolicyValuesService
{
    public const SETTING = 'policy_values';

    /** policy value key => setting key */
    public const SYNCED = ['grace_days' => 'account_deletion_grace_days', 'retention_days' => 'order_retention_days'];

    public function __construct(private ?SettingModel $settings = null)
    {
        $this->settings ??= new SettingModel();
    }

    /** @return array<string,mixed> the stored object (may be partial), [] when unset or corrupt */
    public function stored(): array
    {
        $row = $this->settings->where('key', self::SETTING)->first();
        $d   = $row ? json_decode((string) $row->value, true) : null;

        return is_array($d) ? array_intersect_key($d, array_flip(PolicyValues::KEYS)) : [];
    }

    /** @return array<string,string|array{ar:string,en:string}> all 13 keys */
    public function effective(): array
    {
        $out = PolicyValues::defaults();
        foreach ($this->stored() as $k => $v) {
            if (self::isFilled($v)) {
                $out[$k] = $v;
            }
        }
        foreach (self::SYNCED as $k => $settingKey) {
            $row = $this->settings->where('key', $settingKey)->first();
            if ($row && ctype_digit((string) $row->value)) {
                $out[$k] = (string) (int) $row->value;
            }
        }

        return $out;
    }

    private static function isFilled(mixed $v): bool
    {
        if (is_array($v)) {
            return trim((string) ($v['ar'] ?? '')) !== '' || trim((string) ($v['en'] ?? '')) !== '';
        }

        return is_string($v) && trim($v) !== '';
    }
}
