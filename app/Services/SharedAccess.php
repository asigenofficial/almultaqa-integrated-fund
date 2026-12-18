<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\DB;

class SharedAccess
{
    public const PERMISSIONS = ['news.view', 'news.create', 'news.edit', 'news.delete', 'news.media_upload', 'cms.manage', 'donations.view', 'donations.manage'];

    public const ADMIN_ROLES = ['super_admin', 'family_admin', 'moderator'];

    public function isAdmin(User $user): bool
    {
        return in_array($user->role, self::ADMIN_ROLES, true);
    }

    public function permissions(User $user): array
    {
        if (! $this->isAdmin($user)) {
            return [];
        }
        if ($user->role === 'super_admin') {
            return self::PERMISSIONS;
        }

        return DB::table('user_permissions')->where('user_id', $user->id)->whereIn('permission_code', self::PERMISSIONS)->pluck('permission_code')->all();
    }

    public function allows(User $user, string ...$permissions): bool
    {
        return count(array_intersect($permissions, $this->permissions($user))) > 0;
    }

    public function require(User $user, string ...$permissions): void
    {
        abort_unless($this->allows($user, ...$permissions), 403, 'لا تملك صلاحية تنفيذ هذا الإجراء.');
    }

    public function global(User $user): void
    {
        abort_if($user->role === 'branch_admin', 403, 'هذه اللوحة مخصصة لإدارة الصندوق.');
    }

    public function profile(User $user): array
    {
        return ['id' => $user->id, 'name' => $user->name, 'email' => $user->email, 'role' => $user->role, 'is_admin' => $this->isAdmin($user), 'permissions' => $this->permissions($user), 'portal_url' => config('shared.portal_url')];
    }
}
