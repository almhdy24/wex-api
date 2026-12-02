<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\PageModel;

/**
 * Deactivates (never deletes) legacy duplicates of the 8 standard pages. Today: the old 'privacy-policy' row (seeded by the
 * first content migration) once a 'privacy' page exists, so the public site, the sitemap and the Play URL only ever serve 'privacy'.
 * Idempotent. Other pages with non-standard slugs are admin-made pages: left alone and only listed in the report.
 * Also fails loudly (RuntimeException listing the slugs) if two rows share a slug, which the UNIQUE index on pages.slug
 * makes impossible on a healthy database (at most one page, hence at most one active page, per slug).
 */
class LegacyPagesDeactivator
{
    public const ALIASES = ['privacy-policy' => 'privacy'];
    public const REPORT  = 'pages-legacy-deactivated.json';

    /** @return array{deactivated:list<array<string,mixed>>,custom_kept:list<string>} */
    public function run(): array
    {
        $db  = \Config\Database::connect();
        $dup = $db->query('SELECT slug, COUNT(*) AS n FROM pages GROUP BY slug HAVING COUNT(*) > 1')->getResultArray();
        if ($dup !== []) {
            throw new \RuntimeException('pages: duplicate slugs found, fix them first: ' . implode(', ', array_column($dup, 'slug')));
        }

        $pages = new PageModel();
        $res   = ['deactivated' => [], 'custom_kept' => []];
        foreach (self::ALIASES as $legacy => $standard) {
            $old = $pages->where('slug', $legacy)->first();
            if ($old !== null && (int) $old->is_active === 1 && $pages->where('slug', $standard)->countAllResults() > 0) {
                $pages->update((int) $old->id, ['is_active' => 0]);
                $res['deactivated'][] = ['id' => (int) $old->id, 'slug' => $legacy, 'title' => (string) $old->title, 'duplicates' => $standard];
            }
        }
        $standardSlugs = PageHtmlService::SLUGS;
        foreach ($pages->select('slug')->findAll() as $p) {
            if (!in_array($p->slug, $standardSlugs, true) && !isset(self::ALIASES[$p->slug])) {
                $res['custom_kept'][] = $p->slug;
            }
        }
        if ($res['deactivated'] !== []) {
            log_message('info', 'Legacy pages deactivated: ' . json_encode($res['deactivated'], JSON_UNESCAPED_UNICODE));
            @file_put_contents(WRITEPATH . self::REPORT, json_encode(['at' => gmdate('c')] + $res, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
        }

        return $res;
    }
}
