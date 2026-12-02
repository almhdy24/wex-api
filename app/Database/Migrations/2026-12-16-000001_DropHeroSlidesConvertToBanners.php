<?php

declare(strict_types=1);

namespace App\Database\Migrations;

use App\Libraries\BannedPhrases;
use App\Libraries\PromotionRules;
use CodeIgniter\Database\Migration;

/**
 * Round C.5: hero slides are removed; banners (promotions) are the only home carousel content.
 *
 * up():   every slide WITHOUT an equivalent banner (same title AND same button label or link) becomes a
 *         home_hero promotion (title, subtitle, image/media, link, active flag, schedule, order kept through
 *         priority). A slide whose wording hits the banned-phrase list (for example "تثبيت السعر والدفع عبر بنكك")
 *         is NOT converted. Every slide is logged to `hero_slide_conversions` (outcome + a JSON copy of the row)
 *         and, when there were slides, to writable/hero-slides-migration.json. Then DROP TABLE hero_slides.
 *         Promotion stats (views/clicks/events) are never touched.
 * down(): recreates hero_slides (same columns as the original create + media_id), restores every logged slide
 *         with its original id, deletes only the promotions this migration inserted, drops the log table.
 *
 * PRODUCTION: take a database backup before running (mysqldump), see docs/CONTENT-MODEL.md section 8.
 *
 * Placement note: the codebase has no "home_main"; the main home banner placement is `home_hero` (the app reads
 * it), so that is where converted slides go.
 */
class DropHeroSlidesConvertToBanners extends Migration
{
    private const LOG_TABLE = 'hero_slide_conversions';
    private const PLACEMENT = 'home_hero';

    public function up()
    {
        if (!$this->db->tableExists('hero_slides')) {
            return;
        }
        $this->createLogTable();

        $now    = gmdate('Y-m-d H:i:s');
        $slides = $this->db->table('hero_slides')->orderBy('sort_order', 'ASC')->orderBy('id', 'ASC')->get()->getResultArray();
        $report = [];
        $active = (int) $this->db->table('promotions')->where('placement', self::PLACEMENT)->where('is_active', 1)->countAllResults();
        $rank   = 0;

        foreach ($slides as $s) {
            $title = trim((string) $s['title']);
            $note  = [];
            $banned = null;
            foreach (['title', 'subtitle', 'button_label'] as $f) {
                $banned ??= BannedPhrases::find((string) ($s[$f] ?? ''));
            }

            if ($banned !== null) {
                $this->log($s, 'skipped_banned', null, 'banned phrase: ' . $banned, $now);
                $report[] = ['slide_id' => (int) $s['id'], 'title' => $title, 'outcome' => 'skipped_banned', 'term' => $banned];
                continue;
            }
            if ($this->hasEquivalentBanner($title, (string) $s['button_label'], (string) $s['link'])) {
                $this->log($s, 'matched_existing', null, 'a banner with the same title and button/link exists', $now);
                $report[] = ['slide_id' => (int) $s['id'], 'title' => $title, 'outcome' => 'matched_existing'];
                continue;
            }

            [$type, $value] = $this->action((string) $s['link']);
            $cta = trim((string) $s['button_label']);
            if ($type === 'none') {
                if (trim((string) $s['link']) !== '') {
                    $note[] = 'link not expressible as a banner action, dropped: ' . $s['link'];
                }
                $cta = '';
            }
            [$imagePath, $imageNote] = $this->imagePath((string) $s['image']);
            $note = array_merge($note, $imageNote);

            $isActive = (int) !empty($s['is_active']);
            if ($isActive && $active >= PromotionRules::MAX_ACTIVE_PER_PLACEMENT) {
                $isActive = 0;
                $note[]   = 'inserted inactive: the placement already has ' . PromotionRules::MAX_ACTIVE_PER_PLACEMENT . ' active banners';
            }
            $row = [
                'placement'    => self::PLACEMENT,
                'title'        => $this->cut($title, 60, 'title', $note),
                'subtitle'     => ($sub = trim((string) $s['subtitle'])) !== '' ? $this->cut($sub, 120, 'subtitle', $note) : null,
                'cta_label'    => $cta !== '' ? $this->cut($cta, 24, 'button_label', $note) : null,
                'action_type'  => $type,
                'action_value' => $value,
                'layout'       => $imagePath !== null ? 'image' : 'text',
                'theme'        => 'ink',
                'image_path'   => $imagePath,
                'platform'     => 'all',
                'priority'     => 9 - $rank,
                'is_active'    => $isActive,
                'created_at'   => $now,
                'updated_at'   => $now,
            ];
            if ($this->db->fieldExists('media_id', 'promotions')) {
                $row['media_id'] = !empty($s['media_id']) ? (int) $s['media_id'] : null;
            }
            $this->db->table('promotions')->insert($row);
            $promoId = (int) $this->db->insertID();
            $rank++;
            if ($isActive) {
                $active++;
            }
            $this->log($s, 'converted', $promoId, implode('; ', $note), $now);
            $report[] = ['slide_id' => (int) $s['id'], 'title' => $title, 'outcome' => 'converted', 'promotion_id' => $promoId, 'notes' => $note];
        }

        if ($report !== []) {
            $this->writeReport($report, $now);
            \App\Services\SnapshotService::markDirty();
        }
        $this->forge->dropTable('hero_slides', true);
    }

    public function down()
    {
        if (!$this->db->tableExists('hero_slides')) {
            $this->createSlidesTable();
        }
        if ($this->db->tableExists(self::LOG_TABLE)) {
            $rows = $this->db->table(self::LOG_TABLE)->orderBy('slide_id', 'ASC')->get()->getResultArray();
            foreach ($rows as $r) {
                $slide = json_decode((string) $r['slide_json'], true);
                if (is_array($slide) && !$this->db->table('hero_slides')->where('id', (int) $slide['id'])->countAllResults()) {
                    $this->db->table('hero_slides')->insert(array_intersect_key($slide, array_flip($this->slideColumns())));
                }
                if ($r['outcome'] === 'converted' && !empty($r['promotion_id'])) {
                    $this->db->table('promotions')->where('id', (int) $r['promotion_id'])->where('placement', self::PLACEMENT)->delete();
                }
            }
            $this->forge->dropTable(self::LOG_TABLE, true);
            \App\Services\SnapshotService::markDirty();
        }
    }

    /** @return list<string> */
    private function slideColumns(): array
    {
        return ['id', 'title', 'subtitle', 'image', 'media_id', 'button_label', 'link', 'sort_order', 'is_active', 'created_at', 'updated_at'];
    }

    private function createSlidesTable(): void
    {
        $this->forge->addField([
            'id'           => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true, 'auto_increment' => true],
            'title'        => ['type' => 'VARCHAR', 'constraint' => 255],
            'subtitle'     => ['type' => 'VARCHAR', 'constraint' => 255, 'null' => true],
            'image'        => ['type' => 'VARCHAR', 'constraint' => 500, 'null' => true],
            'button_label' => ['type' => 'VARCHAR', 'constraint' => 255, 'null' => true],
            'link'         => ['type' => 'VARCHAR', 'constraint' => 500, 'null' => true],
            'sort_order'   => ['type' => 'INT', 'constraint' => 11, 'default' => 0],
            'is_active'    => ['type' => 'TINYINT', 'constraint' => 1, 'default' => 1],
            'created_at'   => ['type' => 'DATETIME', 'null' => true],
            'updated_at'   => ['type' => 'DATETIME', 'null' => true],
            'media_id'     => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true, 'null' => true],
        ]);
        $this->forge->addKey('id', true);
        $this->forge->createTable('hero_slides', true);
        $this->db->resetDataCache();
        $this->db->query('CREATE INDEX hero_slides_media_id_index ON ' . $this->db->prefixTable('hero_slides') . ' (media_id)');
    }

    private function createLogTable(): void
    {
        if ($this->db->tableExists(self::LOG_TABLE)) {
            return;
        }
        $this->forge->addField([
            'id'           => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true, 'auto_increment' => true],
            'slide_id'     => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true],
            'outcome'      => ['type' => 'VARCHAR', 'constraint' => 20],
            'promotion_id' => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true, 'null' => true],
            'note'         => ['type' => 'VARCHAR', 'constraint' => 500, 'null' => true],
            'slide_json'   => ['type' => 'TEXT'],
            'created_at'   => ['type' => 'DATETIME', 'null' => true],
        ]);
        $this->forge->addKey('id', true);
        $this->forge->createTable(self::LOG_TABLE, true);
    }

    private function log(array $slide, string $outcome, ?int $promotionId, string $note, string $now): void
    {
        $this->db->table(self::LOG_TABLE)->insert([
            'slide_id'     => (int) $slide['id'],
            'outcome'      => $outcome,
            'promotion_id' => $promotionId,
            'note'         => $note !== '' ? mb_substr($note, 0, 500) : null,
            'slide_json'   => json_encode($slide, JSON_UNESCAPED_UNICODE),
            'created_at'   => $now,
        ]);
    }

    private function writeReport(array $report, string $now): void
    {
        $dir = defined('WRITEPATH') ? WRITEPATH : null;
        if ($dir === null || !is_dir($dir)) {
            return;
        }
        @file_put_contents(
            $dir . 'hero-slides-migration.json',
            json_encode(['ran_at' => $now, 'slides' => $report], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT)
        );
    }

    private function hasEquivalentBanner(string $title, string $button, string $link): bool
    {
        $rows = $this->db->table('promotions')->select('cta_label, action_value')->where('title', $title)->get()->getResultArray();
        $button = trim($button);
        $link   = trim($link);
        foreach ($rows as $r) {
            $cta = trim((string) $r['cta_label']);
            if ($cta === $button || ($link !== '' && trim((string) $r['action_value']) === $link)) {
                return true;
            }
        }

        return false;
    }

    /** @return array{0:string,1:?string} banner action_type, action_value for a slide link */
    private function action(string $link): array
    {
        $link = trim($link);
        if (preg_match('#^https://[^\s]+$#i', $link) && mb_strlen($link) <= 255) {
            return ['url', $link];
        }
        if (preg_match('#^/catalog\?type=(laptop|phone|accessory)$#', $link, $m)) {
            return ['category', ['laptop' => 'laptops', 'phone' => 'phones', 'accessory' => 'accessories'][$m[1]]];
        }
        if (preg_match('#^/products/([A-Za-z0-9_-]+)$#', $link, $m)) {
            return ['product', $m[1]];
        }

        return ['none', null];
    }

    /** @return array{0:?string,1:list<string>} stored path relative to the site root, notes */
    private function imagePath(string $image): array
    {
        $image = trim($image);
        if ($image === '') {
            return [null, []];
        }
        $base = rtrim((string) (function_exists('base_url') ? base_url() : ''), '/');
        if ($base !== '' && str_starts_with($image, $base . '/')) {
            $image = substr($image, strlen($base));
        }
        if (str_starts_with($image, '/') && !str_starts_with($image, '//')) {
            $image = ltrim($image, '/');
        }
        // Only files the API itself serves (uploads/...) can back a banner image; /assets/... belongs to the web
        // store (a banner pointing there would be a broken image) and external URLs are not hot-linked.
        if (!str_starts_with($image, 'uploads/') || mb_strlen($image) > 255) {
            return [null, ['image not hosted by the API, not copied: ' . $image]];
        }

        return [$image, []];
    }

    private function cut(string $v, int $max, string $field, array &$note): string
    {
        if (mb_strlen($v) <= $max) {
            return $v;
        }
        $note[] = $field . ' cut to ' . $max . ' chars';

        return mb_substr($v, 0, $max);
    }
}
