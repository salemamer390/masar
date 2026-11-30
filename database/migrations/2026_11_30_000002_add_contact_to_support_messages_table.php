<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('support_messages')) {
            return;
        }

        if (Schema::hasColumn('support_messages', 'contact')) {
            return;
        }

        Schema::table('support_messages', function (Blueprint $table): void {
            $table->string('contact', 190)->nullable()->after('name');
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('support_messages')) {
            return;
        }

        if (! Schema::hasColumn('support_messages', 'contact')) {
            return;
        }

        Schema::table('support_messages', function (Blueprint $table): void {
            $table->dropColumn('contact');
        });
    }
};
