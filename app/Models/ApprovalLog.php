<?php

namespace App\Models;

use CodeIgniter\Model;

/**
 * Append-only record of manager approvals. There is deliberately no update or delete.
 */
class ApprovalLog extends Model
{
    protected $table         = 'approval_log';
    protected $primaryKey    = 'id';
    protected $returnType    = 'array';
    protected $allowedFields = ['created_at', 'action', 'outcome', 'sale_id', 'requested_by', 'approved_by', 'amount', 'detail', 'reason', 'ip_address'];

    public function record(string $action, string $outcome, int $requestedBy, ?int $approvedBy, string $amount, array $detail, ?string $reason, ?string $ipAddress, ?int $saleId = null): void
    {
        $this->db->table($this->table)->insert([
            'created_at'   => date('Y-m-d H:i:s'),
            'action'       => $action,
            'outcome'      => $outcome,
            'sale_id'      => $saleId,
            'requested_by' => $requestedBy,
            'approved_by'  => $approvedBy,
            'amount'       => $amount,
            'detail'       => json_encode($detail, JSON_THROW_ON_ERROR),
            'reason'       => $reason === null || trim($reason) === '' ? null : mb_substr(trim($reason), 0, 255),
            'ip_address'   => $ipAddress,
        ]);
    }

    /**
     * @return list<array>
     */
    public function getReport(string $startDate, string $endDate): array
    {
        return $this->db->table($this->table . ' log')
            ->select('log.*')
            ->select('requester.first_name AS requester_first, requester.last_name AS requester_last')
            ->select('approver.first_name AS approver_first, approver.last_name AS approver_last')
            ->join('people requester', 'requester.person_id = log.requested_by', 'left')
            ->join('people approver', 'approver.person_id = log.approved_by', 'left')
            ->where('log.created_at >=', $startDate . ' 00:00:00')
            ->where('log.created_at <=', $endDate . ' 23:59:59')
            ->orderBy('log.id', 'DESC')
            ->get()->getResultArray();
    }

    public function getColumns(): array
    {
        return [
            ['created_at' => lang('Approvals.when')],
            ['sale_id' => lang('Approvals.sale')],
            ['action' => lang('Approvals.action')],
            ['outcome' => lang('Approvals.outcome')],
            ['requested_by' => lang('Approvals.requested_by')],
            ['approved_by' => lang('Approvals.approved_by')],
            ['amount' => lang('Approvals.amount')],
            ['detail' => lang('Approvals.detail')],
            ['reason' => lang('Approvals.reason')],
        ];
    }
}
