<?php

declare(strict_types=1);

namespace App\Services;

use App\Exceptions\TooManyRequestsException;
use App\Models\SettingModel;
use App\Models\UserModel;

/**
 * Store-review (Google Play / App Store) sign-in without email delivery.
 *
 * Setting `reviewer_account` = {"enabled":false,"email":"","code_hash":""}; absent = disabled.
 * The bypass applies ONLY when: enabled, the email matches exactly, the code matches the stored hash,
 * the account is (or will be created as) a plain customer, and the failure limit is not exhausted.
 * It replaces the OTP check, nothing else: same tokens, same permissions as any customer.
 */
class ReviewerAccountService
{
    public const MAX_FAILURES = 5;
    public const WINDOW_SECONDS = 900;

    public function __construct(protected ?SettingModel $settings = null)
    {
        $this->settings ??= new SettingModel();
    }

    /** @return array{enabled:bool,email:string,code_hash:string} */
    public function config(): array
    {
        $row = $this->settings->where('key', 'reviewer_account')->first();
        $a = $row ? json_decode((string) $row->value, true) : null;

        return [
            'enabled'   => is_array($a) && ($a['enabled'] ?? false) === true,
            'email'     => is_array($a) ? strtolower((string) ($a['email'] ?? '')) : '',
            'code_hash' => is_array($a) ? (string) ($a['code_hash'] ?? '') : '',
        ];
    }

    /** True when this email is the active reviewer email (used to skip sending OTP mail). */
    public function isReviewerEmail(string $email): bool
    {
        $c = $this->config();

        return $c['enabled'] && $c['email'] !== '' && hash_equals($c['email'], strtolower(trim($email)));
    }

    /**
     * Decides the bypass for a verify request.
     *
     * @return bool true = authenticated as reviewer (skip OTP); false = not a reviewer attempt or wrong code
     * @throws TooManyRequestsException when the failure limit is exhausted for the reviewer email
     */
    public function authorize(string $email, string $code, ?string $ip): bool
    {
        if (!$this->isReviewerEmail($email)) {
            return false;
        }
        $c = $this->config();
        $key = 'reviewer_fail_' . sha1($c['email']);
        $state = cache($key) ?: ['n' => 0, 'until' => 0];
        if ($state['n'] >= self::MAX_FAILURES && $state['until'] > time()) {
            throw new TooManyRequestsException(max(1, $state['until'] - time()));
        }

        $u = (new UserModel())->where('email', $c['email'])->first();
        $roleOk = $u === null || $u->role === 'customer';
        if ($roleOk && $c['code_hash'] !== '' && password_verify(trim($code), $c['code_hash'])) {
            cache()->delete($key);
            (new AuditLogService())->log($u ? (int) $u->id : null, 'reviewer_login', 'user', $u ? (int) $u->id : null, ['email' => $c['email']], $ip);

            return true;
        }

        $n = ($state['until'] > time() ? $state['n'] : 0) + 1;
        cache()->save($key, ['n' => $n, 'until' => time() + self::WINDOW_SECONDS], self::WINDOW_SECONDS);
        (new AuditLogService())->log(null, 'reviewer_login_failed', 'user', null, ['email' => $c['email'], 'attempt' => $n], $ip);

        return false;
    }
}
