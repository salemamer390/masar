<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('attendance', function (Blueprint $table) {
            foreach (['punch_in', 'punch_out'] as $p) {
                if (!Schema::hasColumn('attendance', $p.'_lat')) {
                    $table->decimal($p.'_lat', 10, 7)->nullable();
                    $table->decimal($p.'_lng', 10, 7)->nullable();
                    $table->unsignedInteger($p.'_accuracy_m')->nullable();
                    $table->unsignedInteger($p.'_distance_m')->nullable();
                }
            }
        });
    }

    public function down(): void
    {
        Schema::table('attendance', function (Blueprint $table) {
            foreach (['punch_in', 'punch_out'] as $p) {
                foreach (['_lat', '_lng', '_accuracy_m', '_distance_m'] as $s) {
                    if (Schema::hasColumn('attendance', $p.$s)) $table->dropColumn($p.$s);
                }
            }
        });
    }
};
