<?php

declare(strict_types=1);

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Media library (additive): media_assets plus a nullable media_id on every table that shows an image.
 * Existing path columns keep working. down() drops only what this migration created.
 */
class CreateMediaAssets extends Migration
{
    /** table => index name */
    private const REF_TABLES = [
        'product_images' => 'product_images_media_id_index',
        'hero_slides'    => 'hero_slides_media_id_index',
        'promotions'     => 'promotions_media_id_index',
        'announcements'  => 'announcements_media_id_index',
        'brands'         => 'brands_media_id_index',
        'pages'          => 'pages_media_id_index',
    ];

    public function up()
    {
        $this->db->resetDataCache();
        if (!$this->db->tableExists('media_assets')) {
            $this->forge->addField([
                'id'            => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true, 'auto_increment' => true],
                'kind'          => ['type' => 'VARCHAR', 'constraint' => 12, 'default' => 'image'],
                'original_path' => ['type' => 'VARCHAR', 'constraint' => 255],
                'thumb_path'    => ['type' => 'VARCHAR', 'constraint' => 255, 'null' => true],
                'card_path'     => ['type' => 'VARCHAR', 'constraint' => 255, 'null' => true],
                'variants'      => ['type' => 'TEXT', 'null' => true],
                'width'         => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true, 'default' => 0],
                'height'        => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true, 'default' => 0],
                'bytes'         => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true, 'default' => 0],
                'sha256'        => ['type' => 'VARCHAR', 'constraint' => 64],
                'original_name' => ['type' => 'VARCHAR', 'constraint' => 120, 'null' => true],
                'alt_ar'        => ['type' => 'VARCHAR', 'constraint' => 200, 'null' => true],
                'title'         => ['type' => 'VARCHAR', 'constraint' => 120, 'null' => true],
                'tags'          => ['type' => 'VARCHAR', 'constraint' => 255, 'null' => true], // ",a,b," for exact tag matching
                'uploaded_by'   => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true, 'null' => true],
                'created_at'    => ['type' => 'DATETIME', 'null' => true],
                'deleted_at'    => ['type' => 'DATETIME', 'null' => true],
            ]);
            $this->forge->addKey('id', true);
            $this->forge->addUniqueKey('sha256');
            $this->forge->addKey(['deleted_at', 'id']);
            $this->forge->createTable('media_assets', true);
        }

        foreach (self::REF_TABLES as $table => $index) {
            if (!$this->db->tableExists($table) || $this->db->fieldExists('media_id', $table)) {
                continue;
            }
            $this->forge->addColumn($table, ['media_id' => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true, 'null' => true]]);
            $this->db->resetDataCache();
            $this->db->query('CREATE INDEX ' . $index . ' ON ' . $this->db->prefixTable($table) . ' (media_id)');
        }
    }

    public function down()
    {
        foreach (self::REF_TABLES as $table => $index) {
            if ($this->db->tableExists($table) && $this->db->fieldExists('media_id', $table)) {
                $this->db->query('DROP INDEX IF EXISTS ' . $index);
                $this->forge->dropColumn($table, 'media_id');
            }
        }
        $this->forge->dropTable('media_assets', true);
    }
}
