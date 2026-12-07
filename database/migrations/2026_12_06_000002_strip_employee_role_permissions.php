<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The employee account has exactly one page (/me) and needs no permission to
 * open it. Leaving dashboard.view / employees.view / attendance.view /
 * leaves.view on the role made the role claim access the account must never
 * have; the portal route guard was the only thing stopping it. The role is now
 * empty on purpose: everything the employee sees is served by the portal itself.
 */
return new class extends Migration
{
    public function up(): void
    {
        $roleIds = DB::table('roles')->where('name', 'employee')->pluck('id');
        if ($roleIds->isNotEmpty()) {
            DB::table('role_permissions')->whereIn('role_id', $roleIds)->delete();
        }
    }

    public function down(): void
    {
        // The previous permission set is intentionally not restored: it granted
        // access to HR screens that the employee account must never open.
    }
};
