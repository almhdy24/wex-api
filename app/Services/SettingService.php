<?php

namespace App\Services;

use App\Entities\Setting;
use App\Exceptions\ValidationFailedException;
use App\Models\ExchangeRateModel;
use App\Models\SettingModel;
use App\Models\UserModel;

/**
 * SettingService
 *
 * Manages shop settings, public shop configuration, exchange rate updates,
 * and rate history auditing.
 */
class SettingService
{
    /** Owner-confirmed return policy (2026-12-01). Served whenever policy_return/returns_note is unset or blank. Same wording as the policy pages (wex-web values.json return_window + refund_method). */
    public const DEFAULT_RETURN_POLICY = 'لا يوجد إرجاع بعد الاستلام. يعاين العميل الجهاز عند الاستلام، فإذا ظهر فيه عيب تقني واضح يمنع الاستخدام العادي ولم يُذكر في صفحة الجهاز، يُرد إليه المبلغ المدفوع فورًا. وفي غير هذه الحالة لا يُقبل الإرجاع ولا الاسترداد بعد الاستلام. يُرد المبلغ المدفوع كاملًا، بالتحويل إلى الحساب الذي حوّل منه العميل.';

    public static function returnPolicy(?string $value): string
    {
        $v = trim((string) $value);

        return $v !== '' ? $v : self::DEFAULT_RETURN_POLICY;
    }

    protected SettingModel $settings;
    protected ExchangeRateModel $exchangeRates;
    protected AuditLogService $auditLogs;
    protected UserModel $users;

    /**
     * Allowed settings keys that can be updated via the admin settings API.
     */
    public const BOOLEAN_KEYS = ['orders_enabled', 'ticker_enabled', 'recent_purchases_enabled', 'push_enabled', 'maintenance_enabled'];

    /** Canonical key of the recent-purchases switch. `ticker_enabled` is its retired name (still accepted and echoed). */
    public const RECENT_PURCHASES_KEY = 'recent_purchases_enabled';

    /** Effective recent-purchases switch: the canonical key, else the retired one, else OFF. */
    public static function recentPurchasesOn(array $map): bool
    {
        return self::isOn($map[self::RECENT_PURCHASES_KEY] ?? ($map['ticker_enabled'] ?? null), false);
    }

    /**
     * Reads a stored boolean setting. Missing -> $default. '' counts as off: it is what a
     * JSON false was stored as before booleans were normalised, so old rows read correctly.
     */
    public static function isOn(mixed $value, bool $default): bool
    {
        if ($value === null) {
            return $default;
        }
        return !in_array(strtolower(trim((string) $value)), ['0', '', 'false', 'off', 'no'], true);
    }

    protected const ALLOWED_SETTING_KEYS = [
        'shop_name',
        'shop_address',
        'shop_phone',
        'shop_whatsapp',
        'working_hours',
        'bank_name',
        'bank_account_name',
        'bank_account_number',
        'lock_hours',
        'app_discount_percent',
        'rounding_step_sdg',
        'price_rounding_step',
        'trust_points',
        'low_stock_threshold',
        'payment_general_notes',
        'orders_enabled',
        'orders_disabled_message',
        'ticker_enabled',
        'recent_purchases_enabled',
        'shop_map_link',
        'social_facebook',
        'social_instagram',
        'footer_text',
        'delivery_notes',
        'policy_inspection',
        'policy_inspection_title',
        'policy_pickup',
        'policy_return',
        'inspection_note',
        'returns_note',
        'extra_delivery_note',
        'push_enabled',
        'maintenance_enabled',
        'min_supported_version',
        'latest_version',
        'maintenance_message_ar',
        'store_hours',
        'feature_flags',
        'policy_url_privacy',
        'policy_url_terms',
        'policy_url_returns',
        'policy_url_delivery',
        'policy_url_delete_account',
        'policy_url_contact',
        'store_url',
        'reviewer_account',
        'account_deletion_grace_days',
        'order_retention_days',
        'email_enabled',
        'email_templates_enabled',
        'email_daily_limit',
        'email_hourly_limit',
        'disk_budget_mb',
        'cron_time_budget_seconds',
        'media_max_upload_files',
        'media_max_assets',
        'review_sla_hours',
        'max_open_orders',
        'policy_values',
    ];

    public function __construct(
        ?SettingModel $settings = null,
        ?ExchangeRateModel $exchangeRates = null,
        ?AuditLogService $auditLogs = null,
        ?UserModel $users = null
    ) {
        $this->settings      = $settings ?? new SettingModel();
        $this->exchangeRates = $exchangeRates ?? new ExchangeRateModel();
        $this->auditLogs     = $auditLogs ?? new AuditLogService();
        $this->users         = $users ?? new UserModel();
    }

    /**
     * Get a setting by key with a fallback default.
     */
    public function get(string $key, mixed $default = null): mixed
    {
        $row = $this->settings->where('key', $key)->first();
        return $row ? $row->value : $default;
    }

    /**
     * Set or update a single setting by key.
     */
    public function set(string $key, string $value): void
    {
        $now = gmdate('Y-m-d H:i:s');
        $row = $this->settings->where('key', $key)->first();
        if ($row) {
            $this->settings->where('key', $key)->set([
                'value'      => $value,
                'updated_at' => $now,
            ])->update();
        } else {
            $this->settings->insert([
                'key'        => $key,
                'value'      => $value,
                'updated_at' => $now,
            ]);
        }
        if ($key === 'maintenance_enabled') {
            \App\Libraries\Maintenance::syncFlag(self::isOn($value, false));
        }
    }

    /**
     * Retrieve all settings as an associative key-value map with appropriate types.
     */
    public function getAllSettings(): array
    {
        $rows = $this->settings->findAll();
        $result = [];

        foreach ($rows as $row) {
            $val = $row->value;
            if (in_array($row->key, ['exchange_rate_sdg', 'lock_hours', 'app_discount_percent', 'rounding_step_sdg', 'price_rounding_step', 'low_stock_threshold'], true)) {
                $val = (int) $val;
            }
            if ($row->key === 'reviewer_account') {
                $a = json_decode((string) $val, true) ?: [];
                $val = ['enabled' => (bool) ($a['enabled'] ?? false), 'email' => (string) ($a['email'] ?? ''), 'code_set' => !empty($a['code_hash'])];
            }
            $result[$row->key] = $val;
        }

        // Effective email controls and hosting budget (defaults when never saved), see docs/HOSTING-LIMITS.md.
        $ctl = new EmailControlService($this);
        $lim = $ctl->limits();
        $result['email_enabled']           = $ctl->masterEnabled();
        $result['email_templates_enabled'] = $ctl->templates();
        $result['email_daily_limit']       = $lim['daily'];
        $result['email_hourly_limit']      = $lim['hourly'];
        foreach (\App\Validation\Store\HostingSettingsRequest::DEFAULTS as $k => $d) {
            $result[$k] = (int) ($result[$k] ?? $d) ?: $d;
        }

        foreach (\App\Validation\Store\OpsSettingsRequest::DEFAULTS as $k => $d) {
            $result[$k] = (int) ($result[$k] ?? $d) ?: $d;
        }

        // The retired name stays in the admin payload so the current admin page keeps working.
        $result[self::RECENT_PURCHASES_KEY] = self::recentPurchasesOn($result);
        $result['ticker_enabled']           = $result[self::RECENT_PURCHASES_KEY];

        $result['policy_values'] = (new PolicyValuesService($this->settings))->effective();
        $result['price_rounding_step'] = (int) ($result['price_rounding_step'] ?? 0) ?: PriceService::DEFAULT_STEP;
        // Admin form data: the effective trust points (defaults until saved), tokens left in place so they can be edited.
        $stored = $result['trust_points'] ?? null;
        $decoded = is_string($stored) ? json_decode($stored, true) : null;
        $result['trust_points'] = is_array($decoded) ? $decoded : TrustPointsService::DEFAULTS;

        return $result;
    }

    /**
     * Retrieve public shop configuration for mobile/web apps.
     * Exchange rate and bank details are omitted for customers.
     */
    public function getPublicSettings(): array
    {
        $all = $this->getAllSettings();

        $ordersEnabled = self::isOn($all['orders_enabled'] ?? null, true);
        $tickerEnabled = self::recentPurchasesOn($all);

        return [
            'shop_name'               => (string) ($all['shop_name'] ?? 'Wex Technology'),
            'shop_address'            => (string) ($all['shop_address'] ?? ''),
            'shop_phone'              => (string) ($all['shop_phone'] ?? ''),
            'shop_whatsapp'           => (string) ($all['shop_whatsapp'] ?? ''),
            'working_hours'           => (string) ($all['working_hours'] ?? ''),
            'shop_map_link'           => (string) ($all['shop_map_link'] ?? ''),
            'social_facebook'         => (string) ($all['social_facebook'] ?? ''),
            'social_instagram'        => (string) ($all['social_instagram'] ?? ''),
            'footer_text'             => (string) ($all['footer_text'] ?? ''),
            'delivery_notes'          => (string) ($all['delivery_notes'] ?? ($all['extra_delivery_note'] ?? '')),
            'extra_delivery_note'     => (string) ($all['extra_delivery_note'] ?? ($all['delivery_notes'] ?? '')),
            'policy_inspection_title' => (string) ($all['policy_inspection_title'] ?? ''),
            'policy_inspection'       => (string) ($all['policy_inspection'] ?? ($all['inspection_note'] ?? '')),
            'inspection_note'         => (string) ($all['inspection_note'] ?? ($all['policy_inspection'] ?? '')),
            'policy_pickup'           => (string) ($all['policy_pickup'] ?? ''),
            'policy_return'           => self::returnPolicy($all['policy_return'] ?? ($all['returns_note'] ?? '')),
            'returns_note'            => self::returnPolicy($all['returns_note'] ?? ($all['policy_return'] ?? '')),
            'lock_hours'              => (int) ($all['lock_hours'] ?? 4),
            'app_discount_percent'    => (int) ($all['app_discount_percent'] ?? 3),
            'orders_enabled'          => (bool) $ordersEnabled,
            'orders_disabled_message' => (string) ($all['orders_disabled_message'] ?? 'استقبال الطلبات متوقف مؤقتاً في الوقت الحالي، نعتذر عن الإزعاج.'),
            'recent_purchases_enabled' => (bool) $tickerEnabled,
            'ticker_enabled'          => (bool) $tickerEnabled,
            'payment_general_notes'   => (string) ($all['payment_general_notes'] ?? ''),
            'prices_updated_at'       => $this->getPricesUpdatedAt(),
        ];
    }

    /**
     * Records a new timestamp whenever exchange rate or product price_aed changes.
     */
    public function touchPricesUpdatedAt(): string
    {
        $now = gmdate('Y-m-d H:i:s');
        $row = $this->settings->where('key', 'prices_updated_at')->first();
        if ($row) {
            $this->settings->where('key', 'prices_updated_at')->set([
                'value'      => $now,
                'updated_at' => $now,
            ])->update();
        } else {
            $this->settings->insert([
                'key'        => 'prices_updated_at',
                'value'      => $now,
                'updated_at' => $now,
            ]);
        }

        return gmdate('Y-m-d\TH:i:s\Z', strtotime($now));
    }

    /**
     * Retrieves the latest prices_updated_at UTC ISO timestamp.
     */
    public function getPricesUpdatedAt(): string
    {
        $row = $this->settings->where('key', 'prices_updated_at')->first();
        if ($row && !empty($row->value)) {
            $ts = strtotime($row->value);
            return $ts ? gmdate('Y-m-d\TH:i:s\Z', $ts) : gmdate('Y-m-d\TH:i:s\Z');
        }

        $rateRow = $this->settings->where('key', 'exchange_rate_sdg')->first();
        if ($rateRow && !empty($rateRow->updated_at)) {
            return gmdate('Y-m-d\TH:i:s\Z', strtotime($rateRow->updated_at));
        }

        return gmdate('Y-m-d\TH:i:s\Z');
    }

    /**
     * Update settings with validation, type verification, and audit logging.
     *
     * @param array<string, mixed> $data
     * @throws ValidationFailedException
     */
    public function updateSettings(array $data, ?int $userId = null, ?string $ip = null): array
    {
        $errors = [];
        $updates = [];
        $policySync = [];

        // App-config keys have their own validation class (versions, hours JSON, feature flags, policy URLs).
        [$appClean, $appErrors] = \App\Validation\Store\AppConfigSettingsRequest::check($data);
        $errors = $appErrors;
        if (isset($appClean['min_supported_version']) xor isset($appClean['latest_version'])) {
            $cur = [
                'min_supported_version' => (string) $this->get('min_supported_version', '1.0.0'),
                'latest_version'        => (string) $this->get('latest_version', '1.0.0'),
            ];
            $min = $appClean['min_supported_version'] ?? $cur['min_supported_version'];
            $lat = $appClean['latest_version'] ?? $cur['latest_version'];
            if (version_compare($min, $lat, '>')) {
                $errors[isset($appClean['min_supported_version']) ? 'min_supported_version' : 'latest_version'] = lang('Store.cfg_version_order');
            }
        }

        // Email controls (HOSTING-LIMITS): own validation class, templates merge into the stored map.
        $emailCtl = new EmailControlService($this);
        [$emailClean, $emailErrors] = \App\Validation\Store\EmailSettingsRequest::check(
            $data,
            $emailCtl->templates(),
            ['daily' => $emailCtl->limits()['daily'], 'hourly' => $emailCtl->limits()['hourly']]
        );
        $errors += $emailErrors;
        [$hostClean, $hostErrors] = \App\Validation\Store\HostingSettingsRequest::check($data);
        $errors += $hostErrors;
        [$opsClean, $opsErrors] = \App\Validation\Store\OpsSettingsRequest::check($data);
        $errors += $opsErrors;

        foreach ($data as $key => $value) {
            if (!in_array($key, self::ALLOWED_SETTING_KEYS, true)) {
                continue; // Ignore keys outside whitelist
            }
            if (in_array($key, \App\Validation\Store\EmailSettingsRequest::KEYS, true)) {
                if (isset($emailClean[$key])) {
                    $updates[$key] = $emailClean[$key];
                }
                continue;
            }
            if (in_array($key, \App\Validation\Store\HostingSettingsRequest::KEYS, true)) {
                if (isset($hostClean[$key])) {
                    $updates[$key] = $hostClean[$key];
                }
                continue;
            }
            if (in_array($key, \App\Validation\Store\OpsSettingsRequest::KEYS, true)) {
                if (isset($opsClean[$key])) {
                    $updates[$key] = $opsClean[$key];
                }
                continue;
            }
            if ($key === 'trust_points') {
                [$json, $err] = \App\Validation\Store\TrustPointsRequest::check($value);
                $err !== null ? $errors[$key] = $err : $updates[$key] = (string) $json;
                continue;
            }
            if ($key === 'policy_values') {
                [$merged, $err, $sync] = \App\Validation\Store\PolicyValuesRequest::check($value, (new PolicyValuesService($this->settings))->stored());
                if ($err !== null) {
                    $errors[$key] = $err;
                } else {
                    $updates[$key] = (string) json_encode($merged, JSON_UNESCAPED_UNICODE);
                    $policySync    = $sync;
                }
                continue;
            }
            if ($key === 'reviewer_account') {
                [$json, $err] = \App\Validation\Store\ReviewerAccountRequest::check($value, $this->get('reviewer_account'));
                $err !== null ? $errors[$key] = $err : $updates[$key] = $json;
                continue;
            }
            if (in_array($key, \App\Validation\Store\AppConfigSettingsRequest::KEYS, true)) {
                if (isset($appClean[$key])) {
                    $updates[$key] = $appClean[$key];
                }
                continue;
            }

            // Numeric bounds checks
            if ($key === 'lock_hours') {
                $val = (int) $value;
                if ($val < 1 || $val > 72) {
                    $errors['lock_hours'] = 'مدة تثبيت السعر يجب أن تكون بين ساعة و72 ساعة.';
                } else {
                    $updates[$key] = (string) $val;
                }
            } elseif ($key === 'account_deletion_grace_days' || $key === 'order_retention_days') {
                $val = filter_var($value, FILTER_VALIDATE_INT);
                [$min, $max] = $key === 'order_retention_days' ? [30, 3650] : [1, 90];
                if ($val === false || $val < $min || $val > $max) {
                    $errors[$key] = lang('Account.setting_' . $key, [$min, $max]);
                } else {
                    $updates[$key] = (string) $val;
                }
            } elseif ($key === 'app_discount_percent') {
                $val = (int) $value;
                if ($val < 0 || $val > 50) {
                    $errors['app_discount_percent'] = 'نسبة خصم التطبيق يجب أن تكون بين 0% و 50%.';
                } else {
                    $updates[$key] = (string) $val;
                }
            } elseif ($key === 'price_rounding_step' || $key === 'rounding_step_sdg') {
                // rounding_step_sdg is the retired name: it writes the one setting the price path reads.
                $val = is_bool($value) ? 0 : (filter_var($value, FILTER_VALIDATE_INT) === false ? 0 : (int) $value);
                if ($val < PriceService::MIN_STEP || $val > PriceService::MAX_STEP) {
                    $errors[$key] = lang('Store.price_step_range', [(string) PriceService::MIN_STEP, (string) PriceService::MAX_STEP]);
                } else {
                    $updates[PriceService::SETTING_STEP] = (string) $val;
                }
            } elseif ($key === 'low_stock_threshold') {
                $val = (int) $value;
                if ($val < 0 || $val > 100) {
                    $errors['low_stock_threshold'] = 'حد تنبيه المخزون يجب أن يكون بين 0 و 100.';
                } else {
                    $updates[$key] = (string) $val;
                }
            } elseif (in_array($key, self::BOOLEAN_KEYS, true)) {
                // JSON booleans: (string) false === '' was stored and read back as "on", so
                // turning orders off from the admin panel never reached the storefront.
                $updates[$key === 'ticker_enabled' ? self::RECENT_PURCHASES_KEY : $key] = \App\Libraries\Input::bool($value) ? '1' : '0';
            } elseif ($key === 'shop_map_link') {
                $val = trim((string) $value);
                if (!\App\Libraries\SafeUrl::isSafeLink($val)) {
                    $errors['shop_map_link'] = 'رابط الخريطة غير صالح، يجب أن يبدأ بالبادئة https://';
                } else {
                    $updates[$key] = $val;
                }
            } else {
                // String settings
                $updates[$key] = trim((string) $value);
            }
        }

        // Ordering cannot be opened before the shop is set up (fresh installs start closed).
        if (($updates['orders_enabled'] ?? null) === '1') {
            $setup = (new SetupStatusService())->status();
            if (!$setup['complete']) {
                $labels = array_map(static fn ($m) => $m['label'], array_filter($setup['missing'], static fn ($m) => $m['required']));
                $errors['orders_enabled'] = 'أكمل إعداد المتجر قبل فتح الطلبات: ' . implode('، ', $labels) . '.';
            }
        }

        if (!empty($errors)) {
            throw new ValidationFailedException('بيانات الإعدادات غير صحيحة.', $errors);
        }

        // grace_days / retention_days live in two places that must never disagree.
        foreach ($policySync as $settingKey => $val) {
            if (isset($updates[$settingKey]) && $updates[$settingKey] !== $val) {
                throw new ValidationFailedException('بيانات الإعدادات غير صحيحة.', ['policy_values' => lang('Pages.pv_conflict', [$settingKey])]);
            }
            $updates[$settingKey] = $val;
        }
        $pvKeys = array_flip(PolicyValuesService::SYNCED);
        $touched = array_intersect_key($updates, $pvKeys);
        if ($touched !== []) {
            $pv = isset($updates['policy_values'])
                ? (json_decode($updates['policy_values'], true) ?: [])
                : (new PolicyValuesService($this->settings))->stored();
            foreach ($touched as $settingKey => $val) {
                $pv[$pvKeys[$settingKey]] = $val;
            }
            $updates['policy_values'] = (string) json_encode($pv, JSON_UNESCAPED_UNICODE);
        }

        if (empty($updates)) {
            return $this->getAllSettings();
        }

        $now = gmdate('Y-m-d H:i:s');
        $oldValues = [];

        $db = \Config\Database::connect();
        $db->transStart();
        foreach ($updates as $key => $val) {
            $row = $this->settings->where('key', $key)->first();
            if ($row) {
                $oldValues[$key] = $row->value;
                $this->settings->where('key', $key)->set([
                    'value'      => $val,
                    'updated_at' => $now,
                ])->update();
            } else {
                $oldValues[$key] = null;
                $this->settings->insert([
                    'key'        => $key,
                    'value'      => $val,
                    'updated_at' => $now,
                ]);
            }
        }

        $db->transComplete();
        if ($db->transStatus() === false) {
            throw new \RuntimeException('settings update failed');
        }
        if (array_key_exists('maintenance_enabled', $updates)) {
            \App\Libraries\Maintenance::syncFlag(self::isOn((string) $updates['maintenance_enabled'], false));
        }

        // A new rounding step changes every final price: stored values go stale, cron/CLI refills them in chunks.
        if (array_key_exists(PriceService::SETTING_STEP, $updates) && (string) ($oldValues[PriceService::SETTING_STEP] ?? '') !== $updates[PriceService::SETTING_STEP]) {
            $recompute = new PriceRecomputeService();
            $recompute->markStale();
            $recompute->recompute(200, microtime(true) + 2.0);
            $this->touchPricesUpdatedAt();
        }

        // Record audit log
        $this->auditLogs->log(
            $userId,
            'update_settings',
            'settings',
            null,
            ['old' => $this->redact($oldValues), 'new' => $this->redact($updates)],
            $ip
        );

        return $this->getAllSettings();
    }

    /** Secrets never reach the audit log (the reviewer code hash). */
    private function redact(array $values): array
    {
        if (array_key_exists('reviewer_account', $values) && $values['reviewer_account'] !== null) {
            $a = json_decode((string) $values['reviewer_account'], true) ?: [];
            $values['reviewer_account'] = ['enabled' => (bool) ($a['enabled'] ?? false), 'email' => (string) ($a['email'] ?? '')];
        }

        return $values;
    }

    /**
     * Update exchange rate in whole SDG per 1 AED.
     * Records new setting, saves historical entry in exchange_rates, and writes audit log.
     *
     * @throws ValidationFailedException
     */
    public function updateExchangeRate(int $rateSdg, ?int $userId = null, ?string $ip = null): array
    {
        if ($rateSdg < 100 || $rateSdg > 50000) {
            throw new ValidationFailedException('سعر الصرف يجب أن يكون بين 100 و50000 ج.س لكل درهم.', [
                'rate_sdg' => 'قيمة سعر الصرف خارج النطاق المقبول.',
            ]);
        }

        $now = gmdate('Y-m-d H:i:s');

        // Fetch old rate
        $oldRow = $this->settings->where('key', 'exchange_rate_sdg')->first();
        $oldRate = $oldRow ? (int) $oldRow->value : 0;

        // Update settings table
        if ($oldRow) {
            $this->settings->where('key', 'exchange_rate_sdg')->set([
                'value'      => (string) $rateSdg,
                'updated_at' => $now,
            ])->update();
        } else {
            $this->settings->insert([
                'key'        => 'exchange_rate_sdg',
                'value'      => (string) $rateSdg,
                'updated_at' => $now,
            ]);
        }

        // Record in exchange_rates history table
        $rateId = $this->exchangeRates->insert([
            'rate_sdg'   => $rateSdg,
            'changed_by' => $userId,
            'created_at' => $now,
        ]);

        // Write audit log
        $this->auditLogs->log(
            $userId,
            'rate_updated',
            'exchange_rates',
            $rateId,
            [
                'old_rate_sdg' => $oldRate,
                'new_rate_sdg' => $rateSdg,
            ],
            $ip
        );

        // Touch prices_updated_at
        $this->touchPricesUpdatedAt();

        // Stored final prices follow the rate: mark stale, refill a first chunk now, cron finishes the rest.
        $recompute = new PriceRecomputeService();
        $recompute->markStale();
        $recompute->recompute(200, microtime(true) + 2.0);

        return [
            'rate_sdg'   => $rateSdg,
            'updated_at' => gmdate('Y-m-d\TH:i:s\Z', strtotime($now)),
        ];
    }

    /**
     * Get paginated exchange rate history.
     */
    public function getRateHistory(int $page = 1, int $perPage = 20): array
    {
        $page    = max(1, $page);
        $perPage = max(1, min(50, $perPage));

        $total = $this->exchangeRates->countAllResults(false);
        $offset = ($page - 1) * $perPage;

        $rows = $this->exchangeRates
            ->orderBy('id', 'DESC')
            ->findAll($perPage, $offset);

        // Preload user names for changed_by
        $userIds = array_values(array_filter(array_map(fn($r) => $r->changed_by, $rows)));
        $usersMap = [];
        if (!empty($userIds)) {
            $userRows = $this->users->whereIn('id', $userIds)->findAll();
            foreach ($userRows as $u) {
                $usersMap[$u->id] = $u->name;
            }
        }

        $items = [];
        foreach ($rows as $row) {
            $items[] = [
                'id'         => $row->id,
                'rate_sdg'   => (int) $row->rate_sdg,
                'changed_by' => $row->changed_by ? [
                    'id'   => $row->changed_by,
                    'name' => $usersMap[$row->changed_by] ?? null,
                ] : null,
                'created_at' => $row->created_at ? gmdate('Y-m-d\TH:i:s\Z', strtotime($row->created_at)) : null,
            ];
        }

        return [
            'items' => $items,
            'meta'  => [
                'page'        => $page,
                'per_page'    => $perPage,
                'total'       => $total,
                'total_pages' => (int) ceil($total / $perPage),
            ],
        ];
    }
}
