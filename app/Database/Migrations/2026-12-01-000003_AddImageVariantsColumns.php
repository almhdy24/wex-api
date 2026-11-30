<?php

declare(strict_types=1);

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Additive, idempotent: product_images.variants (JSON {"w480":...,"w960":...,"w1600":...,"card_webp":...}),
 * focal_x / focal_y (0..1, NULL = centre). Existing rows stay NULL; `php spark images:variants` backfills.
 * Existing path / thumb_path / card_path values and URLs are untouched.
 * down() drops only the columns added here.
 */
class AddImageVariantsColumns extends Migration
{
    private const COLUMNS = [
        'variants' => ['type' => 'TEXT', 'null' => true],
        'focal_x'  => ['type' => 'DOUBLE', 'null' => true],
        'focal_y'  => ['type' => 'DOUBLE', 'null' => true],
    ];

    public function up()
    {
        if (!$this->db->tableExists('product_images')) {
            return;
        }
        $add = [];
        foreach (self::COLUMNS as $name => $def) {
            if (!$this->db->fieldExists($name, 'product_images')) {
                $add[$name] = $def;
            }
        }
        if ($add !== []) {
            $this->forge->addColumn('product_images', $add);
        }
    }

    public function down()
    {
        if (!$this->db->tableExists('product_images')) {
            return;
        }
        foreach (array_keys(self::COLUMNS) as $name) {
            if ($this->db->fieldExists($name, 'product_images')) {
                $this->forge->dropColumn('product_images', $name);
            }
        }
    }
}
