<?php

namespace App\Models;

use CodeIgniter\Model;

/**
 * The computers that may sell offline. The browser holds the token; only its hash is kept here.
 */
class OfflineDevice extends Model
{
    protected $table      = 'offline_devices';
    protected $primaryKey = 'device_id';

    /**
     * @return array{device_id: int, code: string, token: string} the token is shown once and cannot be read again
     */
    public function register(string $name, int $employeeId): array
    {
        $token = bin2hex(random_bytes(32));

        $this->db->transStart();
        $this->db->table($this->table)->insert([
            'name'        => mb_substr($name, 0, 100),
            'token_hash'  => hash('sha256', $token),
            'signing_key' => bin2hex(random_bytes(32)),
            'created_by'  => $employeeId,
            'created_at'  => date('Y-m-d H:i:s'),
        ]);
        $deviceId = (int) $this->db->insertID();
        // Device numbers are never used again, so neither are the receipt numbers that start with them.
        $code = 'T' . $deviceId;
        $this->db->table($this->table)->update(['code' => $code], ['device_id' => $deviceId]);
        $this->db->transComplete();

        return ['device_id' => $deviceId, 'code' => $code, 'token' => $token];
    }

    /**
     * Also finds a removed computer, because the sales it still holds were paid for.
     */
    public function findByToken(string $token): ?object
    {
        return $this->db->table($this->table)->where('token_hash', hash('sha256', $token))->get()->getRow();
    }

    /**
     * @return list<object>
     */
    public function active(): array
    {
        return $this->db->table($this->table)->select('device_id, name, code, created_at, ready_at')->where('removed_at', null)->orderBy('device_id')->get()->getResult();
    }

    public function findByCode(string $code): ?object
    {
        return $this->db->table($this->table)->where('code', $code)->get()->getRow();
    }

    /**
     * Notes that the computer has just received the prices.
     */
    public function markReady(int $deviceId): void
    {
        $this->db->table($this->table)->update(['ready_at' => date('Y-m-d H:i:s')], ['device_id' => $deviceId]);
    }

    public function remove(int $deviceId): void
    {
        $this->db->table($this->table)->where('removed_at', null)->update(['removed_at' => date('Y-m-d H:i:s')], ['device_id' => $deviceId]);
    }
}
