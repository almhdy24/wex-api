<?php

namespace App\Services;

use App\Exceptions\NotFoundException;
use App\Exceptions\ValidationFailedException;
use App\Libraries\PromotionRules;
use App\Models\CategoryModel;
use App\Models\ProductModel;
use App\Models\PromotionModel;
use App\Models\SettingModel;
use CodeIgniter\HTTP\Files\UploadedFile;

class PromotionService
{
    protected PromotionModel $model;

    public function __construct(?PromotionModel $model = null)
    {
        $this->model = $model ?? new PromotionModel();
    }

    private function now(): string
    {
        return gmdate('Y-m-d H:i:s');
    }

    private function present(array $p, bool $admin = false): array
    {
        $now = $this->now();
        $out = [
            'id'             => (int) $p['id'],
            'placement'      => $p['placement'],
            'title'          => $p['title'],
            'subtitle'       => $p['subtitle'],
            'badge_text'     => $p['badge_text'],
            'cta_label'      => $p['cta_label'],
            'action_type'    => $p['action_type'],
            'action_value'   => $p['action_value'],
            'layout'         => $p['layout'],
            'theme'          => PromotionRules::normalizeTheme($p['theme']),
            'image_url'      => !empty($p['image_path']) ? base_url($p['image_path']) : null,
            'image_alt'      => $p['image_alt'],
            'show_countdown' => (bool) $p['show_countdown'],
            'ends_at'        => !empty($p['ends_at']) ? gmdate('Y-m-d\TH:i:s\Z', strtotime($p['ends_at'])) : null,
            'status'         => PromotionRules::status($p, $now),
        ];
        if ($admin) {
            $out += [
                'platform'  => $p['platform'],
                'priority'  => (int) $p['priority'],
                'is_active' => (bool) $p['is_active'],
                'starts_at' => !empty($p['starts_at']) ? gmdate('Y-m-d\TH:i:s\Z', strtotime($p['starts_at'])) : null,
                'image_path' => $p['image_path'],
                'views'     => (int) $p['views'],
                'clicks'    => (int) $p['clicks'],
                'ctr'       => (int) $p['views'] > 0 ? round(100 * (int) $p['clicks'] / (int) $p['views'], 1) : 0,
                'visibility' => PromotionRules::visibility($p, $now),
                'created_at' => $p['created_at'],
                'updated_at' => $p['updated_at'],
            ];
        }

        return $out;
    }

    /** Public: active promotions for a placement/platform, best priority first, max 5. */
    public function listActive(?string $placement, ?string $platform): array
    {
        $b = $this->model->where('is_active', 1);
        if ($placement !== null && $placement !== '') {
            $b->whereIn('placement', PromotionRules::placementSpellings($placement));
        }
        $rows = $b->orderBy('priority', 'DESC')->orderBy('id', 'DESC')->findAll(50);
        $now  = $this->now();
        $out  = [];
        foreach ($rows as $p) {
            // same rule as the admin "visibility" note: schedule (UTC), image layout needs an image, platform
            if (PromotionRules::hiddenReason($p, $now, $platform) === null) {
                $out[] = $this->present($p);
            }
            if (count($out) >= PromotionRules::MAX_ACTIVE_PER_PLACEMENT) {
                break;
            }
        }

        return $out;
    }

    /** Monotonic counter (settings key promotions_version) that changes on every banner write; 0 when never written. */
    public static function version(): int
    {
        $row = (new SettingModel())->where('key', 'promotions_version')->first();

        return $row ? max(0, (int) $row->value) : 0;
    }

    /** Bumps the version (strictly increasing). Called after every create/update/delete/toggle/duplicate/image change. */
    public static function bumpVersion(): int
    {
        $next = self::version() + 1;
        $m    = new SettingModel();
        $now  = gmdate('Y-m-d H:i:s');
        if ($m->where('key', 'promotions_version')->first()) {
            $m->where('key', 'promotions_version')->set(['value' => (string) $next, 'updated_at' => $now])->update();
        } else {
            $m->insert(['key' => 'promotions_version', 'value' => (string) $next, 'updated_at' => $now]);
        }

        return $next;
    }

    public function recordEvent(int $id, string $type): void
    {
        if (!in_array($type, ['view', 'click'], true)) {
            throw new ValidationFailedException(['type' => 'نوع الحدث غير صالح']);
        }
        $col = $type === 'view' ? 'views' : 'clicks';
        $this->model->builder()->where('id', $id)->set($col, "$col + 1", false)->update();
    }

    public function listAdmin(): array
    {
        return array_map(fn ($p) => $this->present($p, true), $this->model->orderBy('placement')->orderBy('priority', 'DESC')->orderBy('id', 'DESC')->findAll());
    }

    public function get(int $id): array
    {
        $p = $this->model->find($id);
        if (!$p) {
            throw new NotFoundException('العرض غير موجود');
        }

        return $this->present($p, true);
    }

    private function ctx(?array $existing): array
    {
        return [
            'productExists'  => static function (string $v): bool {
                $m = new ProductModel();

                return ctype_digit($v) ? (bool) $m->find((int) $v) : (bool) $m->where('slug', $v)->first();
            },
            'categoryExists' => static function (string $v): bool {
                $m = new CategoryModel();

                return ctype_digit($v) ? (bool) $m->find((int) $v) : (bool) $m->where('slug', $v)->first();
            },
            'activeCount'    => function (string $placement, ?int $ignore): int {
                $b = (new PromotionModel())->whereIn('placement', PromotionRules::placementSpellings($placement))->where('is_active', 1);
                if ($ignore !== null) {
                    $b->where('id !=', $ignore);
                }

                return (int) $b->countAllResults();
            },
            'hasImage'       => static fn () => !empty($existing['image_path']),
        ];
    }

    private function clean(array $d): array
    {
        $str = static fn ($v) => ($v === null || trim((string) $v) === '') ? null : trim((string) $v);
        $dt  = static fn ($v) => ($v === null || $v === '') ? null : gmdate('Y-m-d H:i:s', strtotime((string) $v));

        return [
            'placement'      => PromotionRules::normalizePlacement((string) ($d['placement'] ?? '')),
            'title'          => trim((string) ($d['title'] ?? '')),
            'subtitle'       => $str($d['subtitle'] ?? null),
            'badge_text'     => $str($d['badge_text'] ?? null),
            'cta_label'      => $str($d['cta_label'] ?? null),
            'action_type'    => (string) ($d['action_type'] ?? 'none'),
            'action_value'   => $str($d['action_value'] ?? null),
            'layout'         => (string) ($d['layout'] ?? 'text'),
            'theme'          => PromotionRules::normalizeTheme($d['theme'] ?? null),
            'image_alt'      => $str($d['image_alt'] ?? null),
            'show_countdown' => !empty($d['show_countdown']) ? 1 : 0,
            'platform'       => (string) ($d['platform'] ?? 'all'),
            'priority'       => (int) ($d['priority'] ?? 0),
            'is_active'      => array_key_exists('is_active', $d) ? (int) filter_var($d['is_active'], FILTER_VALIDATE_BOOLEAN) : 1,
            'starts_at'      => $dt($d['starts_at'] ?? null),
            'ends_at'        => $dt($d['ends_at'] ?? null),
        ];
    }

    public function create(array $d): array
    {
        $asset = !empty($d['media_id']) ? (new MediaService())->requireLive($d['media_id']) : null;
        $errors = PromotionRules::validate($d + ['layout' => 'text'], ['hasImage' => fn () => $asset !== null || ($d['layout'] ?? 'text') === 'text'] + $this->ctx(null));
        // A new promo has no image yet: image layouts are created as 'text' until an image is uploaded or picked.
        if ($asset === null && in_array($d['layout'] ?? 'text', ['image', 'split'], true)) {
            $errors['image'] = 'ارفع الصورة بعد الحفظ ثم غيّر الشكل';
        }
        if ($errors) {
            throw new ValidationFailedException($errors);
        }
        $now = $this->now();
        $row = $this->clean($d) + ['created_at' => $now, 'updated_at' => $now, 'views' => 0, 'clicks' => 0];
        if ($asset !== null) {
            $row['image_path'] = $asset['original_path'];
            $row['media_id']   = (int) $asset['id'];
        }
        $id  = $this->model->insert($row);
        self::bumpVersion();

        return $this->get((int) $id);
    }

    public function update(int $id, array $d): array
    {
        $cur = $this->model->find($id);
        if (!$cur) {
            throw new NotFoundException('العرض غير موجود');
        }
        $asset = !empty($d['media_id']) ? (new MediaService())->requireLive($d['media_id']) : null;
        $merged = array_merge($cur, $d);
        if ($asset !== null) {
            $merged['image_path'] = $asset['original_path'];
        }
        $errors = PromotionRules::validate($merged, $this->ctx($cur), $id);
        if ($errors) {
            throw new ValidationFailedException($errors);
        }
        $row = $this->clean($merged);
        $row['updated_at'] = $this->now();
        if ($asset !== null) {
            $row['image_path'] = $asset['original_path'];
            $row['media_id']   = (int) $asset['id'];
        } elseif (array_key_exists('media_id', $d) && empty($d['media_id'])) {
            $row['media_id'] = null; // detached from the library (the stored image_path stays until replaced)
        }
        $this->model->update($id, $row);
        self::bumpVersion();

        return $this->get($id);
    }

    public function toggle(int $id): array
    {
        $cur = $this->model->find($id);
        if (!$cur) {
            throw new NotFoundException('العرض غير موجود');
        }

        return $this->update($id, ['is_active' => empty($cur['is_active']) ? 1 : 0]);
    }

    public function duplicate(int $id): array
    {
        $cur = $this->model->find($id);
        if (!$cur) {
            throw new NotFoundException('العرض غير موجود');
        }
        $now = $this->now();
        unset($cur['id']);
        $cur['title']      = mb_substr(PromotionRules::COPY_PREFIX . ' ' . $cur['title'], 0, \App\Libraries\PromotionRules::MAX_TITLE);
        $cur['is_active']  = 0;
        $cur['views']      = 0;
        $cur['clicks']     = 0;
        $cur['created_at'] = $now;
        $cur['updated_at'] = $now;

        $newId = (int) $this->model->insert($cur);
        self::bumpVersion();

        return $this->get($newId);
    }

    public function delete(int $id): void
    {
        if (!$this->model->find($id)) {
            throw new NotFoundException('العرض غير موجود');
        }
        $this->model->delete($id);
        self::bumpVersion();
    }

    /** Stores the banner image (jpg/png/webp, <= 600KB, GD re-encode) and returns the updated promo. */
    public function setImage(int $id, UploadedFile $file): array
    {
        if (!$this->model->find($id)) {
            throw new NotFoundException('العرض غير موجود');
        }
        if ($file->getSize() > PromotionRules::MAX_IMAGE_BYTES) {
            throw new ValidationFailedException(['image' => 'حجم الصورة يجب ألا يزيد عن 600 كيلوبايت']);
        }
        HostingBudgetService::assertCanStore();
        $stored = (new ImageService())->storePromoImage($file);
        $this->model->update($id, ['image_path' => $stored, 'media_id' => null, 'updated_at' => $this->now()]);
        self::bumpVersion();

        return $this->get($id);
    }
}
