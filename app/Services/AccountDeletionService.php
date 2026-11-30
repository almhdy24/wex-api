<?php

declare(strict_types=1);

namespace App\Services;

use App\Entities\User;
use App\Enums\AccountDeletionStatus;
use App\Exceptions\ConflictException;
use App\Exceptions\ForbiddenException;
use App\Exceptions\TooManyRequestsException;
use App\Exceptions\ValidationFailedException;
use App\Models\AccountDataModel;
use App\Models\UserModel;
use Config\Wex;

/**
 * Account deletion requests: re-authenticated, then a grace period before AccountPurgeService removes the data.
 * OTP codes for deletion live under the key "delete:<email>" so a sign-in code can never confirm a deletion.
 */
class AccountDeletionService
{
    public const DEFAULT_GRACE_DAYS = 14;

    public function __construct(
        protected ?AccountDataModel $data = null,
        protected ?OtpService $otp = null,
        protected ?GoogleAuthService $google = null,
        protected ?MailService $mail = null,
        protected ?SettingService $settings = null,
        protected ?UserModel $users = null,
    ) {
        $this->data     ??= new AccountDataModel();
        $this->otp      ??= new OtpService();
        $this->google   ??= new GoogleAuthService();
        $this->mail     ??= new MailService();
        $this->settings ??= new SettingService();
        $this->users    ??= new UserModel();
    }

    public function graceDays(): int
    {
        $v = filter_var($this->settings->get('account_deletion_grace_days', null), FILTER_VALIDATE_INT);

        return ($v !== false && $v >= 1 && $v <= 90) ? $v : self::DEFAULT_GRACE_DAYS;
    }

    /** Authenticated step 1: mail a fresh code to the account's own email. */
    public function sendReauthCode(User $user, ?string $ip = null): void
    {
        $this->assertCustomer($user);
        $email = strtolower(trim((string) $user->email));
        if ($email === '') {
            throw new ValidationFailedException(['code' => lang('Account.no_email')]);
        }
        $this->mail->sendDeletionOtp($email, $this->otp->generate('delete:' . $email, $ip));
    }

    /** @return array{status:string, scheduled_at:?string, already_pending:bool} */
    public function requestWithCode(User $user, string $code): array
    {
        $this->assertCustomer($user);
        $this->otp->verify('delete:' . strtolower(trim((string) $user->email)), $code);

        return $this->schedule($user);
    }

    /** @return array{status:string, scheduled_at:?string, already_pending:bool} */
    public function requestWithGoogle(User $user, string $idToken): array
    {
        $this->assertCustomer($user);
        $profile = $this->google->verifyIdToken($idToken);
        $linked  = (string) ($user->google_id ?? '');
        $sameAccount = $linked !== ''
            ? hash_equals($linked, (string) $profile['google_id'])
            : strtolower((string) $profile['email']) === strtolower((string) $user->email);
        if (!$sameAccount) {
            throw new ValidationFailedException(['id_token' => lang('Account.google_mismatch')]);
        }

        return $this->schedule($user);
    }

    /**
     * Public step 1 (no session): always completes quietly so the response never reveals whether the email exists.
     */
    public function publicRequestCode(string $email, ?string $ip = null): void
    {
        // SEC-04: the response never waits for the code/mail work, so timing is the same for known and unknown
        // emails. Under php-fpm the work runs after the response is flushed; CLI (tests, spark) runs it inline.
        $work = function () use ($email, $ip): void {
            $user = $this->users->where('email', $email)->first();
            if ($user === null || !$user->isCustomer() || !$user->is_active) {
                return;
            }
            try {
                $this->mail->sendDeletionOtp($email, $this->otp->generate('delete:' . $email, $ip));
            } catch (TooManyRequestsException) {
                // swallowed on purpose: a cooldown message would confirm the account exists
            } catch (\Throwable $e) {
                log_message('error', 'deletion code mail failed: {msg}', ['msg' => $e->getMessage()]);
            }
        };
        if (PHP_SAPI === 'cli' || !function_exists('fastcgi_finish_request')) {
            $work();

            return;
        }
        register_shutdown_function(static function () use ($work): void {
            fastcgi_finish_request();
            $work();
        });
    }

    /**
     * Public step 2. Wrong code, unknown email and expired code all fail with the same error.
     *
     * @return array{status:string, scheduled_at:?string, already_pending:bool}
     */
    public function publicConfirm(string $email, string $code): array
    {
        $this->otp->verify('delete:' . $email, $code);
        $user = $this->users->where('email', $email)->first();
        if ($user === null || !$user->isCustomer() || !$user->is_active) {
            throw new ValidationFailedException(['code' => lang('Api.otp_invalid')]);
        }

        return $this->schedule($user);
    }

    /** Cancels a pending request (owner, authenticated). */
    public function cancel(User $user): void
    {
        if (!$this->data->clearDeletionRequest((int) $user->id)) {
            throw new ConflictException(lang('Account.deletion_not_pending'));
        }
    }

    /** Called by every successful sign-in: logging in cancels a pending deletion and tells the owner. */
    public function cancelOnLogin(User $user): void
    {
        try {
            if (empty($user->deletion_requested_at) || !$this->data->clearDeletionRequest((int) $user->id)) {
                return;
            }
            $this->notifyOwner($user, 'account_deletion_cancelled', lang('Account.notif_cancelled_title'), lang('Account.notif_cancelled_body'), 'account_deletion_cancelled', []);
        } catch (\Throwable $e) {
            log_message('error', 'cancelOnLogin failed: {msg}', ['msg' => $e->getMessage()]);
        }
    }

    /** @return array{status:string, scheduled_at:?string, already_pending:bool} */
    protected function schedule(User $user): array
    {
        $uid = (int) $user->id;
        $now = time();
        $at  = gmdate('Y-m-d H:i:s', $now);
        $due = gmdate('Y-m-d H:i:s', $now + $this->graceDays() * 86400);

        if (!$this->data->markDeletionRequested($uid, $at, $due)) {
            $row = $this->data->findUser($uid);
            $st  = AccountDeletionStatus::of($row['deletion_requested_at'] ?? null, $row['purged_at'] ?? null);
            if ($st !== AccountDeletionStatus::Pending) {
                throw new ConflictException(lang('Api.conflict'));
            }

            return ['status' => $st->value, 'scheduled_at' => self::iso($row['deletion_scheduled_at'] ?? null), 'already_pending' => true];
        }

        (new TokenService())->revokeAllUserTokens($uid);
        $this->notifyOwner($user, 'account_deletion_requested', lang('Account.notif_requested_title'),
            lang('Account.notif_requested_body', [self::arabicDate($due)]), 'account_deletion_requested', ['scheduled_date' => self::arabicDate($due)]);

        return ['status' => AccountDeletionStatus::Pending->value, 'scheduled_at' => self::iso($due), 'already_pending' => false];
    }

    protected function assertCustomer(User $user): void
    {
        if (!$user->isCustomer()) {
            throw new ForbiddenException(lang('Account.staff_blocked'));
        }
    }

    protected function notifyOwner(User $user, string $type, string $title, string $body, string $template, array $payload): void
    {
        (new NotificationService())->notify((int) $user->id, $type, $title, $body, null, null, [], ['skip_push' => true]);
        if (!empty($user->email)) {
            $this->mail->enqueue((int) $user->id, (string) $user->email, $title, $template, ['user_name' => $user->name] + $payload);
        }
    }

    public static function iso(?string $utc): ?string
    {
        return $utc ? gmdate('Y-m-d\TH:i:s\Z', strtotime($utc . ' UTC')) : null;
    }

    /** "26 نوفمبر 2026" in Khartoum time (UTC+2), Latin digits, per COPY-GUIDE. */
    public static function arabicDate(string $utc): string
    {
        $months = ['يناير', 'فبراير', 'مارس', 'أبريل', 'مايو', 'يونيو', 'يوليو', 'أغسطس', 'سبتمبر', 'أكتوبر', 'نوفمبر', 'ديسمبر'];
        $t = strtotime($utc . ' UTC') + 2 * 3600;

        return (int) gmdate('j', $t) . ' ' . $months[(int) gmdate('n', $t) - 1] . ' ' . gmdate('Y', $t);
    }
}
