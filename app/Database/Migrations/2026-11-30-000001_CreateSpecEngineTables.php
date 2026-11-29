<?php

declare(strict_types=1);

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Spec schema engine v2 (additive): product_types, spec_fields, spec_options.
 * Nothing existing is touched. down() drops only these three tables.
 */
class CreateSpecEngineTables extends Migration
{
    public function up()
    {
        if (!$this->db->tableExists('product_types')) {
            $this->forge->addField([
                'id'          => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true, 'auto_increment' => true],
                'category_id' => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true],
                'key'         => ['type' => 'VARCHAR', 'constraint' => 40],
                'label_ar'    => ['type' => 'VARCHAR', 'constraint' => 80],
                'icon'        => ['type' => 'VARCHAR', 'constraint' => 40, 'null' => true],
                'sort'        => ['type' => 'INT', 'constraint' => 11, 'default' => 0],
                'is_active'   => ['type' => 'TINYINT', 'constraint' => 1, 'default' => 1],
                'created_at'  => ['type' => 'DATETIME', 'null' => true],
                'updated_at'  => ['type' => 'DATETIME', 'null' => true],
            ]);
            $this->forge->addKey('id', true);
            $this->forge->addUniqueKey(['category_id', 'key']);
            $this->forge->createTable('product_types');
        }

        if (!$this->db->tableExists('spec_fields')) {
            $this->forge->addField([
                'id'              => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true, 'auto_increment' => true],
                'category_id'     => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true],
                'product_type_id' => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true, 'null' => true],
                'key'             => ['type' => 'VARCHAR', 'constraint' => 40],
                'label_ar'        => ['type' => 'VARCHAR', 'constraint' => 120],
                'type'            => ['type' => 'VARCHAR', 'constraint' => 20], // App\Enums\SpecFieldType
                'unit'            => ['type' => 'VARCHAR', 'constraint' => 20, 'null' => true],
                'group_key'       => ['type' => 'VARCHAR', 'constraint' => 30, 'default' => 'extra'],
                'required'        => ['type' => 'TINYINT', 'constraint' => 1, 'default' => 0],
                'filterable'      => ['type' => 'TINYINT', 'constraint' => 1, 'default' => 0],
                'searchable'      => ['type' => 'TINYINT', 'constraint' => 1, 'default' => 0],
                'show_on_card'    => ['type' => 'TINYINT', 'constraint' => 1, 'default' => 0],
                'sort'            => ['type' => 'INT', 'constraint' => 11, 'default' => 0],
                'help_ar'         => ['type' => 'VARCHAR', 'constraint' => 255, 'null' => true],
                'allow_other'     => ['type' => 'TINYINT', 'constraint' => 1, 'default' => 0],
                'is_active'       => ['type' => 'TINYINT', 'constraint' => 1, 'default' => 1],
                // engine extras (needed for number ranges, private fields and conditional fields)
                'is_private'      => ['type' => 'TINYINT', 'constraint' => 1, 'default' => 0],
                'min_value'       => ['type' => 'DOUBLE', 'null' => true],
                'max_value'       => ['type' => 'DOUBLE', 'null' => true],
                'max_length'      => ['type' => 'INT', 'constraint' => 11, 'null' => true],
                'visible_when'    => ['type' => 'TEXT', 'null' => true], // JSON {"field":"gpu_kind","in":["dedicated"]}
                'created_at'      => ['type' => 'DATETIME', 'null' => true],
                'updated_at'      => ['type' => 'DATETIME', 'null' => true],
            ]);
            $this->forge->addKey('id', true);
            $this->forge->addKey(['category_id', 'product_type_id', 'sort']);
            // (category, type, key) uniqueness with a NULL type is enforced in SpecCatalogService.
            $this->forge->addKey(['category_id', 'key']);
            $this->forge->createTable('spec_fields');
        }

        if (!$this->db->tableExists('spec_options')) {
            $this->forge->addField([
                'id'        => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true, 'auto_increment' => true],
                'field_id'  => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true],
                'value'     => ['type' => 'VARCHAR', 'constraint' => 60],
                'label_ar'  => ['type' => 'VARCHAR', 'constraint' => 120],
                'sort'      => ['type' => 'INT', 'constraint' => 11, 'default' => 0],
                'is_active' => ['type' => 'TINYINT', 'constraint' => 1, 'default' => 1],
                'is_custom' => ['type' => 'TINYINT', 'constraint' => 1, 'default' => 0],
                'created_at' => ['type' => 'DATETIME', 'null' => true],
                'updated_at' => ['type' => 'DATETIME', 'null' => true],
            ]);
            $this->forge->addKey('id', true);
            $this->forge->addUniqueKey(['field_id', 'value']);
            $this->forge->createTable('spec_options');
        }
    }

    public function down()
    {
        $this->forge->dropTable('spec_options', true);
        $this->forge->dropTable('spec_fields', true);
        $this->forge->dropTable('product_types', true);
    }
}
