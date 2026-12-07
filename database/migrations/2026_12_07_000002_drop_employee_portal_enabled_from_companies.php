<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The employee portal is always on: an employee with an account signs in at any
 * time, and there is no company-level switch to turn the page off. The column
 * that backed that switch is dropped, so no orphaned setting is left behind.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('companies', 'employee_portal_enabled')) {
            Schema::table('companies', function (Blueprint $table) {
                $table->dropColumn('employee_portal_enabled');
            });
        }
    }

    public function down(): void
    {
        if (!Schema::hasColumn('companies', 'employee_portal_enabled')) {
            Schema::table('companies', function (Blueprint $table) {
                $table->boolean('employee_portal_enabled')->default(false)->after('status');
            });
        }
    }
};
