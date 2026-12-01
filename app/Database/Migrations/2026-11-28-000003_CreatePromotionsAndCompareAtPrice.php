<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Additive + idempotent: `promotions` table, `products.compare_at_price`, and two seed banners.
 * Enum-like columns are VARCHAR validated by PromotionRules (portable across SQLite/MySQL/MariaDB).
 *
 * Rollback (manual; nothing else depends on these):
 *   DROP TABLE IF EXISTS promotions;
 *   ALTER TABLE products DROP COLUMN compare_at_price;
 */
class CreatePromotionsAndCompareAtPrice extends Migration
{
    public function up()
    {
        if (!$this->db->tableExists('promotions')) {
            $this->forge->addField([
                'id'            => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true, 'auto_increment' => true],
                'placement'     => ['type' => 'VARCHAR', 'constraint' => 20],
                'title'         => ['type' => 'VARCHAR', 'constraint' => 60],
                'subtitle'      => ['type' => 'VARCHAR', 'constraint' => 120, 'null' => true],
                'badge_text'    => ['type' => 'VARCHAR', 'constraint' => 24, 'null' => true],
                'cta_label'     => ['type' => 'VARCHAR', 'constraint' => 24, 'null' => true],
                'action_type'   => ['type' => 'VARCHAR', 'constraint' => 12, 'default' => 'none'],
                'action_value'  => ['type' => 'VARCHAR', 'constraint' => 255, 'null' => true],
                'layout'        => ['type' => 'VARCHAR', 'constraint' => 10, 'default' => 'text'],
                'theme'         => ['type' => 'VARCHAR', 'constraint' => 10, 'default' => 'ink'],
                'image_path'    => ['type' => 'VARCHAR', 'constraint' => 255, 'null' => true],
                'image_alt'     => ['type' => 'VARCHAR', 'constraint' => 120, 'null' => true],
                'show_countdown' => ['type' => 'TINYINT', 'constraint' => 1, 'default' => 0],
                'platform'      => ['type' => 'VARCHAR', 'constraint' => 6, 'default' => 'all'],
                'priority'      => ['type' => 'INT', 'constraint' => 11, 'default' => 0],
                'is_active'     => ['type' => 'TINYINT', 'constraint' => 1, 'default' => 1],
                'starts_at'     => ['type' => 'DATETIME', 'null' => true],
                'ends_at'       => ['type' => 'DATETIME', 'null' => true],
                'views'         => ['type' => 'INT', 'constraint' => 10, 'unsigned' => true, 'default' => 0],
                'clicks'        => ['type' => 'INT', 'constraint' => 10, 'unsigned' => true, 'default' => 0],
                'created_at'    => ['type' => 'DATETIME', 'null' => true],
                'updated_at'    => ['type' => 'DATETIME', 'null' => true],
            ]);
            $this->forge->addKey('id', true);
            $this->forge->addKey(['placement', 'is_active']);
            $this->forge->createTable('promotions', true);
        }

        if ($this->db->tableExists('products') && !$this->db->fieldExists('compare_at_price', 'products')) {
            $this->forge->addColumn('products', [
                'compare_at_price' => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true, 'null' => true],
            ]);
        }

        // Seed only into an empty table so the home screen is never blank (idempotent).
        if ($this->db->table('promotions')->countAllResults() === 0) {
            $now = gmdate('Y-m-d H:i:s');
            $this->db->table('promotions')->insertBatch([
                [
                    'placement' => 'home_hero', 'title' => 'لابتوب يناسب شغلك ودراستك',
                    'subtitle' => 'اختر من أجهزة HP وDell وLenovo بمواصفات مكتوبة بوضوح، وعاين جهازك عند الاستلام.',
                    'cta_label' => 'تصفّح اللابتوبات', 'action_type' => 'category', 'action_value' => 'laptops',
                    'layout' => 'text', 'theme' => 'ink', 'platform' => 'all', 'priority' => 20, 'is_active' => 1,
                    'created_at' => $now, 'updated_at' => $now,
                ],
                [
                    'placement' => 'home_hero', 'title' => 'لم تجد ما تبحث عنه؟',
                    'subtitle' => 'راسلنا على واتساب ونساعدك في إيجاد الجهاز المناسب.',
                    'cta_label' => 'راسلنا الآن', 'action_type' => 'whatsapp', 'action_value' => 'مرحبًا، أبحث عن جهاز.',
                    'layout' => 'text', 'theme' => 'paper', 'platform' => 'all', 'priority' => 10, 'is_active' => 1,
                    'created_at' => $now, 'updated_at' => $now,
                ],
            ]);
        }
    }

    public function down()
    {
        // Non-destructive by design: see the rollback SQL in the class comment.
    }
}
