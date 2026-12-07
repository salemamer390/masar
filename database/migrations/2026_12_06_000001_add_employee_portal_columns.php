<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Employee self-service portal.
 *
 * - users.username: employees sign in with a username HR types, never an email.
 * - users.email becomes optional: an employee without a registered email is a
 *   normal case, not an error.
 * - companies.employee_portal_enabled: the company-level switch that turns the
 *   employee page on or off for the whole company.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('users', 'username')) {
            Schema::table('users', function (Blueprint $table) {
                $table->string('username', 60)->nullable()->unique()->after('name');
            });
        }

        // The email column must accept NULL: an employee without a registered
        // email is a supported case, not an error.
        try {
            Schema::table('users', fn (Blueprint $table) => $table->dropUnique(['email']));
        } catch (\Throwable) {
            // Older databases never created the unique index; nothing to drop.
        }
        Schema::table('users', fn (Blueprint $table) => $table->string('email', 190)->nullable()->change());
        $emailIndexes = collect(Schema::getIndexes('users'))->pluck('name');
        if (!$emailIndexes->contains('users_email_unique')) {
            Schema::table('users', fn (Blueprint $table) => $table->unique('email'));
        }

        if (!Schema::hasColumn('companies', 'employee_portal_enabled')) {
            Schema::table('companies', function (Blueprint $table) {
                $table->boolean('employee_portal_enabled')->default(false)->after('status');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('companies', 'employee_portal_enabled')) {
            Schema::table('companies', function (Blueprint $table) {
                $table->dropColumn('employee_portal_enabled');
            });
        }

        if (Schema::hasColumn('users', 'username')) {
            Schema::table('users', function (Blueprint $table) {
                $table->dropUnique(['username']);
                $table->dropColumn('username');
            });
        }
    }
};
