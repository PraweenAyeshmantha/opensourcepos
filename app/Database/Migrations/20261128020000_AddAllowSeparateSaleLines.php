<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

class AddAllowSeparateSaleLines extends Migration
{
    public function up(): void
    {
        $this->forge->addColumn('items', [
            'allow_separate_sale_lines' => ['type' => 'TINYINT', 'constraint' => 1, 'null' => false, 'default' => 0],
        ]);
    }

    public function down(): void
    {
        $this->forge->dropColumn('items', 'allow_separate_sale_lines');
    }
}
