<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

class CreateAiChatUsage extends Migration
{
    public function up(): void
    {
        $this->forge->addField([
            'usage_date' => ['type' => 'DATE'],
            'person_id'  => ['type' => 'INT'],
            'requests'   => ['type' => 'INT', 'unsigned' => true, 'default' => 0],
        ]);
        $this->forge->addKey(['usage_date', 'person_id'], true);
        $this->forge->createTable('ai_chat_daily_usage');

        $this->forge->addField([
            'id'            => ['type' => 'INT', 'unsigned' => true, 'auto_increment' => true],
            'person_id'     => ['type' => 'INT'],
            'created_at'    => ['type' => 'DATETIME'],
            'input_tokens'  => ['type' => 'INT', 'unsigned' => true, 'null' => true],
            'output_tokens' => ['type' => 'INT', 'unsigned' => true, 'null' => true],
            'rating'        => ['type' => 'SMALLINT', 'null' => true],
        ]);
        $this->forge->addKey('id', true);
        $this->forge->addKey('created_at');
        $this->forge->createTable('ai_chat_requests');
    }

    public function down(): void
    {
        $this->forge->dropTable('ai_chat_requests', true);
        $this->forge->dropTable('ai_chat_daily_usage', true);
    }
}
