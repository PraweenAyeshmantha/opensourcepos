<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

class CreateOfflineSales extends Migration
{
    public function up(): void
    {
        // Every completed sale keeps the ID its register gave it, so sending the same sale again cannot save it twice.
        $this->forge->addColumn('sales', ['sale_uuid' => ['type' => 'CHAR', 'constraint' => 36, 'null' => true]]);
        $this->forge->addUniqueKey('sale_uuid', 'sale_uuid');
        $this->forge->processIndexes('sales');

        $this->forge->addField([
            'device_id'   => ['type' => 'INT', 'auto_increment' => true],
            'name'        => ['type' => 'VARCHAR', 'constraint' => 100],
            'code'        => ['type' => 'VARCHAR', 'constraint' => 12, 'null' => true],
            'token_hash'  => ['type' => 'CHAR', 'constraint' => 64],
            'signing_key' => ['type' => 'CHAR', 'constraint' => 64],
            'created_by'  => ['type' => 'INT'],
            'created_at'  => ['type' => 'DATETIME'],
            'ready_at'    => ['type' => 'DATETIME', 'null' => true],
            'removed_at'  => ['type' => 'DATETIME', 'null' => true],
        ]);
        $this->forge->addKey('device_id', true);
        $this->forge->addUniqueKey('code');
        $this->forge->addUniqueKey('token_hash');
        $this->forge->addForeignKey('created_by', 'employees', 'person_id');
        $this->forge->createTable('offline_devices');

        // sale_id is empty while a sale is held: it arrived, but could not be saved as a sale yet.
        $this->forge->addField([
            'offline_sale_id' => ['type' => 'INT', 'auto_increment' => true],
            'sale_uuid'       => ['type' => 'CHAR', 'constraint' => 36],
            'device_id'       => ['type' => 'INT'],
            'offline_number'  => ['type' => 'VARCHAR', 'constraint' => 24, 'default' => ''],
            'sale_id'         => ['type' => 'INT', 'null' => true],
            'employee_id'     => ['type' => 'INT', 'null' => true],
            'sent_by'         => ['type' => 'INT'],
            'made_at'         => ['type' => 'DATETIME', 'null' => true],
            'received_at'     => ['type' => 'DATETIME'],
            'payload'         => ['type' => 'MEDIUMTEXT'],
            'flags'           => ['type' => 'VARCHAR', 'constraint' => 255, 'default' => ''],
            'held_reason'     => ['type' => 'VARCHAR', 'constraint' => 40, 'null' => true],
            'checked_by'      => ['type' => 'INT', 'null' => true],
            'checked_at'      => ['type' => 'DATETIME', 'null' => true],
        ]);
        $this->forge->addKey('offline_sale_id', true);
        $this->forge->addUniqueKey('sale_uuid');
        // Not unique: a number used twice must not stop a paid sale. It is flagged instead.
        $this->forge->addKey('offline_number');
        $this->forge->addKey('sale_id');
        $this->forge->addForeignKey('device_id', 'offline_devices', 'device_id');
        $this->forge->addForeignKey('employee_id', 'employees', 'person_id');
        $this->forge->addForeignKey('sent_by', 'employees', 'person_id');
        $this->forge->addForeignKey('checked_by', 'employees', 'person_id');
        $this->forge->createTable('offline_sales');
    }

    public function down(): void
    {
        $this->forge->dropTable('offline_sales', true);
        $this->forge->dropTable('offline_devices', true);
        $this->forge->dropColumn('sales', 'sale_uuid');
    }
}
