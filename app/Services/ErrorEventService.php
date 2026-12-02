<?php

declare(strict_types=1);

namespace App\Services;

use App\Libraries\ErrorEventSanitizer;
use App\Libraries\ErrorHint;
use App\Libraries\RequestId;
use App\Models\ErrorEventModel;
use App\Models\UserModel;
use CodeIgniter\HTTP\RequestInterface;
use Throwable;

/**
 * Error reference lookup (docs/ERROR-LOOKUP.md): decides which failures are recorded, writes one sanitised row
 * (never throws), reads rows for the admin and prunes after 30 days.
 */
class ErrorEventService
{
    public const RETENTION_DAYS = 30;
    public const PRUNE_CHUNK    = 500;

    /** Path prefixes (relative to api/v1) where 401/403/422 are worth recording: login, orders, payment proofs, admin orders/payments. */
    public const WATCHED_PREFIXES = ['auth', 'orders', 'payment-proof', 'admin/orders', 'admin/payments'];

    /** Never recorded, whatever the status (probes, monitoring, static snapshots). */
    public const IGNORED_PREFIXES = ['health', 'ping', 'snapshots'];

    /** 4xx statuses recorded on watched paths. */
    public const WATCHED_STATUSES = [401, 403, 422];

    private static bool $warned = false;
    private static ?string $recordedRef = null;

    public function __construct(private ?ErrorEventModel $events = null)
    {
        $this->events ??= new ErrorEventModel();
    }

    /** Called by RequestIdFilter at the start of every request. */
    public static function resetRequest(): void
    {
        self::$recordedRef = null;
    }

    /** @param string $path already normalised (ErrorEventSanitizer::path) */
    public static function shouldRecord(int $status, string $path): bool
    {
        if ($status < 400 || $status > 599) {
            return false;
        }
        if (self::underPrefix($path, self::IGNORED_PREFIXES)) {
            return false;
        }
        if ($status >= 500) {
            return true;
        }

        return in_array($status, self::WATCHED_STATUSES, true) && self::underPrefix($path, self::WATCHED_PREFIXES);
    }

    /** @param list<string> $prefixes */
    private static function underPrefix(string $path, array $prefixes): bool
    {
        foreach ($prefixes as $p) {
            if ($path === $p || str_starts_with($path, $p . '/')) {
                return true;
            }
        }

        return false;
    }

    /**
     * Single cheap INSERT after the response is decided. Logging can never break a request: every failure is swallowed.
     */
    public function record(RequestInterface $request, int $status, ?Throwable $exception = null, string $message = ''): void
    {
        try {
            if (is_cli() && ENVIRONMENT !== 'testing') {
                return;
            }
            $path = ErrorEventSanitizer::path($request->getUri()->getPath());
            if (!self::shouldRecord($status, $path)) {
                return;
            }
            $ref = RequestId::current();
            if (self::$recordedRef === $ref) {
                return; // already written for this request (handler + responder both ran)
            }
            self::$recordedRef = $ref;

            $start = (float) ($_SERVER['REQUEST_TIME_FLOAT'] ?? 0);
            $ms    = $start > 0 ? (int) min(600000, max(0, round((microtime(true) - $start) * 1000))) : null;
            $user  = $request->auth_user ?? null;
            $raw   = $exception !== null ? $exception->getMessage() : $message;

            $this->events->record([
                'ref'             => $ref,
                'created_at'      => gmdate('Y-m-d H:i:s'),
                'method'          => substr(strtoupper(preg_replace('/[^A-Za-z]/', '', $request->getMethod()) ?? ''), 0, 8),
                'path'            => $path,
                'status'          => $status,
                'exception_class' => $exception !== null ? substr((new \ReflectionClass($exception))->getShortName(), 0, 80) : null,
                'safe_message'    => $raw === '' ? null : ErrorEventSanitizer::message($raw),
                'user_id'         => is_object($user) && isset($user->id) ? (int) $user->id : null,
                'app_version'     => ErrorEventSanitizer::appVersion($request->getHeaderLine('X-App-Version')),
                'platform'        => ErrorEventSanitizer::platform($request->getHeaderLine('X-Platform'), $request->getHeaderLine('X-Client'))->value,
                'duration_ms'     => $ms,
                'ip_hash'         => method_exists($request, 'getIPAddress') ? ErrorEventSanitizer::ipHash($request->getIPAddress()) : null,
                'repeat_count'    => 0,
            ]);
        } catch (Throwable $e) {
            if (!self::$warned) {
                self::$warned = true;
                log_message('warning', 'error_events write skipped: {class}', ['class' => $e::class]);
            }
        }
    }

    /** @return array<string,mixed>|null the admin shape, or null when there is no row */
    public function lookup(string $ref): ?array
    {
        $row = $this->events->findByRef($ref);

        return $row === null ? null : $this->present($row, $this->userNames([(int) ($row['user_id'] ?? 0)]));
    }

    /**
     * @param array<string,mixed> $filters validated filters
     * @return array{items:list<array<string,mixed>>,has_more:bool,last_id:?int}
     */
    public function list(array $filters, int $limit, ?int $beforeId): array
    {
        $q = $this->events->applyFilters($filters);
        if ($beforeId !== null) {
            $q->where('id <', $beforeId);
        }
        $rows    = $q->orderBy('id', 'DESC')->findAll($limit + 1);
        $hasMore = count($rows) > $limit;
        $rows    = array_slice($rows, 0, $limit);
        $names   = $this->userNames(array_map(static fn (array $r): int => (int) ($r['user_id'] ?? 0), $rows));

        return [
            'items'    => array_map(fn (array $r): array => $this->present($r, $names), $rows),
            'has_more' => $hasMore,
            'last_id'  => $rows === [] ? null : (int) end($rows)['id'],
        ];
    }

    /** @param list<int> $ids @return array<int,string> */
    private function userNames(array $ids): array
    {
        $ids = array_values(array_unique(array_filter($ids)));
        if ($ids === []) {
            return [];
        }
        $out = [];
        foreach ((new UserModel())->select('id, name')->whereIn('id', $ids)->findAll() as $u) {
            $out[(int) $u->id] = (string) $u->name;
        }

        return $out;
    }

    /** @param array<string,mixed> $r @param array<int,string> $names @return array<string,mixed> */
    private function present(array $r, array $names): array
    {
        $uid = (int) ($r['user_id'] ?? 0);

        return [
            'ref'             => (string) $r['ref'],
            'created_at'      => gmdate('Y-m-d\TH:i:s\Z', strtotime((string) $r['created_at'] . ' UTC')),
            'method'          => (string) $r['method'],
            'path'            => (string) $r['path'],
            'status'          => (int) $r['status'],
            'exception_class' => $r['exception_class'] !== null ? (string) $r['exception_class'] : null,
            'safe_message'    => $r['safe_message'] !== null ? (string) $r['safe_message'] : null,
            'user'            => $uid > 0 && isset($names[$uid]) ? ['id' => $uid, 'name' => $names[$uid]] : null,
            'app_version'     => $r['app_version'] !== null ? (string) $r['app_version'] : null,
            'platform'        => (string) $r['platform'],
            'duration_ms'     => $r['duration_ms'] !== null ? (int) $r['duration_ms'] : null,
            'repeat_count'    => (int) $r['repeat_count'],
            'hint_ar'         => ErrorHint::for((int) $r['status'], $r['exception_class'] !== null ? (string) $r['exception_class'] : null),
        ];
    }

    /**
     * Deletes rows older than 30 days in chunks of 500 until none are left or the time budget is used.
     *
     * @param float|null $deadline absolute microtime(true) limit; null = no limit
     * @return int rows deleted
     */
    public function prune(int $chunk = self::PRUNE_CHUNK, ?float $deadline = null, ?int $nowTs = null): int
    {
        $cutoff = gmdate('Y-m-d H:i:s', ($nowTs ?? time()) - self::RETENTION_DAYS * 86400);
        $total  = 0;
        do {
            $n      = $this->events->pruneChunk($cutoff, $chunk);
            $total += $n;
        } while ($n >= $chunk && ($deadline === null || microtime(true) < $deadline));

        return $total;
    }
}
