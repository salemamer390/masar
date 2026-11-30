<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Invite-only signup.
 *
 * - platform_settings: small key/value store for owner-controlled switches
 *   (the invite-only mode and the default signup allowance).
 * - invites: one row per code. Each company account owns exactly one personal
 *   code (company_id set, unique); owner-generated platform codes have a null
 *   company_id. A code admits at most max_uses signups.
 * - companies.invite_quota: how many signups that company's own code admits.
 * - companies.invited_by_invite_id: which code brought a company in.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('platform_settings')) {
            Schema::create('platform_settings', function (Blueprint $table): void {
                $table->id();
                $table->string('key', 100)->unique();
                $table->text('value')->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('invites')) {
            Schema::create('invites', function (Blueprint $table): void {
                $table->id();
                $table->string('code', 40)->unique();
                // The company account that owns this code (null = owner code).
                // Unique: one personal code per company. MySQL allows many nulls.
                $table->unsignedBigInteger('company_id')->nullable()->unique();
                $table->unsignedBigInteger('created_by_user_id')->nullable()->index();
                $table->string('note', 190)->nullable();
                $table->string('email', 190)->nullable();
                $table->unsignedSmallInteger('max_uses')->default(1);
                $table->unsignedSmallInteger('uses')->default(0);
                $table->timestamp('expires_at')->nullable();
                $table->timestamp('revoked_at')->nullable();
                $table->timestamp('last_used_at')->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasColumn('companies', 'invite_quota')) {
            Schema::table('companies', function (Blueprint $table): void {
                $table->unsignedSmallInteger('invite_quota')->default(10)->after('status');
            });
        }

        if (! Schema::hasColumn('companies', 'invited_by_invite_id')) {
            Schema::table('companies', function (Blueprint $table): void {
                $table->unsignedBigInteger('invited_by_invite_id')->nullable()->index()->after('invite_quota');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('companies', 'invited_by_invite_id')) {
            Schema::table('companies', function (Blueprint $table): void {
                $table->dropColumn('invited_by_invite_id');
            });
        }

        if (Schema::hasColumn('companies', 'invite_quota')) {
            Schema::table('companies', function (Blueprint $table): void {
                $table->dropColumn('invite_quota');
            });
        }

        Schema::dropIfExists('invites');
        Schema::dropIfExists('platform_settings');
    }
};
