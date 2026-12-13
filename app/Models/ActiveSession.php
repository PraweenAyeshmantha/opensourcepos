<?php

namespace App\Models;

use CodeIgniter\Model;

class ActiveSession extends Model
{
    protected $table            = 'active_sessions';
    protected $primaryKey       = 'token';
    protected $useAutoIncrement = false;
    protected $allowedFields    = ['token', 'person_id', 'signed_in_at', 'last_activity_at'];

    public function touchSession(int $personId): void
    {
        $session = session();
        $now     = time();
        $token   = $session->get('active_session_token');
        if (! is_string($token)) {
            $token = bin2hex(random_bytes(32));
            $this->insert(['token' => $token, 'person_id' => $personId, 'signed_in_at' => $now, 'last_activity_at' => $now]);
            $session->set('active_session_token', $token);
            $session->set('active_session_updated', $now);
        } elseif ($now - (int) $session->get('active_session_updated') >= 60) {
            $this->where('token', $token)->where('person_id', $personId)->set('last_activity_at', $now)->update();
            $session->set('active_session_updated', $now);
        }
    }

    public function endSession(): void
    {
        $token = session()->get('active_session_token');
        if (is_string($token)) {
            $this->where('token', $token)->delete();
        }
    }

    public function currentSessions(): array
    {
        $expiration = config('Session')->expiration;
        $cutoff     = time() - ($expiration > 0 ? $expiration : (int) ini_get('session.gc_maxlifetime')) - 60;
        $this->where('last_activity_at <', $cutoff)->delete();

        return $this->db->table('active_sessions AS active')
            ->select('active.person_id, active.signed_in_at, active.last_activity_at, employees.username, people.first_name, people.last_name')
            ->join('employees', 'employees.person_id = active.person_id')
            ->join('people', 'people.person_id = active.person_id')
            ->where('employees.deleted', 0)
            ->where('active.last_activity_at >=', $cutoff)
            ->orderBy('active.last_activity_at', 'DESC')->get()->getResultArray();
    }
}
