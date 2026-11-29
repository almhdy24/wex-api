<?php

declare(strict_types=1);

namespace App\Database\Seeds;

use App\Services\SpecSchemaService;
use App\Libraries\SpecSeedData;
use CodeIgniter\Database\Seeder;

/**
 * Imports the legacy SpecSchema definitions (as a superset, see SpecSeedData) into
 * product_types / spec_fields / spec_options. Idempotent and non-destructive: rows that already
 * exist (matched by category + type + key) are never modified, and options are only seeded for
 * fields created by this run, so admin edits survive a re-run.
 */
class SpecEngineSeeder extends Seeder
{
    public function run()
    {
        if (!$this->db->tableExists('spec_fields')) {
            return;
        }
        $now = gmdate('Y-m-d H:i:s');

        foreach (SpecSeedData::all() as $slug => $def) {
            $cat = $this->db->table('categories')->where('slug', $slug)->get()->getRowArray();
            if (!$cat) {
                continue; // categories are owned by CategoriesSeeder / the admin
            }
            $catId = (int) $cat['id'];

            $this->db->transStart();
            $this->seedFields($catId, null, $def['fields'], $now);

            $sort = 0;
            foreach ($def['types'] as $key => $t) {
                $sort += 10;
                $row = $this->db->table('product_types')->where(['category_id' => $catId, 'key' => $key])->get()->getRowArray();
                if (!$row) {
                    $this->db->table('product_types')->insert([
                        'category_id' => $catId, 'key' => $key, 'label_ar' => $t['label'], 'icon' => $t['icon'],
                        'sort' => $sort, 'is_active' => 1, 'created_at' => $now, 'updated_at' => $now,
                    ]);
                    $typeId = (int) $this->db->insertID();
                } else {
                    $typeId = (int) $row['id'];
                }
                $this->seedFields($catId, $typeId, $t['fields'], $now);
            }
            $this->db->transComplete();
        }
        SpecSchemaService::flush();
    }

    private function seedFields(int $catId, ?int $typeId, array $fields, string $now): void
    {
        $sort = 0;
        foreach ($fields as $f) {
            $sort += 10;
            $q = $this->db->table('spec_fields')->where(['category_id' => $catId, 'key' => $f['key']]);
            $typeId === null ? $q->where('product_type_id', null) : $q->where('product_type_id', $typeId);
            if ($q->get()->getRowArray()) {
                continue;
            }
            $this->db->table('spec_fields')->insert([
                'category_id'     => $catId,
                'product_type_id' => $typeId,
                'type_scope'      => $typeId ?? 0,
                'key'             => $f['key'],
                'label_ar'        => $f['label'],
                'type'            => $f['type'],
                'unit'            => $f['unit'] ?? null,
                'group_key'       => $f['group'] ?? 'extra',
                'required'        => (int) ($f['required'] ?? 0),
                'filterable'      => (int) ($f['filter'] ?? 0),
                'searchable'      => (int) ($f['search'] ?? 0),
                'show_on_card'    => (int) ($f['card'] ?? 0),
                'sort'            => $sort,
                'help_ar'         => $f['help'] ?? null,
                'allow_other'     => (int) ($f['other'] ?? 0),
                'is_active'       => 1,
                'is_private'      => (int) ($f['private'] ?? 0),
                'min_value'       => $f['min'] ?? null,
                'max_value'       => $f['max'] ?? null,
                'max_length'      => $f['len'] ?? null,
                'visible_when'    => isset($f['when']) ? json_encode($f['when'], JSON_UNESCAPED_UNICODE) : null,
                'created_at'      => $now,
                'updated_at'      => $now,
            ]);
            $fieldId = (int) $this->db->insertID();
            $osort = 0;
            foreach ($f['o'] ?? [] as $value => $label) {
                $osort += 10;
                $this->db->table('spec_options')->insert([
                    'field_id' => $fieldId, 'value' => (string) $value, 'label_ar' => (string) $label,
                    'sort' => $osort, 'is_active' => 1, 'is_custom' => 0, 'created_at' => $now, 'updated_at' => $now,
                ]);
            }
        }
    }
}
