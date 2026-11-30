<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Invite-only signup.
 *
 * - platform_settings: small key/value store for owner-controlled switches
 *   (the invite-only mode and the default invite quota for new accounts).
 * - invites: one row per invite code. A code belongs either to the platform
 *   (owner-generated, company_id null) or to a company account that shares it.
 * - companies.invite_quota: how many invites an account may hand out. Existing
 *   companies get the same default so they can invite people too.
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
                // The company account that owns this invite (null = platform code).
                $table->unsignedBigInteger('company_id')->nullable()->index();
                // The company that was created with this invite, once accepted.
                $table->unsignedBigInteger('accepted_company_id')->nullable()->index();
                $table->unsignedBigInteger('created_by_user_id')->nullable()->index();
                $table->string('note', 190)->nullable();
                $table->string('email', 190)->nullable();
                $table->unsignedSmallInteger('max_uses')->default(1);
                $table->unsignedSmallInteger('uses')->default(0);
                $table->timestamp('expires_at')->nullable();
                $table->timestamp('revoked_at')->nullable();
                $table->timestamp('last_used_at')->nullable();
                $table->timestamps();

                $table->index(['company_id', 'revoked_at']);
            });
        }

        if (! Schema::hasColumn('companies', 'invite_quota')) {
            Schema::table('companies', function (Blueprint $table): void {
                $table->unsignedSmallInteger('invite_quota')->default(10)->after('status');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('companies', 'invite_quota')) {
            Schema::table('companies', function (Blueprint $table): void {
                $table->dropColumn('invite_quota');
            });
        }

        Schema::dropIfExists('invites');
        Schema::dropIfExists('platform_settings');
    }
};
