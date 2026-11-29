<?php

declare(strict_types=1);

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Additive hardening of the spec engine.
 *  - spec_fields.type_scope = COALESCE(product_type_id, 0) with UNIQUE(category_id, type_scope, key):
 *    a UNIQUE over a NULL product_type_id would not constrain anything, so the scope is materialised.
 *  - UNIQUE(sku) on products (NULLs allowed). SKUs of soft-deleted products stay reserved on purpose.
 * No foreign keys: the project targets SQLite and shared MySQL hosting where FKs are not reliably
 * enforced; referential cleanup is done in SpecCatalogService inside transactions.
 * Pre-flight: '' sku is normalised to NULL; any remaining duplicate aborts with a RuntimeException listing them
 * BEFORE anything is changed (no half-applied state). Run migrations before deploying code that writes type_scope.
 * down() drops the two unique indexes and the column.
 */
class AddSpecFieldScopeUnique extends Migration
{
    public function up()
    {
        $this->db->resetDataCache(); // earlier migrations of the same run changed the schema (stale field/index cache)
        $hasFields   = $this->db->tableExists('spec_fields');
        $hasSku      = $this->db->tableExists('products') && $this->db->fieldExists('sku', 'products');
        $skuIndexed  = $hasSku && array_key_exists('products_sku_unique', $this->db->getIndexData('products'));
        $scopeIndexed = $hasFields && array_key_exists('spec_fields_scope_key_unique', $this->db->getIndexData('spec_fields'));

        // 1) Pre-flight: refuse (before changing anything) when existing data would break a unique index.
        $problems = [];
        if ($hasSku && !$skuIndexed) {
            $this->db->table('products')->set('sku', null)->where('sku', '')->update(); // '' is "no sku"
            $dupes = $this->db->table('products')->select('sku, COUNT(*) AS n', false)->where('sku IS NOT NULL', null, false)
                ->groupBy('sku')->having('COUNT(*) >', 1)->limit(20)->get()->getResultArray();
            foreach ($dupes as $d) {
                $problems[] = 'products.sku "' . $d['sku'] . '" used ' . $d['n'] . ' times';
            }
        }
        if ($hasFields && !$scopeIndexed) {
            $dupes = $this->db->table('spec_fields')
                ->select('category_id, COALESCE(product_type_id, 0) AS scope, ' . $this->db->escapeIdentifiers('key') . ' AS fkey, COUNT(*) AS n', false)
                ->groupBy('category_id, COALESCE(product_type_id, 0), ' . $this->db->escapeIdentifiers('key'), false)
                ->having('COUNT(*) >', 1)->limit(20)->get()->getResultArray();
            foreach ($dupes as $d) {
                $problems[] = "spec_fields category {$d['category_id']} type {$d['scope']} key \"{$d['fkey']}\" x{$d['n']}";
            }
        }
        if ($problems !== []) {
            throw new \RuntimeException('Cannot add unique indexes, resolve these duplicates first: ' . implode('; ', $problems));
        }

        // 2) Apply.
        if ($hasFields) {
            if (!$this->db->fieldExists('type_scope', 'spec_fields')) {
                $this->forge->addColumn('spec_fields', ['type_scope' => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true, 'default' => 0]]);
            }
            $this->db->table('spec_fields')->set('type_scope', 'COALESCE(product_type_id, 0)', false)->update();
            if (!$scopeIndexed) {
                $this->db->query('CREATE UNIQUE INDEX spec_fields_scope_key_unique ON ' . $this->db->prefixTable('spec_fields') . ' (category_id, type_scope, ' . $this->db->escapeIdentifiers('key') . ')');
            }
        }
        if ($hasSku && !$skuIndexed) {
            $this->db->query('CREATE UNIQUE INDEX products_sku_unique ON ' . $this->db->prefixTable('products') . ' (sku)');
        }
    }

    public function down()
    {
        foreach ([['products', 'products_sku_unique'], ['spec_fields', 'spec_fields_scope_key_unique']] as [$table, $idx]) {
            if (!$this->db->tableExists($table) || !array_key_exists($idx, $this->db->getIndexData($table))) {
                continue;
            }
            $this->db->DBDriver === 'SQLite3'
                ? $this->db->query('DROP INDEX IF EXISTS ' . $idx)
                : $this->db->query('DROP INDEX ' . $idx . ' ON ' . $this->db->prefixTable($table));
        }
        if ($this->db->tableExists('spec_fields') && $this->db->fieldExists('type_scope', 'spec_fields')) {
            $this->forge->dropColumn('spec_fields', 'type_scope');
        }
    }
}
