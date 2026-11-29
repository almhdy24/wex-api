<?php

namespace App\Commands;

use App\Models\ProductImageModel;
use App\Services\ImageService;
use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;

/** php spark images:cards — creates the 4:3 card crop for product images that have none (idempotent). */
class ImagesCards extends BaseCommand
{
    protected $group       = 'Wex';
    protected $name        = 'images:cards';
    protected $description = 'Backfill the 640x480 card crop (card_path) for existing product images.';

    public function run(array $params)
    {
        $model = new ProductImageModel();
        $svc   = new ImageService();
        $done  = $skipped = 0;
        foreach ($model->where('card_path IS NULL', null, false)->findAll(2000) as $img) {
            $src = FCPATH . ltrim((string) $img->path, '/');
            if (!is_file($src)) {
                $skipped++;
                continue;
            }
            $rel  = 'uploads/products/' . pathinfo($src, PATHINFO_FILENAME) . '_card.jpg';
            if ($svc->makeCard($src, FCPATH . $rel)) {
                $model->update($img->id, ['card_path' => $rel]);
                $done++;
            } else {
                $skipped++;
            }
        }
        CLI::write("cards created: {$done}, skipped: {$skipped}");
    }
}
