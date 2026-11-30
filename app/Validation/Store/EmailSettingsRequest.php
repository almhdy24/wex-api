<?php

declare(strict_types=1);

namespace App\Validation\Store;

use App\Enums\EmailTemplate;
use App\Libraries\Input;

/**
 * Validation of the email control settings written through PATCH /admin/settings:
 * email_enabled (bool), email_templates_enabled (partial map template => bool, merged into the stored map),
 * email_daily_limit (1..1000), email_hourly_limit (1..200, not above the daily limit).
 * The code mails (otp, account_deletion_otp) cannot be switched.
 */
final class EmailSettingsRequest
{
    public const KEYS = ['email_enabled', 'email_templates_enabled', 'email_daily_limit', 'email_hourly_limit'];

    public const DAILY_MAX  = 1000;
    public const HOURLY_MAX = 200;

    /**
     * @param array<string,mixed> $data
     * @param array<string,bool>  $currentTemplates effective map before the change
     * @param array{daily:int,hourly:int} $currentLimits
     * @return array{0:array<string,string>,1:array<string,string>} [values to store, errors by key]
     */
    public static function check(array $data, array $currentTemplates, array $currentLimits): array
    {
        $clean  = [];
        $errors = [];

        if (array_key_exists('email_enabled', $data)) {
            if (!is_bool($data['email_enabled'])) {
                $errors['email_enabled'] = lang('Email.master_shape');
            } else {
                $clean['email_enabled'] = $data['email_enabled'] ? '1' : '0';
            }
        }

        if (array_key_exists('email_templates_enabled', $data)) {
            $v = $data['email_templates_enabled'];
            if (!is_array($v) || ($v !== [] && array_is_list($v))) {
                $errors['email_templates_enabled'] = lang('Email.templates_shape');
            } else {
                $merged = $currentTemplates;
                foreach ($v as $key => $on) {
                    $t = EmailTemplate::tryFrom((string) $key);
                    if ($t === null || $t->isCode()) {
                        $errors['email_templates_enabled'] = lang('Email.template_unknown', [(string) $key]);
                        break;
                    }
                    if (!is_bool($on) && !in_array($on, [0, 1, '0', '1'], true)) {
                        $errors['email_templates_enabled'] = lang('Email.templates_shape');
                        break;
                    }
                    $merged[$t->value] = Input::bool($on);
                }
                if (!isset($errors['email_templates_enabled'])) {
                    $clean['email_templates_enabled'] = json_encode($merged, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
                }
            }
        }

        $daily  = $currentLimits['daily'];
        $hourly = $currentLimits['hourly'];
        foreach (['email_daily_limit' => self::DAILY_MAX, 'email_hourly_limit' => self::HOURLY_MAX] as $k => $max) {
            if (!array_key_exists($k, $data)) {
                continue;
            }
            $n = filter_var($data[$k], FILTER_VALIDATE_INT);
            if ($n === false || $n < 1 || $n > $max) {
                $errors[$k] = lang('Email.limit_range', [1, $max]);
                continue;
            }
            $clean[$k] = (string) $n;
            $k === 'email_daily_limit' ? $daily = $n : $hourly = $n;
        }
        if (!isset($errors['email_hourly_limit']) && !isset($errors['email_daily_limit']) && $hourly > $daily) {
            $errors['email_hourly_limit'] = lang('Email.hourly_above_daily');
        }

        return [$clean, $errors];
    }
}
