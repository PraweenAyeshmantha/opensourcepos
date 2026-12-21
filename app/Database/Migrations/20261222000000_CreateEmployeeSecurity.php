<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

class CreateEmployeeSecurity extends Migration
{
    public function up(): void
    {
        $number = ['type' => 'INT', 'default' => 0];
        $this->forge->addField([
            'person_id' => ['type' => 'INT'],
            'prompt'    => $number,
            'revision'  => $number,
            'last_step' => $number,
            'sent_at'   => $number,
            'secret'    => ['type' => 'TEXT', 'null' => true],
            'email'     => ['type' => 'VARCHAR', 'constraint' => 254, 'null' => true],
            'recovery'  => ['type' => 'TEXT', 'null' => true],
        ]);
        $this->forge->addKey('person_id', true);
        $this->forge->createTable('employee_security');

        $this->forge->addField([
            'id'         => ['type' => 'BIGINT', 'auto_increment' => true],
            'person_id'  => ['type' => 'INT'],
            'actor'      => ['type' => 'INT'],
            'event'      => ['type' => 'VARCHAR', 'constraint' => 48],
            'created_at' => ['type' => 'DATETIME'],
        ]);
        $this->forge->addKey('id', true);
        $this->forge->addKey(['person_id', 'created_at']);
        $this->forge->createTable('security_events');

        // Only grandfather accounts when upgrading an existing store.
        if (! class_exists(Migration_Initial_Schema::class, false) || ! Migration_Initial_Schema::$freshInstall) {
            $this->db->query('INSERT INTO ' . $this->db->prefixTable('employee_security')
                . ' (person_id) SELECT person_id FROM ' . $this->db->prefixTable('employees'));
        }
    }

    public function down(): void
    {
        $this->forge->dropTable('security_events', true);
        $this->forge->dropTable('employee_security', true);
    }
}
