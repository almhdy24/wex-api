<?php

declare(strict_types=1);

namespace App\Libraries;

use CodeIgniter\Database\BaseConnection;

/**
 * Plans and applies the import of SpecSeedData into product_types / spec_fields / spec_options.
 *
 * Contract (shared by the SpecEngineSeeder, the import migration and `php spark specs:seed`):
 *  - plan() only reads. apply() only INSERTS rows that do not exist yet (matched by category + type + key); existing
 *    rows, options, products and their spec_data are never updated or deleted.
 *  - options are only created together with a field created in the same run, so admin edits survive a re-run.
 *  - apply() runs in ONE transaction (all categories or nothing) and returns a manifest of the inserted ids,
 *    which rollback() uses to remove exactly those rows.
 *  - a category whose slug is missing in `categories` is reported and skipped (never created). $map renames a
 *    definition slug to the slug the site really uses, e.g. ['laptops' => 'laptop-pcs'].
 */
final class SpecEngineSeeding
{
    public const TABLES = ['product_types', 'spec_fields', 'spec_options'];

    public static function tablesExist(BaseConnection $db): bool
    {
        foreach (self::TABLES as $t) {
            if (!$db->tableExists($t)) {
                return false;
            }
        }
        return true;
    }

    /**
     * Option rows of a seed definition. `value => label` maps keep their keys (numeric keys such as 16 are real
     * values); a plain list ['a','b'] uses the text itself as value and label, never the 0,1,2 positions.
     *
     * @return list<array{value:string,label:string}>
     */
    public static function optionRows(array $o): array
    {
        $rows = [];
        $isList = array_is_list($o);
        foreach ($o as $k => $v) {
            $value = $isList ? (string) $v : (string) $k;
            if ($value === '' || isset($rows[$value])) {
                continue;
            }
            $rows[$value] = ['value' => $value, 'label' => (string) $v];
        }
        return array_values($rows);
    }

    /**
     * Value of a CLI option written either `--name value` (CodeIgniter style) or `--name=value`; true for a bare flag;
     * null when absent.
     */
    public static function cliOption(string $name): string|bool|null
    {
        $v = \CodeIgniter\CLI\CLI::getOption($name);
        if ($v !== null) {
            return $v;
        }
        foreach ((array) ($_SERVER['argv'] ?? []) as $a) {
            if (str_starts_with((string) $a, "--{$name}=")) {
                return substr((string) $a, strlen($name) + 3);
            }
        }
        return null;
    }

    /** Insert that never fails silently (DBDebug may be off in production); returns the new id. */
    private static function insert(BaseConnection $db, string $table, array $row): int
    {
        if ($db->table($table)->insert($row) === false) {
            throw new \RuntimeException("insert into {$table} was refused: " . json_encode($db->error()));
        }
        return (int) $db->insertID();
    }

    /** @return array<string,mixed> */
    public static function plan(BaseConnection $db, array $map = []): array
    {
        $plan = ['tables_ok' => self::tablesExist($db), 'categories' => [], 'skipped' => [], 'totals' => ['types' => 0, 'fields' => 0, 'options' => 0]];
        if (!$plan['tables_ok']) {
            return $plan;
        }
        foreach (SpecSeedData::all() as $slug => $def) {
            $dbSlug = $map[$slug] ?? $slug;
            $cat = $db->table('categories')->where('slug', $dbSlug)->get()->getRowArray();
            if (!$cat) {
                $plan['skipped'][] = $dbSlug;
                continue;
            }
            $catId = (int) $cat['id'];
            $entry = ['slug' => $slug, 'db_slug' => $dbSlug, 'category_id' => $catId, 'types' => [], 'fields' => []];
            $scopes = [null => self::existingFieldKeys($db, $catId, null)];
            foreach ($def['fields'] as $f) {
                $entry['fields'][] = self::fieldEntry($f, null, isset($scopes[null][$f['key']]));
            }
            foreach ($def['types'] as $key => $t) {
                $row = $db->table('product_types')->where(['category_id' => $catId, 'key' => $key])->get()->getRowArray();
                $entry['types'][] = ['key' => $key, 'label' => $t['label'], 'icon' => $t['icon'], 'exists' => (bool) $row];
                $have = $row ? self::existingFieldKeys($db, $catId, (int) $row['id']) : [];
                foreach ($t['fields'] as $f) {
                    $entry['fields'][] = self::fieldEntry($f, $key, isset($have[$f['key']]));
                }
            }
            foreach ($entry['types'] as $t) {
                $plan['totals']['types'] += $t['exists'] ? 0 : 1;
            }
            foreach ($entry['fields'] as $f) {
                if (!$f['exists']) {
                    $plan['totals']['fields']++;
                    $plan['totals']['options'] += $f['options'];
                }
            }
            $plan['categories'][$slug] = $entry;
        }
        return $plan;
    }

    /** @return array<string,true> */
    private static function existingFieldKeys(BaseConnection $db, int $catId, ?int $typeId): array
    {
        $q = $db->table('spec_fields')->select('key')->where('category_id', $catId);
        $typeId === null ? $q->where('product_type_id', null) : $q->where('product_type_id', $typeId);
        $out = [];
        foreach ($q->get()->getResultArray() as $r) {
            $out[(string) $r['key']] = true;
        }
        return $out;
    }

    private static function fieldEntry(array $f, ?string $typeKey, bool $exists): array
    {
        return ['type_key' => $typeKey, 'key' => $f['key'], 'label' => $f['label'], 'type' => $f['type'], 'options' => count(self::optionRows($f['o'] ?? [])), 'exists' => $exists, 'def' => $f];
    }

    /**
     * Inserts what plan() lists as missing, in one transaction.
     *
     * @return array{types:list<int>,fields:list<int>,options:list<int>}
     * @throws \Throwable the transaction is rolled back first
     */
    public static function apply(BaseConnection $db, array $plan): array
    {
        $manifest = ['types' => [], 'fields' => [], 'options' => []];
        if (!($plan['tables_ok'] ?? false)) {
            return $manifest;
        }
        $now = gmdate('Y-m-d H:i:s');
        if (method_exists($db, 'resetTransStatus')) {
            $db->resetTransStatus(); // a failure earlier in this process must not poison this transaction
        }
        $db->transBegin();
        try {
            foreach ($plan['categories'] as $entry) {
                $catId = (int) $entry['category_id'];
                $typeIds = [];
                foreach ($entry['types'] as $i => $t) {
                    $row = $db->table('product_types')->where(['category_id' => $catId, 'key' => $t['key']])->get()->getRowArray();
                    if ($row) {
                        $typeIds[$t['key']] = (int) $row['id'];
                        continue;
                    }
                    $typeIds[$t['key']] = self::insert($db, 'product_types', [
                        'category_id' => $catId, 'key' => $t['key'], 'label_ar' => $t['label'], 'icon' => $t['icon'],
                        'sort' => ($i + 1) * 10, 'is_active' => 1, 'created_at' => $now, 'updated_at' => $now,
                    ]);
                    $manifest['types'][] = $typeIds[$t['key']];
                }
                $sorts = [];
                foreach ($entry['fields'] as $fe) {
                    $tk = $fe['type_key'];
                    $sorts[$tk ?? ''] = ($sorts[$tk ?? ''] ?? 0) + 10;
                    if ($fe['exists']) {
                        continue;
                    }
                    $typeId = $tk === null ? null : ($typeIds[$tk] ?? null);
                    // re-check inside the transaction: a concurrent run or an earlier loop must not create a duplicate
                    $q = $db->table('spec_fields')->where(['category_id' => $catId, 'key' => $fe['key']]);
                    $typeId === null ? $q->where('product_type_id', null) : $q->where('product_type_id', $typeId);
                    if ($q->get()->getRowArray()) {
                        continue;
                    }
                    $f = $fe['def'];
                    $fieldId = self::insert($db, 'spec_fields', [
                        'category_id' => $catId, 'product_type_id' => $typeId, 'type_scope' => $typeId ?? 0,
                        'key' => $f['key'], 'label_ar' => $f['label'], 'type' => $f['type'], 'unit' => $f['unit'] ?? null,
                        'group_key' => $f['group'] ?? 'extra', 'required' => (int) ($f['required'] ?? 0),
                        'filterable' => (int) ($f['filter'] ?? 0), 'searchable' => (int) ($f['search'] ?? 0),
                        'show_on_card' => (int) ($f['card'] ?? 0), 'sort' => $sorts[$tk ?? ''], 'help_ar' => $f['help'] ?? null,
                        'allow_other' => (int) ($f['other'] ?? 0), 'is_active' => 1, 'is_private' => (int) ($f['private'] ?? 0),
                        'min_value' => $f['min'] ?? null, 'max_value' => $f['max'] ?? null, 'max_length' => $f['len'] ?? null,
                        'visible_when' => isset($f['when']) ? json_encode($f['when'], JSON_UNESCAPED_UNICODE) : null,
                        'created_at' => $now, 'updated_at' => $now,
                    ]);
                    $manifest['fields'][] = $fieldId;
                    foreach (self::optionRows($f['o'] ?? []) as $n => $o) {
                        $manifest['options'][] = self::insert($db, 'spec_options', [
                            'field_id' => $fieldId, 'value' => $o['value'], 'label_ar' => $o['label'], 'sort' => ($n + 1) * 10,
                            'is_active' => 1, 'is_custom' => 0, 'created_at' => $now, 'updated_at' => $now,
                        ]);
                    }
                }
            }
            $db->transCommit();
        } catch (\Throwable $e) {
            $db->transRollback();
            if (method_exists($db, 'resetTransStatus')) {
                $db->resetTransStatus();
            }
            throw $e;
        }
        return $manifest;
    }

    /**
     * Adds seed options that an EXISTING engine field lacks (matched by category + type + key, option by value).
     * Never updates or deletes a row, never touches a field the seed does not know, never creates fields. Idempotent:
     * a second run inserts nothing. Runs in one transaction. Used by the SpecOptionsTopUp migration, which the
     * no-shell `POST /internal/upgrade` call runs on shared hosting.
     *
     * @return list<int> ids of the inserted spec_options rows
     */
    public static function topUpOptions(BaseConnection $db, array $map = []): array
    {
        $ids = [];
        if (!self::tablesExist($db)) {
            return $ids;
        }
        $now = gmdate('Y-m-d H:i:s');
        if (method_exists($db, 'resetTransStatus')) {
            $db->resetTransStatus();
        }
        $db->transBegin();
        try {
            foreach (SpecSeedData::all() as $slug => $def) {
                $cat = $db->table('categories')->where('slug', $map[$slug] ?? $slug)->get()->getRowArray();
                if (!$cat) {
                    continue;
                }
                $catId = (int) $cat['id'];
                $scopes = [[null, $def['fields']]];
                foreach ($def['types'] as $key => $t) {
                    $row = $db->table('product_types')->where(['category_id' => $catId, 'key' => $key])->get()->getRowArray();
                    if ($row) {
                        $scopes[] = [(int) $row['id'], $t['fields']];
                    }
                }
                foreach ($scopes as [$typeId, $fields]) {
                    foreach ($fields as $f) {
                        $rows = self::optionRows($f['o'] ?? []);
                        if ($rows === []) {
                            continue;
                        }
                        $q = $db->table('spec_fields')->where(['category_id' => $catId, 'key' => $f['key']]);
                        $typeId === null ? $q->where('product_type_id', null) : $q->where('product_type_id', $typeId);
                        $field = $q->get()->getRowArray();
                        if (!$field) {
                            continue;
                        }
                        $have = [];
                        $maxSort = 0;
                        foreach ($db->table('spec_options')->where('field_id', $field['id'])->get()->getResultArray() as $o) {
                            $have[(string) $o['value']] = true;
                            $maxSort = max($maxSort, (int) ($o['sort'] ?? 0));
                        }
                        foreach ($rows as $o) {
                            if (isset($have[$o['value']])) {
                                continue;
                            }
                            $maxSort += 10;
                            $ids[] = self::insert($db, 'spec_options', [
                                'field_id' => (int) $field['id'], 'value' => $o['value'], 'label_ar' => $o['label'], 'sort' => $maxSort,
                                'is_active' => 1, 'is_custom' => 0, 'created_at' => $now, 'updated_at' => $now,
                            ]);
                            $have[$o['value']] = true;
                        }
                    }
                }
            }
            $db->transCommit();
        } catch (\Throwable $e) {
            $db->transRollback();
            if (method_exists($db, 'resetTransStatus')) {
                $db->resetTransStatus();
            }
            throw $e;
        }
        return $ids;
    }

    /**
     * Removes exactly the rows of a manifest. A field that gained options or a type that gained fields after the
     * seed (admin edits) is kept and reported. $apply=false only reports.
     *
     * @return array{options:int,fields:int,types:int,kept:list<string>}
     */
    public static function rollback(BaseConnection $db, array $manifest, bool $apply): array
    {
        $res = ['options' => 0, 'fields' => 0, 'types' => 0, 'kept' => []];
        $fieldIds = array_map('intval', $manifest['fields'] ?? []);
        $optionIds = array_map('intval', $manifest['options'] ?? []);
        $typeIds = array_map('intval', $manifest['types'] ?? []);
        $db->transBegin();
        try {
            $deletable = [];
            foreach ($fieldIds as $id) {
                $foreign = $optionIds === [] ? $db->table('spec_options')->where('field_id', $id)->countAllResults()
                    : $db->table('spec_options')->where('field_id', $id)->whereNotIn('id', $optionIds)->countAllResults();
                if ($foreign > 0) {
                    $res['kept'][] = "field #{$id} has {$foreign} option(s) added after the seed";
                    continue;
                }
                $deletable[] = $id;
            }
            foreach ($deletable as $id) {
                $res['options'] += $db->table('spec_options')->where('field_id', $id)->countAllResults();
                if ($apply) {
                    $db->table('spec_options')->where('field_id', $id)->delete();
                    $db->table('spec_fields')->where('id', $id)->delete();
                }
                $res['fields']++;
            }
            foreach ($typeIds as $tid) {
                $q = $db->table('spec_fields')->where('product_type_id', $tid);
                if ($deletable !== []) {
                    $q->whereNotIn('id', $deletable);
                }
                if ($q->countAllResults() > 0) {
                    $res['kept'][] = "type #{$tid} still has fields that were not part of the seed";
                    continue;
                }
                if ($apply) {
                    $db->table('product_types')->where('id', $tid)->delete();
                }
                $res['types']++;
            }
            $apply ? $db->transCommit() : $db->transRollback();
        } catch (\Throwable $e) {
            $db->transRollback();
            throw $e;
        }
        return $res;
    }
}
