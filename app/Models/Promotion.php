<?php

namespace App\Models;

use CodeIgniter\Model;

class Promotion extends Model
{
    protected $table         = 'promotions';
    protected $primaryKey    = 'id';
    protected $allowedFields = ['name', 'percent', 'starts_on', 'ends_on', 'active', 'created_by', 'created_at'];

    public function getTargets(int $promotionId): array
    {
        $categories = $this->db->table('promotion_categories')
            ->select('category')->where('promotion_id', $promotionId)->orderBy('category')->get()->getResultArray();
        $itemTargets = $this->db->table('promotion_items')
            ->select('item_id')->where('promotion_id', $promotionId)->get()->getResultArray();
        $categories = array_column($categories, 'category');
        $itemIds    = array_column($itemTargets, 'item_id');
        $items      = [];
        if ($categories !== [] || $itemIds !== []) {
            $builder = $this->db->table('items')->select('item_id, name, category, item_number, unit_price')
                ->where('deleted', 0);
            if ($categories !== []) {
                $builder->whereIn('category', $categories);
            } else {
                $builder->whereIn('item_id', $itemIds);
            }
            $items = $builder->orderBy('name')->get()->getResultArray();
        }

        return ['categories' => $categories, 'items' => $items, 'itemIds' => $itemIds];
    }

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
        $this->insertTargets((int) $this->getInsertID(), $targetType, $targets);
        $this->db->transComplete();

        return $this->db->transStatus();
    }

    public function updateWithTargets(int $id, string $name, string $percent, ?string $startsOn, ?string $endsOn, string $targetType, array $targets): bool
    {
        $this->db->transStart();
        $this->update($id, [
            'name'      => $name,
            'percent'   => $percent,
            'starts_on' => $startsOn,
            'ends_on'   => $endsOn,
        ]);
        $this->db->table('promotion_items')->where('promotion_id', $id)->delete();
        $this->db->table('promotion_categories')->where('promotion_id', $id)->delete();
        $this->insertTargets($id, $targetType, $targets);
        $this->db->transComplete();

        return $this->db->transStatus();
    }

    private function insertTargets(int $promotionId, string $targetType, array $targets): void
    {
        $targetTable  = $targetType === 'items' ? 'promotion_items' : 'promotion_categories';
        $targetColumn = $targetType === 'items' ? 'item_id' : 'category';
        $rows         = [];

        foreach ($targets as $target) {
            $rows[] = ['promotion_id' => $promotionId, $targetColumn => $target];
        }
        $this->db->table($targetTable)->insertBatch($rows);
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
