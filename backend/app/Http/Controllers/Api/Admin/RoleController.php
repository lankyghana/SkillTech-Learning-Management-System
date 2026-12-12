<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\RoleGrants;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

/**
 * The roles of the platform and what each one holds (#31): the permissions attached to it, the
 * roles it may give to others, and how many accounts have it. Read only. The permissions are fixed
 * in config/rbac.php and checked by RbacMatrixTest, so a change to them is reviewed and tested
 * before it is deployed; this shows what is in force, and it cannot disagree with it.
 */
class RoleController extends Controller
{
    public function index(): JsonResponse
    {
        $roles = array_values((array) config('rbac.roles'));
        $permissions = (array) config('rbac.permissions');
        $rank = (array) config('rbac.role_rank');

        $counts = DB::table('users')->selectRaw('role, COUNT(*) as total, SUM(CASE WHEN status = ? THEN 1 ELSE 0 END) as active', ['active'])
            ->groupBy('role')->get()->keyBy('role');

        $data = array_map(fn (string $role) => [
            'role' => $role,
            'rank' => (int) ($rank[$role] ?? 0),
            'permissions' => collect($permissions)
                ->filter(fn ($allowed) => in_array($role, $allowed, true))
                ->keys()->sort()->values()->all(),
            'can_grant' => RoleGrants::grantableBy($role),
            'users' => [
                'total' => (int) ($counts[$role]->total ?? 0),
                'active' => (int) ($counts[$role]->active ?? 0),
            ],
        ], $roles);

        usort($data, fn (array $a, array $b) => $a['rank'] <=> $b['rank']);

        return response()->json(['data' => $data]);
    }
}
