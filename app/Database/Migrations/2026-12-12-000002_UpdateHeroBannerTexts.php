<?php

declare(strict_types=1);

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Round C.1 D1: the home hero banner no longer says "أجهزة مستوردة بأسعار واضحة ... نثبّت لك السعر".
 * Updates EXISTING rows (promotions and legacy hero_slides) only while they still hold the old seeded texts, so an
 * owner edit is never overwritten. A duplicate that kept the "نسخة:" prefix on an otherwise unchanged title is cleaned too.
 * Additive data change, idempotent. down() restores the old texts only on rows that still hold the new ones.
 */
class UpdateHeroBannerTexts extends Migration
{
    private const NEW_TITLE    = 'لابتوب يناسب شغلك ودراستك';
    private const NEW_SUBTITLE = 'اختر من أجهزة HP وDell وLenovo بمواصفات مكتوبة بوضوح، وعاين جهازك عند الاستلام.';
    private const NEW_BUTTON   = 'تصفّح اللابتوبات';

    private const OLD_PROMO_TITLE    = 'لابتوب يناسب شغلك ودراستك';
    private const OLD_PROMO_SUBTITLE = 'أجهزة مستوردة بأسعار واضحة، ونثبّت لك السعر بعد الطلب';
    private const OLD_PROMO_BUTTON   = 'تصفّح الحواسيب';

    private const OLD_SLIDE_TITLE    = 'أجهزة لابتوب لأعمالك ودراستك';
    private const OLD_SLIDE_SUBTITLE = 'أجهزة مستوردة بأسعار واضحة وتثبيت للسعر بعد الطلب';
    private const OLD_SLIDE_BUTTON   = 'تصفّح الأجهزة';

    private const COPY = 'نسخة: ';

    public function up()
    {
        $now = gmdate('Y-m-d H:i:s');

        if ($this->db->tableExists('promotions')) {
            $rows = $this->db->table('promotions')->select('id, title, cta_label')->where('subtitle', self::OLD_PROMO_SUBTITLE)->get()->getResultArray();
            foreach ($rows as $r) {
                $set = ['subtitle' => self::NEW_SUBTITLE, 'updated_at' => $now];
                if (in_array($r['title'], [self::OLD_PROMO_TITLE, self::COPY . self::OLD_PROMO_TITLE], true)) {
                    $set['title'] = self::NEW_TITLE;
                }
                if ($r['cta_label'] === self::OLD_PROMO_BUTTON) {
                    $set['cta_label'] = self::NEW_BUTTON;
                }
                $this->db->table('promotions')->where('id', $r['id'])->update($set);
            }
        }

        if ($this->db->tableExists('hero_slides')) {
            $rows = $this->db->table('hero_slides')->select('id, title, button_label')->where('subtitle', self::OLD_SLIDE_SUBTITLE)->get()->getResultArray();
            foreach ($rows as $r) {
                $set = ['subtitle' => self::NEW_SUBTITLE, 'updated_at' => $now];
                if (in_array($r['title'], [self::OLD_SLIDE_TITLE, self::COPY . self::OLD_SLIDE_TITLE], true)) {
                    $set['title'] = self::NEW_TITLE;
                }
                if ($r['button_label'] === self::OLD_SLIDE_BUTTON) {
                    $set['button_label'] = self::NEW_BUTTON;
                }
                $this->db->table('hero_slides')->where('id', $r['id'])->update($set);
            }
        }
    }

    public function down()
    {
        $now = gmdate('Y-m-d H:i:s');
        if ($this->db->tableExists('promotions')) {
            $this->db->table('promotions')->where('subtitle', self::NEW_SUBTITLE)->update(['subtitle' => self::OLD_PROMO_SUBTITLE, 'updated_at' => $now]);
            $this->db->table('promotions')->where('subtitle', self::OLD_PROMO_SUBTITLE)->where('cta_label', self::NEW_BUTTON)->update(['cta_label' => self::OLD_PROMO_BUTTON]);
        }
        if ($this->db->tableExists('hero_slides')) {
            $this->db->table('hero_slides')->where('subtitle', self::NEW_SUBTITLE)->update(['subtitle' => self::OLD_SLIDE_SUBTITLE, 'updated_at' => $now]);
            $this->db->table('hero_slides')->where('subtitle', self::OLD_SLIDE_SUBTITLE)->where('title', self::NEW_TITLE)->update(['title' => self::OLD_SLIDE_TITLE]);
            $this->db->table('hero_slides')->where('subtitle', self::OLD_SLIDE_SUBTITLE)->where('button_label', self::NEW_BUTTON)->update(['button_label' => self::OLD_SLIDE_BUTTON]);
        }
    }
}
