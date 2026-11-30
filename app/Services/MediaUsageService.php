<?php

declare(strict_types=1);

namespace App\Services;

/**
 * Resolves where media assets are used. A reference is either the additive media_id column or, for the small
 * content tables that predate the library (hero slides, promotions), a stored path/URL that points at the asset.
 * product_images are matched by media_id only: library files are always attached by id, and scanning thousands
 * of product image rows by path would be an unbounded scan (docs/HOSTING-LIMITS.md rule 5).
 * Query cost: two queries per reference table, independent of how many assets are asked about.
 */
class MediaUsageService
{
    /** table => [type, label column, path columns matched against stored files] */
    private const SOURCES = [
        'product_images' => ['product',      null,    []],
        'hero_slides'    => ['hero_slide',   'title', ['image']],
        'promotions'     => ['promotion',    'title', ['image_path']],
        'announcements'  => ['announcement', 'title', []],
        'brands'         => ['brand',        'name',  []],
        'pages'          => ['page',         'title', []],
    ];

    /**
     * @param list<int> $assetIds
     * @return array<int,list<array{type:string,id:int,label:?string}>> usage list per asset id (empty list = unused)
     */
    public function usageFor(array $assetIds): array
    {
        $assetIds = array_values(array_unique(array_map('intval', $assetIds)));
        $out      = array_fill_keys($assetIds, []);
        if ($assetIds === []) {
            return $out;
        }
        $db     = \Config\Database::connect();
        $assets = $db->table('media_assets')->select('id, original_path, thumb_path, card_path, variants')
            ->whereIn('id', $assetIds)->get()->getResultArray();
        $byPath = [];
        foreach ($assets as $a) {
            foreach (self::pathsOf($a) as $p) {
                $byPath[$p] = (int) $a['id'];
            }
        }

        foreach (self::SOURCES as $table => [$type, $labelCol, $pathCols]) {
            if (!$db->tableExists($table) || !$db->fieldExists('media_id', $table)) {
                continue;
            }
            $select = 'id, media_id' . ($labelCol !== null ? ", $labelCol AS label" : '');
            $rows   = $db->table($table)->select($select . ($table === 'product_images' ? ', product_id' : ''))->whereIn('media_id', $assetIds)->get()->getResultArray();
            if ($table === 'product_images' && $rows !== []) {
                $names = $db->table('products')->select('id, name')->whereIn('id', array_unique(array_map(static fn ($r) => (int) $r['product_id'], $rows)))->get()->getResultArray();
                $names = array_column($names, 'name', 'id');
                foreach ($rows as &$r) {
                    $r['id']    = (int) $r['product_id'];
                    $r['label'] = $names[(int) $r['product_id']] ?? null;
                }
                unset($r);
            }
            $seen = [];
            foreach ($rows as $r) {
                $out[(int) $r['media_id']][] = ['type' => $type, 'id' => (int) $r['id'], 'label' => $r['label'] ?? null];
                $seen[$type . ':' . $r['id']][(int) $r['media_id']] = true;
            }
            foreach ($pathCols as $col) {
                // Small content tables: a contains-match on the library folder, then an exact match in PHP.
                $legacy = $db->table($table)->select("id, $col AS ref" . ($labelCol !== null ? ", $labelCol AS label" : ''))
                    ->like($col, 'uploads/media/')->limit(500)->get()->getResultArray();
                foreach ($legacy as $r) {
                    $key  = self::libraryKey((string) $r['ref']);
                    $mid  = $byPath[$key] ?? null;
                    if ($mid !== null && !isset($seen[$type . ':' . $r['id']][$mid])) {
                        $out[$mid][] = ['type' => $type, 'id' => (int) $r['id'], 'label' => $r['label'] ?? null];
                        $seen[$type . ':' . $r['id']][$mid] = true;
                    }
                }
            }
        }

        return $out;
    }

    /**
     * Ids of all assets that are in use anywhere (for the "unused" filter): distinct media_id values plus the
     * path references of the small content tables. Bounded by the size of the reference tables.
     *
     * @return list<int>
     */
    public function usedIds(): array
    {
        $db   = \Config\Database::connect();
        $used = [];
        foreach (self::SOURCES as $table => [, , $pathCols]) {
            if (!$db->tableExists($table) || !$db->fieldExists('media_id', $table)) {
                continue;
            }
            foreach ($db->table($table)->select('media_id')->distinct()->where('media_id IS NOT NULL', null, false)->get()->getResultArray() as $r) {
                $used[(int) $r['media_id']] = true;
            }
            foreach ($pathCols as $col) {
                $refs = $db->table($table)->select("$col AS ref")->like($col, 'uploads/media/')->limit(500)->get()->getResultArray();
                if ($refs === []) {
                    continue;
                }
                $paths = [];
                foreach ($refs as $r) {
                    $paths[] = self::libraryKey((string) $r['ref']);
                }
                foreach ($db->table('media_assets')->select('id')->whereIn('original_path', array_values(array_unique($paths)))->get()->getResultArray() as $a) {
                    $used[(int) $a['id']] = true;
                }
            }
        }

        return array_keys($used);
    }

    /** "https://host/x/uploads/media/a.jpg" or "/uploads/media/a.jpg" -> "uploads/media/a.jpg" */
    public static function libraryKey(string $ref): string
    {
        $i = strpos($ref, 'uploads/media/');

        return $i === false ? ltrim($ref, '/') : substr($ref, $i);
    }

    /** @return list<string> every public path of an asset row (relative, no leading slash) */
    public static function pathsOf(array $asset): array
    {
        $paths = [(string) $asset['original_path']];
        foreach (['thumb_path', 'card_path'] as $k) {
            if (!empty($asset[$k])) {
                $paths[] = (string) $asset[$k];
            }
        }
        $v = json_decode((string) ($asset['variants'] ?? ''), true);
        foreach (is_array($v) ? $v : [] as $p) {
            if (is_string($p) && $p !== '') {
                $paths[] = $p;
            }
        }

        return $paths;
    }
}
