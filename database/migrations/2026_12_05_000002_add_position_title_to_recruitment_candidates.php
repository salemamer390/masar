<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The position a candidate applied for, as written in the sheet or file.
 *
 * It is plain text on the candidate card, so an import never has to create a
 * job in the jobs page just to show what the person applied for. When the text
 * matches an existing job title the import also links that job; the text stays
 * either way.
 *
 * Only adds one nullable column. Re-running is safe.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('recruitment_candidates') && ! Schema::hasColumn('recruitment_candidates', 'position_title')) {
            Schema::table('recruitment_candidates', function (Blueprint $table): void {
                $table->string('position_title', 150)->nullable()->after('full_name');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('recruitment_candidates') && Schema::hasColumn('recruitment_candidates', 'position_title')) {
            Schema::table('recruitment_candidates', function (Blueprint $table): void {
                $table->dropColumn('position_title');
            });
        }
    }
};
