<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

class CreateActiveSessions extends Migration
{
    public function up(): void
    {
        $this->forge->addField([
            'token'            => ['type' => 'CHAR', 'constraint' => 64],
            'person_id'        => ['type' => 'INT'],
            'signed_in_at'     => ['type' => 'INT'],
            'last_activity_at' => ['type' => 'INT'],
        ]);
        $this->forge->addKey('token', true);
        $this->forge->addKey('last_activity_at');
        $this->forge->createTable('active_sessions');

        $this->forge->addField(['person_id' => ['type' => 'INT']]);
        $this->forge->addKey('person_id', true);
        $this->forge->createTable('active_user_grants');

        $admins = [];

        foreach ($this->db->table('employees')->where('deleted', 0)->get()->getResult() as $row) {
            $grantedModules = array_column($this->db->table('grants')
                ->select('permission_id')->where('person_id', $row->person_id)
                ->whereIn('permission_id', ADMIN_MODULES)->get()->getResultArray(), 'permission_id');
            if ((int) $row->person_id === 1 || array_diff(ADMIN_MODULES, $grantedModules) === []) {
                $admins[] = (int) $row->person_id;
            }
        }

        foreach ($admins as $personId) {
            $this->db->table('active_user_grants')->insert(['person_id' => $personId]);
        }
    }

    public function down(): void
    {
        $this->forge->dropTable('active_user_grants', true);
        $this->forge->dropTable('active_sessions', true);
    }
}
