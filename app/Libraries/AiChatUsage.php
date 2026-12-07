<?php

namespace App\Libraries;

use CodeIgniter\Database\BaseConnection;
use RuntimeException;
use Throwable;

class AiChatUsage
{
    public function __construct(private BaseConnection $db)
    {
    }

    public function reserve(int $personId, int $userLimit, int $storeLimit): ?int
    {
        if ($personId < 1) {
            throw new RuntimeException('Invalid employee.');
        }
        $date = date('Y-m-d');
        $table = $this->db->protectIdentifiers($this->db->prefixTable('ai_chat_daily_usage'));
        $this->db->transBegin();
        try {
            foreach ([0, $personId] as $id) {
                $this->db->query("INSERT IGNORE INTO {$table} (usage_date, person_id, requests) VALUES (?, ?, 0)", [$date, $id]);
            }
            $rows = $this->db->query("SELECT person_id, requests FROM {$table} WHERE usage_date = ? AND person_id IN (?, ?) ORDER BY person_id FOR UPDATE", [$date, 0, $personId])->getResultArray();
            $counts = array_column($rows, 'requests', 'person_id');
            if ((int) ($counts[0] ?? 0) >= $storeLimit || (int) ($counts[$personId] ?? 0) >= $userLimit) {
                $this->db->transRollback();
                return null;
            }
            $this->db->query("UPDATE {$table} SET requests = requests + 1 WHERE usage_date = ? AND person_id IN (?, ?)", [$date, 0, $personId]);
            $this->db->table('ai_chat_requests')->insert(['person_id' => $personId, 'created_at' => date('Y-m-d H:i:s')]);
            $id = (int) $this->db->insertID();
            if ($this->db->transStatus() === false || ! $this->db->transCommit()) {
                throw new RuntimeException('Unable to record AI usage.');
            }
            return $id;
        } catch (Throwable $exception) {
            $this->db->transRollback();
            throw $exception;
        }
    }

    public function recordTokens(int $id, ?int $inputTokens, ?int $outputTokens): void
    {
        $this->db->table('ai_chat_requests')->where('id', $id)->update(['input_tokens' => $inputTokens, 'output_tokens' => $outputTokens]);
    }

    public function rate(int $id, int $personId, int $rating): bool
    {
        $builder = $this->db->table('ai_chat_requests');
        if (! $builder->where(['id' => $id, 'person_id' => $personId])->countAllResults()) {
            return false;
        }
        return $builder->where(['id' => $id, 'person_id' => $personId])->update(['rating' => $rating]);
    }
}
