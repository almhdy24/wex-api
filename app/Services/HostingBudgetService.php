<?php

declare(strict_types=1);

namespace App\Services;

use App\Exceptions\DiskBudgetExceededException;
use App\Validation\Store\HostingSettingsRequest;

/**
 * Hosting budget (docs/HOSTING-LIMITS.md): managed disk usage with a cached directory walk (refreshed at most
 * hourly), email usage, last cron tick and queue depth. Uploads are refused at 90% of disk_budget_mb; 80% warns.
 * Cost: one directory walk per hour (bounded to MAX_FILES entries), everything else reads small counters.
 */
class HostingBudgetService
{
    public const WARN_PERCENT   = 80;
    public const BLOCK_PERCENT  = 90;
    public const CACHE_SECONDS  = 3600;
    public const MAX_FILES      = 100000;

    /** @var callable():int|null */
    private $clock;

    public function __construct(private ?SettingService $settings = null, ?callable $clock = null, private ?string $cacheFile = null)
    {
        $this->settings ??= new SettingService();
        $this->clock      = $clock;
        $this->cacheFile  ??= WRITEPATH . 'cache/hosting_disk.json';
    }

    private function now(): int
    {
        return $this->clock ? ($this->clock)() : time();
    }

    public static function diskBudgetMb(?SettingService $s = null): int
    {
        $v = (int) (($s ?? new SettingService())->get('disk_budget_mb') ?: 0);

        return $v > 0 ? $v : HostingSettingsRequest::DEFAULTS['disk_budget_mb'];
    }

    public static function cronBudgetSeconds(?SettingService $s = null): float
    {
        $v = (int) (($s ?? new SettingService())->get('cron_time_budget_seconds') ?: 0);
        if ($v <= 0) {
            $v = (int) env('CRON_TIME_BUDGET_SECONDS', HostingSettingsRequest::DEFAULTS['cron_time_budget_seconds']);
        }

        return (float) max(1, $v);
    }

    /** Throws the 422 "storage is full" error when uploads must be refused. */
    public static function assertCanStore(?self $svc = null): void
    {
        $svc ??= new self();
        if ($svc->disk()['percent'] >= self::BLOCK_PERCENT) {
            throw new DiskBudgetExceededException();
        }
    }

    /** Adds freshly written bytes to the cached figure so a burst of uploads cannot overshoot between walks. */
    public static function noteWritten(int $bytes): void
    {
        $svc = new self();
        $c   = $svc->readCache();
        if ($c !== null) {
            $c['uploads_bytes'] += max(0, $bytes);
            $svc->writeCache($c);
        }
    }

    /** @return array{used_mb:float,budget_mb:int,percent:float,state:string,uploads_mb:float,writable_mb:float,measured_at:string} */
    public function disk(bool $forceWalk = false): array
    {
        $c = $this->readCache();
        if ($forceWalk || $c === null || $c['at'] < $this->now() - self::CACHE_SECONDS) {
            $c = ['at' => $this->now(), 'uploads_bytes' => self::dirBytes(FCPATH . 'uploads'), 'writable_bytes' => self::dirBytes(rtrim(WRITEPATH, '/'))];
            $this->writeCache($c);
        }
        $budget  = self::diskBudgetMb($this->settings);
        $usedMb  = ($c['uploads_bytes'] + $c['writable_bytes']) / 1048576;
        $percent = round(100 * $usedMb / $budget, 1);

        return [
            'used_mb'     => round($usedMb, 1),
            'budget_mb'   => $budget,
            'percent'     => $percent,
            'state'       => $percent >= self::BLOCK_PERCENT ? 'blocked' : ($percent >= self::WARN_PERCENT ? 'warning' : 'ok'),
            'uploads_mb'  => round($c['uploads_bytes'] / 1048576, 1),
            'writable_mb' => round($c['writable_bytes'] / 1048576, 1),
            'measured_at' => gmdate('Y-m-d\TH:i:s\Z', $c['at']),
        ];
    }

    /** @return array<string,mixed> */
    public function status(): array
    {
        $db    = \Config\Database::connect();
        $raw   = @file_get_contents(WRITEPATH . 'cron_state.json');
        $state = $raw ? (json_decode($raw, true) ?: []) : [];
        $last  = isset($state['last_run']) ? strtotime((string) $state['last_run']) : false;
        $count = static fn (string $t, string $col, string $v): int => $db->tableExists($t) ? $db->table($t)->where($col, $v)->countAllResults() : 0;

        return [
            'disk'  => $this->disk(),
            'email' => (new EmailAdminService())->status(),
            'cron'  => [
                'last_tick_at'     => $last ? gmdate('Y-m-d\TH:i:s\Z', $last) : null,
                'stale'            => $last === false || $last < $this->now() - 3600,
                'last_duration_s'  => $state['last_duration'] ?? null,
                'budget_s'         => self::cronBudgetSeconds($this->settings),
                'resume'           => $state['resume'] ?? [],
                'skipped'          => $state['last_skipped'] ?? [],
                'task_seconds'     => $state['task_seconds'] ?? [],
            ],
            'slow_requests' => SlowRequestStats::read(),
            'queues' => [
                'email_pending'  => $count('email_outbox', 'status', 'pending'),
                'push_pending'   => $count('push_outbox', 'status', 'pending'),
                'reindex_pending' => $db->tableExists('products') ? $db->table('products')->where('search_text IS NULL', null, false)->countAllResults() : 0,
                'images_pending' => $db->tableExists('product_images') ? $db->table('product_images')->where('variants IS NULL', null, false)->where('media_id IS NULL', null, false)->countAllResults() : 0,
            ],
            'media' => (new \App\Models\MediaAssetModel())->totals() + ['trash' => (new \App\Models\MediaAssetModel())->trashTotals()],
        ];
    }

    /** Bytes of all regular files below $dir (skips $skip prefixes, bounded walk). */
    public static function dirBytes(string $dir, array $skip = []): int
    {
        if (!is_dir($dir)) {
            return 0;
        }
        $total = 0;
        $n     = 0;
        try {
            $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS));
            foreach ($it as $f) {
                if (++$n > self::MAX_FILES) {
                    break;
                }
                $path = $f->getPathname();
                foreach ($skip as $s) {
                    if (str_starts_with($path, rtrim($s, '/') . '/')) {
                        continue 2;
                    }
                }
                if ($f->isFile()) {
                    $total += (int) $f->getSize();
                }
            }
        } catch (\Throwable) {
        }

        return $total;
    }

    private function readCache(): ?array
    {
        $raw = @file_get_contents($this->cacheFile);
        $d   = $raw ? json_decode($raw, true) : null;

        return is_array($d) && isset($d['at'], $d['uploads_bytes'], $d['writable_bytes']) ? $d : null;
    }

    private function writeCache(array $c): void
    {
        @file_put_contents($this->cacheFile, json_encode($c), LOCK_EX);
    }
}
