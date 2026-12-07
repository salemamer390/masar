<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Keep a request's phone number and request time on the invite itself.
 *
 * An invite code created from «اطلب دعوة الآن» used to read the phone and the
 * request time from the invite_requests row. Deleting that row from the owner
 * panel left the code with the email only. These two nullable columns copy the
 * details onto the invite, so they stay after the request is deleted.
 *
 * Adds two nullable columns and copies what is already there. Re-running is
 * safe.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('invites')) {
            return;
        }

        if (! Schema::hasColumn('invites', 'phone')) {
            Schema::table('invites', function (Blueprint $table): void {
                $table->string('phone', 30)->nullable()->after('email');
            });
        }

        if (! Schema::hasColumn('invites', 'requested_at')) {
            Schema::table('invites', function (Blueprint $table): void {
                $table->timestamp('requested_at')->nullable()->after('phone');
            });
        }

        // Codes created before this update read their details from the request
        // row. Copy them across so they survive the request being deleted too.
        if (Schema::hasTable('invite_requests') && Schema::hasColumn('invite_requests', 'invite_id')) {
            DB::statement(
                'UPDATE invites i JOIN invite_requests r ON r.invite_id = i.id '
                .'SET i.phone = COALESCE(i.phone, r.phone), i.requested_at = COALESCE(i.requested_at, r.created_at) '
                .'WHERE i.phone IS NULL OR i.requested_at IS NULL'
            );
        }
    }

    public function down(): void
    {
        if (! Schema::hasTable('invites')) {
            return;
        }

        if (Schema::hasColumn('invites', 'requested_at')) {
            Schema::table('invites', function (Blueprint $table): void {
                $table->dropColumn('requested_at');
            });
        }

        if (Schema::hasColumn('invites', 'phone')) {
            Schema::table('invites', function (Blueprint $table): void {
                $table->dropColumn('phone');
            });
        }
    }
};
