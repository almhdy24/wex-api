<?php

declare(strict_types=1);

namespace App\Services;

use App\Exceptions\ValidationFailedException;
use App\Models\EmailOutboxModel;
use Config\Wex;

/** Admin view of the email quota (GET /admin/email/status) and the rate limited test mail. */
class EmailAdminService
{
    public const TEST_PER_HOUR = 3;

    public function __construct(
        private ?EmailControlService $controls = null,
        private ?EmailOutboxModel $outbox = null,
        private ?MailService $mail = null,
        private ?AuditLogService $audit = null,
    ) {
        $this->controls ??= new EmailControlService();
        $this->outbox   ??= new EmailOutboxModel();
        $this->audit    ??= new AuditLogService();
    }

    /** @return array<string,mixed> */
    public function status(): array
    {
        $l = $this->controls->limits();
        $c = $this->controls->counts();
        $q = fn (string $status) => $this->outbox->builder()->where('status', $status);

        $last = $this->outbox->builder()->select('template, last_error, created_at')
            ->where('last_error IS NOT NULL')->orderBy('id', 'DESC')->limit(1)->get()->getRowArray();

        $nextHour = (int) (floor($this->controls->now() / 3600) + 1) * 3600;
        $nextDay  = (int) (floor($this->controls->now() / 86400) + 1) * 86400;
        $iso      = static fn (int $t): string => gmdate('Y-m-d\TH:i:s\Z', $t);

        return [
            'enabled'    => $this->controls->masterEnabled(),
            'templates'  => $this->controls->templates(),
            'today'      => [
                'sent' => $c['day']['otp'] + $c['day']['other'], 'otp' => $c['day']['otp'], 'other' => $c['day']['other'],
                'limit' => $l['daily'], 'otp_reserve' => $l['reserve_daily'], 'resets_at' => $iso($nextDay),
            ],
            'hour'       => [
                'sent' => $c['hour']['otp'] + $c['hour']['other'], 'otp' => $c['hour']['otp'], 'other' => $c['hour']['other'],
                'limit' => $l['hourly'], 'otp_reserve' => $l['reserve_hourly'], 'resets_at' => $iso($nextHour),
            ],
            'queue_depth' => $q(Wex::EMAIL_STATUS_PENDING)->countAllResults(),
            'skipped'     => [
                'disabled' => $q(Wex::EMAIL_STATUS_SKIPPED_DISABLED)->countAllResults(),
                'quota'    => $q(Wex::EMAIL_STATUS_SKIPPED_QUOTA)->countAllResults(),
            ],
            'failed'      => $q(Wex::EMAIL_STATUS_FAILED)->countAllResults(),
            'last_error'  => $last ? [
                'template' => (string) $last['template'],
                'message'  => mb_substr((string) $last['last_error'], 0, 300),
                'at'       => $last['created_at'] ? gmdate('Y-m-d\TH:i:s\Z', strtotime($last['created_at'] . ' UTC')) : null,
            ] : null,
        ];
    }

    /**
     * Sends one test mail to the admin's own address. 3 attempts per UTC hour; it counts against the quota
     * like any other mail but is refused (not skipped silently) when the cap is reached.
     */
    public function sendTest(object $admin, ?string $ip = null): array
    {
        $to = trim((string) ($admin->email ?? ''));
        if ($to === '') {
            throw new ValidationFailedException(lang('Email.test_no_email'), ['email' => lang('Email.test_no_email')]);
        }
        if ($this->controls->testsThisHour() >= self::TEST_PER_HOUR) {
            throw new \App\Exceptions\TooManyRequestsException(3600 - ($this->controls->now() % 3600), lang('Email.test_rate'));
        }
        if (!$this->controls->quotaAllows()) {
            throw new ValidationFailedException(lang('Email.test_quota'), ['quota' => lang('Email.test_quota')]);
        }
        $this->controls->recordTestAttempt();

        $mail = $this->mail ?? new MailService(null, $this->controls);
        $body = '<p>' . htmlspecialchars(lang('Email.test_body'), ENT_QUOTES, 'UTF-8') . '</p>';
        $ok   = $mail->send($to, lang('Email.test_subject'), $body, lang('Email.test_body'));
        if ($ok) {
            $this->controls->record('other');
        }
        $this->audit->log((int) ($admin->id ?? 0) ?: null, 'email_test', 'email', null, ['ok' => $ok], $ip);

        if (!$ok) {
            throw new \App\Exceptions\ApiException(lang('Email.test_failed'), 502);
        }

        return ['sent' => true, 'to' => $to];
    }
}
