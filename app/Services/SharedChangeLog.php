<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\DB;

class SharedChangeLog
{
    public function record(User $actor, string $action, string $entity, int|string $id): void
    {
        DB::table('security_audit_logs')->insert(['actor_id' => $actor->id, 'actor_name' => $actor->name, 'actor_role' => $actor->role, 'ip_address' => request()->ip() ?? '', 'action' => 'management.'.$action, 'target_type' => $entity, 'target_id' => (string) $id, 'status' => 'success', 'details' => 'إجراء من لوحة إدارة الأسرة والصندوق', 'created_at' => now('UTC')->format('Y-m-d H:i:s')]);
    }
}
