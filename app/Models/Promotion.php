<?php

namespace App\Models;

use CodeIgniter\Model;

class Promotion extends Model
{
    protected $table         = 'promotions';
    protected $primaryKey    = 'id';
    protected $allowedFields = ['name', 'percent', 'starts_on', 'ends_on', 'active', 'created_by', 'created_at'];

    public function createWithTargets(string $name, string $percent, ?string $startsOn, ?string $endsOn, string $targetType, array $targets, int $employeeId): bool
    {
        $this->db->transStart();
        $this->insert([
            'name'       => $name,
            'percent'    => $percent,
            'starts_on'  => $startsOn,
            'ends_on'    => $endsOn,
            'active'     => 1,
            'created_by' => $employeeId,
            'created_at' => date('Y-m-d H:i:s'),
        ]);
        $promotionId  = $this->getInsertID();
        $targetTable  = $targetType === 'items' ? 'promotion_items' : 'promotion_categories';
        $targetColumn = $targetType === 'items' ? 'item_id' : 'category';
        $rows         = [];

        foreach ($targets as $target) {
            $rows[] = ['promotion_id' => $promotionId, $targetColumn => $target];
        }
        $this->db->table($targetTable)->insertBatch($rows);
        $this->db->transComplete();

        return $this->db->transStatus();
    }

    public function findPercent(int $itemId, string $category, string $date): ?string
    {
        foreach ([['promotion_items', 'item_id', $itemId], ['promotion_categories', 'category', $category]] as [$table, $column, $value]) {
            $result = $this->db->table('promotions p')
                ->select('p.percent')
                ->join($table . ' target', 'target.promotion_id = p.id')
                ->where('target.' . $column, $value)
                ->where('p.active', 1)
                ->groupStart()->where('p.starts_on', null)->orWhere('p.starts_on <=', $date)->groupEnd()
                ->groupStart()->where('p.ends_on', null)->orWhere('p.ends_on >=', $date)->groupEnd()
                ->orderBy('p.percent', 'DESC')
                ->limit(1)->get()->getRowArray();

            if ($result !== null) {
                return (string) $result['percent'];
            }
        }

        return null;
    }
}
