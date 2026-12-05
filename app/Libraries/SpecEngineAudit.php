<?php

declare(strict_types=1);

namespace App\Libraries;

use App\Services\SpecSchemaService;
use CodeIgniter\Database\BaseConnection;

/** Read-only picture of the spec engine for `php spark specs:audit`. Never writes to the database or the cache. */
final class SpecEngineAudit
{
    /** @return array<string,mixed> */
    public static function report(BaseConnection $db): array
    {
        $r = ['tables' => [], 'categories' => [], 'shape' => [], 'seed' => null, 'products' => null];
        foreach (SpecEngineSeeding::TABLES as $t) {
            $r['tables'][$t] = $db->tableExists($t) ? $db->table($t)->countAllResults() : null;
        }
        $ready = SpecEngineSeeding::tablesExist($db);

        $cats = $db->tableExists('categories') ? $db->table('categories')->select('id,slug')->orderBy('id')->get()->getResultArray() : [];
        $fieldsByCat = [];
        $optionsByField = [];
        $fieldMeta = [];
        if ($ready) {
            foreach ($db->table('spec_fields')->get()->getResultArray() as $f) {
                $fieldsByCat[(int) $f['category_id']][] = $f;
                $fieldMeta[(int) $f['id']] = $f;
            }
            foreach ($db->table('spec_options')->select('field_id,value')->get()->getResultArray() as $o) {
                $optionsByField[(int) $o['field_id']][] = (string) $o['value'];
            }
        }
        foreach ($cats as $c) {
            $fs = $fieldsByCat[(int) $c['id']] ?? [];
            $opt = 0;
            $empty = [];
            foreach ($fs as $f) {
                $n = count($optionsByField[(int) $f['id']] ?? []);
                $opt += $n;
                if (in_array($f['type'], ['select', 'multiselect'], true) && $n === 0) {
                    $empty[] = $f['key'];
                }
            }
            $types = $ready ? $db->table('product_types')->where('category_id', (int) $c['id'])->countAllResults() : 0;
            $r['categories'][$c['slug']] = ['id' => (int) $c['id'], 'fields' => count($fs), 'options' => $opt, 'types' => $types, 'choice_without_options' => $empty];
        }
        foreach (SpecSchemaService::TYPE_CATEGORY as $legacy => $slug) {
            $has = isset($r['categories'][$slug]);
            $r['shape'][$legacy] = ['category' => $slug, 'category_exists' => $has, 'shape' => $has && ($r['categories'][$slug]['fields'] ?? 0) > 0 ? 'engine' : 'legacy'];
        }
        $plan = SpecEngineSeeding::plan($db);
        $r['seed'] = ['tables_ok' => $plan['tables_ok'], 'would_add' => $plan['totals'], 'missing_categories' => $plan['skipped']];
        $r['products'] = self::products($db, $ready, $fieldMeta, $optionsByField);
        return $r;
    }

    private static function products(BaseConnection $db, bool $ready, array $fieldMeta, array $optionsByField): ?array
    {
        if (!$db->tableExists('products') || !$db->fieldExists('spec_data', 'products')) {
            return null;
        }
        $out = ['total' => 0, 'structured' => 0, 'free_text_only' => 0, 'needs_review' => 0, 'off_list_values' => []];
        // option values per (category slug-less) field key, from every engine field; a saved value that no list of
        // that key knows is "off list": it stays valid and editable, this only counts it
        $known = [];
        foreach ($fieldMeta as $id => $f) {
            if (in_array($f['type'], ['select', 'multiselect'], true)) {
                $known[$f['key']] = array_merge($known[$f['key']] ?? [], $optionsByField[$id] ?? []);
            }
        }
        $last = 0;
        while (true) {
            $rows = $db->table('products')->select('id,spec_data,specs,needs_review')->where('id >', $last)->orderBy('id')->limit(500)->get()->getResultArray();
            if ($rows === []) {
                break;
            }
            foreach ($rows as $p) {
                $last = (int) $p['id'];
                $out['total']++;
                $data = json_decode((string) ($p['spec_data'] ?? ''), true);
                if (is_array($data) && $data !== []) {
                    $out['structured']++;
                    foreach ($data as $k => $v) {
                        if (!isset($known[$k]) || str_ends_with((string) $k, '_other')) {
                            continue;
                        }
                        foreach ((array) $v as $x) {
                            if (is_scalar($x) && (string) $x !== 'other' && !in_array((string) $x, $known[$k], true)) {
                                $out['off_list_values'][$k] = ($out['off_list_values'][$k] ?? 0) + 1;
                            }
                        }
                    }
                } elseif (trim((string) ($p['specs'] ?? '')) !== '') {
                    $out['free_text_only']++;
                }
                $out['needs_review'] += (int) ($p['needs_review'] ?? 0) > 0 ? 1 : 0;
            }
        }
        arsort($out['off_list_values']);
        return $out;
    }

    /** @return list<string> */
    public static function lines(array $r): array
    {
        $L = ['== Spec engine audit (read-only) =='];
        foreach ($r['tables'] as $t => $n) {
            $L[] = sprintf('table %-14s %s', $t, $n === null ? 'MISSING' : "{$n} rows");
        }
        $L[] = '-- categories (engine rows per category) --';
        foreach ($r['categories'] as $slug => $c) {
            $L[] = sprintf('%-14s id=%d types=%d fields=%d options=%d%s', $slug, $c['id'], $c['types'], $c['fields'], $c['options'], $c['choice_without_options'] ? ' choice fields WITHOUT options: ' . implode(',', $c['choice_without_options']) : '');
        }
        $L[] = '-- shape GET /admin/spec-schema returns --';
        foreach ($r['shape'] as $t => $s) {
            $L[] = sprintf('%-10s -> %-6s (category "%s" %s)', $t, strtoupper($s['shape']), $s['category'], $s['category_exists'] ? 'exists' : 'NOT FOUND in categories');
        }
        $a = $r['seed'];
        $L[] = '-- seed --';
        $L[] = $a['tables_ok'] ? sprintf('specs:seed would add: %d types, %d fields, %d options', $a['would_add']['types'], $a['would_add']['fields'], $a['would_add']['options']) : 'engine tables are missing: run php spark migrate first';
        if ($a['missing_categories']) {
            $L[] = 'categories the seed cannot find (use specs:seed --map laptops=<slug>): ' . implode(', ', $a['missing_categories']);
        }
        $p = $r['products'];
        $L[] = '-- products --';
        if ($p === null) {
            $L[] = 'products table or spec_data column missing';
        } else {
            $L[] = sprintf('total=%d structured(spec_data)=%d free_text_only=%d needs_review=%d', $p['total'], $p['structured'], $p['free_text_only'], $p['needs_review']);
            $L[] = $p['off_list_values'] ? 'saved values not in any option list (kept as is): ' . json_encode($p['off_list_values'], JSON_UNESCAPED_UNICODE) : 'saved values not in any option list: none';
        }
        $legacy = array_keys(array_filter($r['shape'], static fn ($s) => $s['shape'] === 'legacy'));
        $L[] = $legacy ? 'VERDICT: legacy shape for ' . implode(', ', $legacy) . ' -> seed needed' : 'VERDICT: engine shape for every type';
        return $L;
    }
}
