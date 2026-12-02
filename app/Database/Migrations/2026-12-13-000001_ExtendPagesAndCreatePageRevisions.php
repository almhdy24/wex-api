<?php

declare(strict_types=1);

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Admin-editable store pages (privacy, terms, returns, delivery, contact, faq, delete-account, about).
 *  pages: + effective_date (DATE), title_en / body_en (optional English text, served with ?lang=en),
 *         seeded_hash (sha256 of the seeded text), edited_at (first admin edit; the seeder never touches an edited page);
 *         body widened to MEDIUMTEXT on MySQL (60000 Arabic characters do not fit in TEXT).
 *  page_revisions: the last 10 previous versions of each page (undo for a bad edit).
 * Additive and idempotent; down() drops what it added (the body type is left wide: narrowing could truncate text).
 */
class ExtendPagesAndCreatePageRevisions extends Migration
{
    private const COLUMNS = ['effective_date', 'title_en', 'body_en', 'seeded_hash', 'edited_at'];

    public function up()
    {
        if ($this->db->tableExists('pages')) {
            $add = [];
            $def = [
                'effective_date' => ['type' => 'DATE', 'null' => true],
                'title_en'       => ['type' => 'VARCHAR', 'constraint' => 255, 'null' => true],
                'body_en'        => ['type' => $this->db->DBDriver === 'MySQLi' ? 'MEDIUMTEXT' : 'TEXT', 'null' => true],
                'seeded_hash'    => ['type' => 'VARCHAR', 'constraint' => 64, 'null' => true],
                'edited_at'      => ['type' => 'DATETIME', 'null' => true],
            ];
            foreach ($def as $name => $spec) {
                if (!$this->db->fieldExists($name, 'pages')) {
                    $add[$name] = $spec;
                }
            }
            if ($add !== []) {
                $this->forge->addColumn('pages', $add);
            }
            if ($this->db->DBDriver === 'MySQLi') {
                $this->forge->modifyColumn('pages', ['body' => ['type' => 'MEDIUMTEXT', 'null' => false]]);
            }
        }

        if (!$this->db->tableExists('page_revisions')) {
            $this->forge->addField([
                'id'             => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true, 'auto_increment' => true],
                'page_id'        => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true],
                'title'          => ['type' => 'VARCHAR', 'constraint' => 255],
                'body'           => ['type' => $this->db->DBDriver === 'MySQLi' ? 'MEDIUMTEXT' : 'TEXT'],
                'title_en'       => ['type' => 'VARCHAR', 'constraint' => 255, 'null' => true],
                'body_en'        => ['type' => $this->db->DBDriver === 'MySQLi' ? 'MEDIUMTEXT' : 'TEXT', 'null' => true],
                'effective_date' => ['type' => 'DATE', 'null' => true],
                'user_id'        => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true, 'null' => true],
                'created_at'     => ['type' => 'DATETIME'],
            ]);
            $this->forge->addKey('id', true);
            $this->forge->addKey(['page_id', 'id']);
            $this->forge->createTable('page_revisions', true);
        }
    }

    public function down()
    {
        $this->forge->dropTable('page_revisions', true);
        if ($this->db->tableExists('pages')) {
            $drop = array_values(array_filter(self::COLUMNS, fn (string $c): bool => $this->db->fieldExists($c, 'pages')));
            if ($drop !== []) {
                $this->forge->dropColumn('pages', $drop);
            }
        }
    }
}
