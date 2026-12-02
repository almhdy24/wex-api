<?php

declare(strict_types=1);

namespace App\Services;

use App\Exceptions\ConflictException;
use App\Exceptions\IdempotencyKeyReusedException;
use App\Exceptions\ValidationFailedException;
use App\Models\AdminIdempotencyKeyModel;

/**
 * Idempotency-Key handling for admin actions (the order flow keeps its own column-based variant).
 * Same key + same body replays the stored result; same key + different body is 409 IDEMPOTENCY_KEY_REUSED;
 * a key still running is 409 CONFLICT. Keys live 24 hours.
 */
final class IdempotencyService
{
    public const TTL = 86400;

    public function __construct(private ?AdminIdempotencyKeyModel $keys = null)
    {
        $this->keys ??= new AdminIdempotencyKeyModel();
    }

    public static function validKey(string $key): bool
    {
        return preg_match('/\A[A-Za-z0-9_-]{8,64}\z/', $key) === 1;
    }

    /** Receipt uploads: up to 120 chars, [A-Za-z0-9_-:.] (the Flutter app derives keys with ':' and '.'). */
    public static function validProofKey(string $key): bool
    {
        return preg_match('/\A[A-Za-z0-9_:.-]{1,120}\z/', $key) === 1;
    }

    /**
     * Runs $action once per key. Returns [result, replayed].
     *
     * @param \Closure():array $action
     * @return array{0:array,1:bool}
     */
    public function run(int $userId, string $scope, string $key, string $requestHash, \Closure $action, ?int $now = null, bool $extendedKey = false): array
    {
        if (!($extendedKey ? self::validProofKey($key) : self::validKey($key))) {
            throw new ValidationFailedException(['idempotency_key' => lang('AdminList.idempotency_key_invalid')]);
        }
        $now ??= time();
        $nowS = gmdate('Y-m-d H:i:s', $now);

        $existing = $this->keys->findKey($userId, $scope, $key);
        if ($existing !== null && (string) $existing['expires_at'] <= $nowS) {
            $this->keys->purgeExpired($nowS);
            $existing = null;
        }
        if ($existing === null && !$this->keys->claim($userId, $scope, $key, $requestHash, $nowS, gmdate('Y-m-d H:i:s', $now + self::TTL))) {
            $existing = $this->keys->findKey($userId, $scope, $key); // lost a race with a parallel request
        } elseif ($existing === null) {
            return [$this->finish($userId, $scope, $key, $action), false];
        }

        if ($existing === null || !hash_equals((string) $existing['request_hash'], $requestHash)) {
            throw new IdempotencyKeyReusedException();
        }
        if ($existing['status'] === 'done') {
            $stored = json_decode((string) $existing['response_json'], true);

            return [is_array($stored) ? $stored : [], true];
        }
        throw new ConflictException(lang('AdminList.idempotency_in_progress'));
    }

    /** @param \Closure():array $action */
    private function finish(int $userId, string $scope, string $key, \Closure $action): array
    {
        try {
            $result = $action();
        } catch (\Throwable $e) {
            // Nothing was recorded as done: free the key so the admin can retry.
            $this->keys->where(['user_id' => $userId, 'scope' => $scope, 'key_value' => $key, 'status' => 'pending'])->delete();
            throw $e;
        }
        $this->keys->where(['user_id' => $userId, 'scope' => $scope, 'key_value' => $key])
            ->set(['status' => 'done', 'response_json' => json_encode($result, JSON_UNESCAPED_UNICODE)])->update();

        return $result;
    }
}
