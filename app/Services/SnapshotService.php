<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\BrandModel;
use App\Models\CategoryModel;
use App\Presenters\PublicProductPresenter;
use App\Validation\Catalog\ProductListRequest;

/**
 * Static JSON snapshots of the public storefront reads, written under the web root `snapshots/` and served by
 * Apache with no PHP and no database. The app and the web read them when the API is down (HelioHost restarts).
 *
 * Each file is exactly what the matching public endpoint returns for a default request (same envelope the
 * clients already parse) plus a top-level `snapshot: {generated_at, version}` OUTSIDE data. Nothing private,
 * per-user or reference-currency is ever written: the payloads are the public presenters' output.
 *
 *   home.json          GET /home-sections  (+ top-level hero_slides = GET /hero-slides, promotions = GET /promotions)
 *   categories.json    GET /categories
 *   brands.json        GET /brands
 *   products-top.json  GET /products?limit=12
 *   shop.json          GET /shop
 *
 * Cost control: the cron task rebuilds only when a file is missing, older than 5 minutes, or the dirty marker
 * (touched by model saves, settings, reindex, price recompute) is set and the files are at least 60 s old.
 * Writes are atomic (temp file in the same directory, then rename); an over-size or failed build keeps the
 * previous good file.
 */
class SnapshotService
{
    public const VERSION     = 1;
    public const MAX_BYTES   = 200 * 1024;
    public const MAX_AGE     = 300;
    public const DIRTY_FLOOR = 60;
    public const TOP_LIMIT   = 12;

    /** @var list<string> */
    public const NAMES = ['home', 'categories', 'brands', 'products-top', 'shop'];

    /** @var callable():int|null */
    private $clock;

    private string $dir;

    public function __construct(?string $dir = null, ?callable $clock = null)
    {
        $this->dir   = rtrim($dir ?? self::defaultDir(), '/\\');
        $this->clock = $clock;
    }

    /** Web-root snapshots folder: SNAPSHOT_DIR, the HelioHost web root (also from the CLI in the core), or public/snapshots. */
    public static function defaultDir(): string
    {
        $env = (string) env('SNAPSHOT_DIR', '');
        if ($env !== '') {
            return $env;
        }
        if (is_file(FCPATH . 'index.html') || is_file(FCPATH . 'api/index.php')) {
            return FCPATH . 'snapshots';
        }
        if (is_file(ROOTPATH . '../api/index.php')) {
            return ROOTPATH . '../snapshots';
        }

        return FCPATH . 'snapshots';
    }

    public function dir(): string
    {
        return $this->dir;
    }

    private function now(): int
    {
        return $this->clock ? ($this->clock)() : time();
    }

    // ---- dirty marker -------------------------------------------------------------------------------------

    public static function markDirty(): void
    {
        @touch(WRITEPATH . 'snapshots.dirty');
    }

    public static function isDirty(): bool
    {
        return is_file(WRITEPATH . 'snapshots.dirty');
    }

    public static function clearDirty(): void
    {
        @unlink(WRITEPATH . 'snapshots.dirty');
    }

    // ---- cron entry ---------------------------------------------------------------------------------------

    /**
     * Rebuilds everything when due. Returns name => bytes for what was written (empty = nothing to do).
     *
     * @return array<string,int>
     */
    public function rebuildDue(?float $deadline = null): array
    {
        $now    = $this->now();
        $oldest = $now;
        $all    = true;
        foreach (self::NAMES as $n) {
            $m = @filemtime($this->path($n));
            if ($m === false) {
                $all = false;
                break;
            }
            $oldest = min($oldest, $m);
        }
        $age = $now - $oldest;
        $due = !$all || $age > self::MAX_AGE || (self::isDirty() && $age >= self::DIRTY_FLOOR);
        if (!$due) {
            return [];
        }

        // Clear first: a change that lands while we build re-marks it and is picked up by the next tick.
        self::clearDirty();

        return $this->buildAll($deadline);
    }

    /** @return array<string,int> */
    public function buildAll(?float $deadline = null): array
    {
        $out = [];
        foreach (self::NAMES as $n) {
            if ($deadline !== null && microtime(true) >= $deadline) {
                self::markDirty(); // unfinished: the next tick continues
                break;
            }
            if ($this->build($n)) {
                $out[$n] = (int) @filesize($this->path($n));
            }
        }

        return $out;
    }

    // ---- build --------------------------------------------------------------------------------------------

    public function path(string $name): string
    {
        return $this->dir . '/' . $name . '.json';
    }

    /** Builds one snapshot atomically. False (previous file untouched) on any failure or when over the size cap. */
    public function build(string $name): bool
    {
        if (!in_array($name, self::NAMES, true)) {
            return false;
        }
        try {
            $payload = $this->payload($name);
            $payload['snapshot'] = ['generated_at' => gmdate('c', $this->now()), 'version' => self::VERSION];
            $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        } catch (\Throwable $e) {
            log_message('error', 'snapshot {n} failed: {m}', ['n' => $name, 'm' => $e->getMessage()]);

            return false;
        }
        if (strlen($json) > self::MAX_BYTES) {
            log_message('error', 'snapshot {n} is {b} bytes, over the cap; kept the previous file', ['n' => $name, 'b' => strlen($json)]);

            return false;
        }
        if (!is_dir($this->dir) && !@mkdir($this->dir, 0755, true) && !is_dir($this->dir)) {
            return false;
        }
        $tmp = $this->dir . '/' . $name . '.json.tmp' . bin2hex(random_bytes(4));
        if (@file_put_contents($tmp, $json) === false) {
            @unlink($tmp);

            return false;
        }
        @chmod($tmp, 0644);
        @touch($tmp, $this->now());
        if (!@rename($tmp, $this->path($name))) {
            @unlink($tmp);

            return false;
        }

        return true;
    }

    /** @return array{success:bool,message:string,data:mixed,errors:mixed,meta:mixed,...} the endpoint envelope */
    protected function payload(string $name): array
    {
        return match ($name) {
            'categories'   => $this->envelope((new CategoryModel())->publicPayload(), 'فئات المنتجات'),
            'brands'       => $this->envelope((new BrandModel())->publicPayload(), 'الماركات المتوفرة'),
            'shop'         => $this->envelope((new PublicShopService())->data(), 'معلومات المتجر'),
            'products-top' => $this->productsTop(),
            'home'         => $this->home(),
        };
    }

    private function envelope(mixed $data, string $message, ?array $meta = null): array
    {
        return \App\Libraries\ApiResponse::format(true, $message, $data, null, $meta);
    }

    private function productsTop(): array
    {
        $req  = ProductListRequest::validated(['limit' => (string) self::TOP_LIMIT]);
        $r    = (new ProductService())->listPublicProductsCursor($req, $req['cursor'], $req['limit'] ?? self::TOP_LIMIT);
        $meta = ['limit' => $req['limit'] ?? self::TOP_LIMIT, 'next_cursor' => $r['next_cursor'], 'has_more' => $r['has_more']];
        if ($r['total'] !== null) {
            $meta['total'] = $r['total'];
        }

        return $this->envelope(PublicProductPresenter::presentCollection($r['items']), lang('Catalog.msg_products'), $meta);
    }

    private function home(): array
    {
        $content = new ContentService();
        $env     = $this->envelope($content->publicHomeSections(), '');
        $env['hero_slides'] = $content->publicHeroSlides();
        $env['promotions']  = (new PromotionService())->listActive(null, null);

        return $env;
    }
}
