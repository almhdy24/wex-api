<?php

declare(strict_types=1);

namespace App\Commands;

use App\Models\ProductImageModel;
use App\Services\ImageService;
use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;

/**
 * php spark images:variants — builds the WebP 480/960/1600 variants and WebP card for images that have none.
 * Idempotent, chunked, never touches the original files or URLs; --force rebuilds all.
 */
class ImagesVariants extends BaseCommand
{
    protected $group       = 'Wex';
    protected $name        = 'images:variants';
    protected $description = 'Backfill WebP width variants and the 640x480 WebP card crop for existing product images.';
    protected $options     = ['--force' => 'rebuild images that already have variants'];

    public function run(array $params)
    {
        // one run at a time (cron overlap / double invocation); the lock is released when the process exits
        $lock = fopen(WRITEPATH . 'cache/images-variants.lock', 'c');
        if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
            CLI::write('another run is in progress, skipping');
            return;
        }
        $force = array_key_exists('force', $params) || CLI::getOption('force') !== null;
        $model = new ProductImageModel();
        $svc   = new ImageService();
        $done = $skipped = 0;
        $last = 0;
        while (true) {
            $b = $model->where('id >', $last)->orderBy('id', 'ASC');
            if (!$force) {
                $b->where('variants IS NULL', null, false);
            }
            $rows = $b->findAll(100);
            if ($rows === []) {
                break;
            }
            foreach ($rows as $img) {
                $last = (int) $img->id;
                $src = FCPATH . ltrim((string) $img->path, '/');
                if (!is_file($src)) {
                    $skipped++;
                    continue;
                }
                $v = $svc->makeVariants($src, dirname($src), pathinfo($src, PATHINFO_FILENAME), $img->focal_x !== null ? (float) $img->focal_x : null, $img->focal_y !== null ? (float) $img->focal_y : null);
                if ($v === []) {
                    $skipped++;
                    continue;
                }
                $model->update($last, ['variants' => json_encode($v)]);
                $done++;
            }
        }
        CLI::write("variants created: {$done}, skipped: {$skipped}");
    }
}
