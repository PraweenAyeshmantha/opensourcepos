<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

class CreatePromotions extends Migration
{
    public function up(): void
    {
        $this->forge->addField([
            'id'         => ['type' => 'INT', 'unsigned' => true, 'auto_increment' => true],
            'name'       => ['type' => 'VARCHAR', 'constraint' => 150],
            'percent'    => ['type' => 'DECIMAL', 'constraint' => '7,4'],
            'starts_on'  => ['type' => 'DATE', 'null' => true],
            'ends_on'    => ['type' => 'DATE', 'null' => true],
            'active'     => ['type' => 'TINYINT', 'constraint' => 1, 'default' => 1],
            'created_by' => ['type' => 'INT'],
            'created_at' => ['type' => 'DATETIME'],
        ]);
        $this->forge->addKey('id', true);
        $this->forge->createTable('promotions');

        $this->forge->addField([
            'promotion_id' => ['type' => 'INT', 'unsigned' => true],
            'item_id'      => ['type' => 'INT'],
        ]);
        $this->forge->addKey(['promotion_id', 'item_id'], true);
        $this->forge->addKey('item_id');
        $this->forge->createTable('promotion_items');

        $this->forge->addField([
            'promotion_id' => ['type' => 'INT', 'unsigned' => true],
            'category'     => ['type' => 'VARCHAR', 'constraint' => 255],
        ]);
        $this->forge->addKey(['promotion_id', 'category'], true);
        $this->forge->addKey('category');
        $this->forge->createTable('promotion_categories');
    }

    public function down(): void
    {
        $this->forge->dropTable('promotion_categories', true);
        $this->forge->dropTable('promotion_items', true);
        $this->forge->dropTable('promotions', true);
    }
}
