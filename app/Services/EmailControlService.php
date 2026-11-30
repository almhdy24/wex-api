<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\EmailTemplate;
use App\Models\EmailUsageModel;

/**
 * Email controls for shared hosting (docs/HOSTING-LIMITS.md): master switch, per-template switches and the
 * daily/hourly send caps with a reserve for code mails (OTP, deletion OTP), which are never blocked.
 * All periods are UTC. Cost: this class only reads settings and one counter row per period.
 */
class EmailControlService
{
    public const DEFAULT_DAILY       = 40;
    public const DEFAULT_HOURLY      = 8;
    public const DEFAULT_RESERVE_DAY  = 20;
    public const DEFAULT_RESERVE_HOUR = 4;

    /** @var callable():int */
    private $clock;

    public function __construct(private ?SettingService $settings = null, private ?EmailUsageModel $usage = null, ?callable $clock = null)
    {
        $this->settings ??= new SettingService();
        $this->usage    ??= new EmailUsageModel();
        $this->clock      = $clock ?? static fn (): int => time();
    }

    public function now(): int
    {
        return ($this->clock)();
    }

    public function masterEnabled(): bool
    {
        return SettingService::isOn($this->settings->get('email_enabled'), true);
    }

    /** @return array<string,bool> effective switch per toggleable template */
    public function templates(): array
    {
        $stored = json_decode((string) $this->settings->get('email_templates_enabled', ''), true);
        $out    = EmailTemplate::defaults();
        if (is_array($stored)) {
            foreach ($out as $k => $_) {
                if (array_key_exists($k, $stored)) {
                    $out[$k] = (bool) $stored[$k];
                }
            }
        }

        return $out;
    }

    /** Code mails always pass; unknown templates are treated as disabled. */
    public function templateAllowed(string $template): bool
    {
        $t = EmailTemplate::tryFrom($template);
        if ($t === null) {
            return false;
        }
        if ($t->isCode()) {
            return true;
        }

        return $this->masterEnabled() && ($this->templates()[$t->value] ?? false);
    }

    /** @return array{daily:int,hourly:int,reserve_daily:int,reserve_hourly:int} */
    public function limits(): array
    {
        $int = fn (string $k, int $d): int => max(1, (int) ($this->settings->get($k) ?? $d) ?: $d);
        $daily  = $int('email_daily_limit', self::DEFAULT_DAILY);
        $hourly = $int('email_hourly_limit', self::DEFAULT_HOURLY);

        return [
            'daily'          => $daily,
            'hourly'         => $hourly,
            'reserve_daily'  => min($daily, self::DEFAULT_RESERVE_DAY),
            'reserve_hourly' => min($hourly, self::DEFAULT_RESERVE_HOUR),
        ];
    }

    public function dayKey(): string
    {
        return gmdate('Y-m-d', $this->now());
    }

    public function hourKey(): string
    {
        return gmdate('Y-m-d H', $this->now());
    }

    /** @return array{day:array<string,int>,hour:array<string,int>} */
    public function counts(): array
    {
        return [
            'day'  => $this->usage->forPeriod('day', $this->dayKey()),
            'hour' => $this->usage->forPeriod('hour', $this->hourKey()),
        ];
    }

    /**
     * A non-code mail may go out only while (other sent + max(code sent, reserve)) stays under the cap,
     * so non-code mail can never eat the code reserve.
     */
    public function quotaAllows(): bool
    {
        $l = $this->limits();
        $c = $this->counts();
        foreach ([['day', 'daily', 'reserve_daily'], ['hour', 'hourly', 'reserve_hourly']] as [$p, $cap, $res]) {
            $other = $c[$p]['other'];
            if ($other + max($c[$p]['otp'], $l[$res]) >= $l[$cap]) {
                return false;
            }
        }

        return true;
    }

    /** Remaining non-code mails that fit right now (for bounded flush batches). */
    public function remainingNonCode(): int
    {
        $l   = $this->limits();
        $c   = $this->counts();
        $rem = PHP_INT_MAX;
        foreach ([['day', 'daily', 'reserve_daily'], ['hour', 'hourly', 'reserve_hourly']] as [$p, $cap, $res]) {
            $rem = min($rem, $l[$cap] - max($c[$p]['otp'], $l[$res]) - $c[$p]['other']);
        }

        return max(0, $rem);
    }

    /** Record one delivered mail. $class: otp | other. */
    public function record(string $class): void
    {
        $this->usage->bump('day', $this->dayKey(), $class);
        $this->usage->bump('hour', $this->hourKey(), $class);
    }

    /** Admin test mails are rate limited on their own counter (attempts, not deliveries). */
    public function recordTestAttempt(): void
    {
        $this->usage->bump('hour', $this->hourKey(), 'test');
    }

    public function testsThisHour(): int
    {
        return $this->counts()['hour']['test'];
    }
}
