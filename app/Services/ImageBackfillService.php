<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\ProductImageModel;

/**
 * Cron-sized version of `images:variants`: builds WebP variants for at most $limit product images per tick
 * (docs/HOSTING-LIMITS.md rule 3). Rows whose file is missing or undecodable are marked with an empty map
 * so they are not retried every tick.
 */
class ImageBackfillService
{
    /** @return int images processed this tick (the caller treats $limit as "more to do") */
    public function run(int $limit = 10): int
    {
        $model = new ProductImageModel();
        $svc   = new ImageService();
        $rows  = $model->where('variants IS NULL', null, false)->where('media_id IS NULL', null, false)->orderBy('id', 'ASC')->findAll(max(1, $limit));
        foreach ($rows as $img) {
            $src = FCPATH . ltrim((string) $img->path, '/');
            $v   = is_file($src)
                ? $svc->makeVariants($src, dirname($src), pathinfo($src, PATHINFO_FILENAME), $img->focal_x !== null ? (float) $img->focal_x : null, $img->focal_y !== null ? (float) $img->focal_y : null)
                : [];
            $model->update((int) $img->id, ['variants' => $v === [] ? '[]' : json_encode($v)]);
        }

        return count($rows);
    }
}
