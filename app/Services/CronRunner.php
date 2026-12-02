<?php

namespace App\Services;

/**
 * CronRunner
 *
 * Runs the periodic jobs in one bounded pass, for shared hosting without a real crontab
 * (HelioHost: Plesk "Scheduled Tasks" — CLI or "Fetch a URL" — or an external pinger).
 *
 * - Overlap-safe: a non-blocking flock on WRITEPATH/cron.lock; a second run returns 'busy'.
 * - Time-boxed: wall budget = setting cron_time_budget_seconds (env CRON_TIME_BUDGET_SECONDS, default 20). Each task
 *   gets the absolute deadline (microtime float) as its argument and may stop early by returning ['more' => true].
 * - Resume next tick: tasks skipped for time, tasks that report 'more', and tasks that hit their per-tick cap
 *   (CAPS) are remembered in the state file and run FIRST on the next tick.
 * - Idempotent: every task is safe to repeat (CAS expiry, leased outboxes, deduped reminders).
 * - errors:prune (30-day error_events retention) and integrity:check each run at most once per UTC day (state in WRITEPATH/cron_state.json).
 */
class CronRunner
{
    /** @var array<string, callable(float): mixed> */
    protected array $tasks;

    /** Per-tick batch caps (docs/HOSTING-LIMITS.md rule 3). A task whose integer result reaches its cap has more to do. */
    public const CAPS = [
        'orders:expire'         => 100,
        'orders:review-timeout' => 50,
        'push:work'             => 50,
        'alerts:sweep'          => 100,
        'search:reindex'        => 40,
        'prices:recompute'      => 200,
        'images:backfill'       => 10,
        'accounts:purge'        => 10,
        'mail:send'             => 20,
    ];

    public function __construct(?array $tasks = null)
    {
        $this->tasks = $tasks ?? [
            'orders:expire'    => static fn () => (new OrderService())->expireOverdueOrders(self::CAPS['orders:expire']),
            'orders:review-timeout' => static fn () => (new OrderService())->expireStaleReviews(),
            'push:work'        => static fn () => (new PushService())->processOutbox(50),
            'push:reminders'   => static fn () => trim((string) command('push:reminders')),
            'alerts:sweep'     => static fn () => (new AlertService())->sweep(self::CAPS['alerts:sweep']),
            'search:reindex'   => static fn () => (new ProductService())->reindexPending(self::CAPS['search:reindex']),
            'prices:recompute' => static function (float $deadline): int {
                $r = (new PriceRecomputeService())->recompute(self::CAPS['prices:recompute'], $deadline);

                return $r['more'] ? self::CAPS['prices:recompute'] : $r['updated'];
            },
            'images:backfill'  => static fn () => (new ImageBackfillService())->run(self::CAPS['images:backfill']),
            'snapshots:build'  => static fn (float $deadline) => count((new SnapshotService())->rebuildDue($deadline)),
            'cache:suggestions' => static fn () => CatalogService::purgeSuggestionCache(3600),
            'accounts:purge'   => static fn () => (new AccountPurgeService())->purgeDue(10),
            'mail:send'        => static fn () => (new MailService())->processOutbox(20),
            'cache:purge'      => static fn () => (new RetentionService())->purgeCache(),
            'retention:sweep'  => static fn () => (new RetentionService())->sweep(),
            'errors:prune'     => static fn (float $deadline) => (new ErrorEventService())->prune(ErrorEventService::PRUNE_CHUNK, $deadline),
            'integrity:check'  => static fn () => (new IntegrityService())->checkIntegrity()['total_violations'] ?? null,
        ];
    }

    /**
     * @return array{status: 'ok'|'busy', ran: array<string, mixed>, skipped: list<string>, seconds: float}
     */
    public function run(?float $budgetSeconds = null): array
    {
        $budget  = $budgetSeconds ?? HostingBudgetService::cronBudgetSeconds();
        $started = microtime(true);
        $deadline = $started + $budget;

        $lock = fopen(WRITEPATH . 'cron.lock', 'c');
        if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
            return ['status' => 'busy', 'ran' => [], 'skipped' => array_keys($this->tasks), 'seconds' => 0.0];
        }

        $state   = $this->readState();
        $ran     = [];
        $skipped = [];
        $resume  = [];
        $timings = [];

        // Work left over from the previous tick goes first.
        $order = array_keys($this->tasks);
        $first = array_values(array_intersect((array) ($state['resume'] ?? []), $order));
        $order = array_merge($first, array_diff($order, $first));

        try {
            foreach ($order as $name) {
                $task = $this->tasks[$name];
                if ($name === 'cache:purge' && ($state['cache_hour'] ?? '') === gmdate('Y-m-d H')) {
                    continue; // hourly task already done this hour
                }
                if ($name === 'retention:sweep' && ($state['retention_day'] ?? '') === gmdate('Y-m-d')) {
                    continue; // daily task already done today
                }
                if ($name === 'errors:prune' && ($state['errors_prune_day'] ?? '') === gmdate('Y-m-d')) {
                    continue; // daily task already done today
                }
                if ($name === 'integrity:check' && ($state['integrity_day'] ?? '') === gmdate('Y-m-d')) {
                    continue; // daily task already done today
                }
                if (microtime(true) >= $deadline) {
                    $skipped[] = $name;
                    $resume[]  = $name;
                    continue;
                }
                $t0 = microtime(true);
                try {
                    $ran[$name] = $task($deadline);
                    $cap  = self::CAPS[$name] ?? null;
                    $more = (is_array($ran[$name]) && !empty($ran[$name]['more']))
                        || ($cap !== null && is_int($ran[$name]) && $ran[$name] >= $cap);
                    if ($more) {
                        $resume[] = $name;
                    }
                    if ($name === 'cache:purge') {
                        $state['cache_hour'] = gmdate('Y-m-d H');
                    }
                    if ($name === 'retention:sweep') {
                        $state['retention_day'] = gmdate('Y-m-d');
                    }
                    if ($name === 'errors:prune') {
                        $state['errors_prune_day'] = gmdate('Y-m-d');
                    }
                    if ($name === 'integrity:check') {
                        $state['integrity_day'] = gmdate('Y-m-d');
                        if ((int) $ran[$name] > 0) {
                            log_message('critical', 'integrity:check found {n} violations', ['n' => $ran[$name]]);
                        }
                    }
                } catch (\Throwable $e) {
                    $ran[$name] = 'error';
                    log_message('error', 'cron task {task} failed: {msg}', ['task' => $name, 'msg' => $e->getMessage()]);
                }
                $timings[$name] = round(microtime(true) - $t0, 3);
            }
            $state['last_run']      = gmdate('c');
            $state['last_duration'] = round(microtime(true) - $started, 3);
            $state['last_budget']   = $budget;
            $state['last_skipped']  = $skipped;
            $state['resume']        = array_values(array_unique($resume));
            $state['task_seconds']  = $timings;
            if (isset($ran['accounts:purge']) && $ran['accounts:purge'] !== 'error') {
                $state['purge_last_ok'] = gmdate('c');
            }
            $this->writeState($state);
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }

        return ['status' => 'ok', 'ran' => $ran, 'skipped' => $skipped, 'seconds' => round(microtime(true) - $started, 3)];
    }

    /**
     * Constant-time check of a presented token against CRON_TOKEN. A missing or short
     * (< 32 chars) configured token disables the HTTP runner entirely.
     */
    public static function tokenIsValid(?string $presented): bool
    {
        $expected = (string) env('CRON_TOKEN', '');
        if (strlen($expected) < 32 || $presented === null || $presented === '') {
            return false;
        }

        return hash_equals($expected, $presented);
    }

    protected function readState(): array
    {
        $raw = @file_get_contents(WRITEPATH . 'cron_state.json');
        $data = $raw ? json_decode($raw, true) : null;

        return is_array($data) ? $data : [];
    }

    protected function writeState(array $state): void
    {
        @file_put_contents(WRITEPATH . 'cron_state.json', json_encode($state), LOCK_EX);
    }
}
