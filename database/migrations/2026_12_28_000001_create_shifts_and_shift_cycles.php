<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Shifts and shift cycles.
 *
 * A shift is a named working window (start, end, grace). A cycle is an ordered
 * list of shifts with a length in days for each, anchored on a start date and
 * repeating with no end date.
 *
 * The company's existing «أوقات الدوام» becomes the default shift row
 * («الدوام الرسمي»), so a company that never opens the shifts page keeps
 * calculating exactly as before: one shift for everybody.
 *
 * Additive only: nothing is dropped or renamed. Employees keep their legacy
 * shift_start/shift_end override columns; the new shift_id / shift_cycle_id
 * columns are added on top and left null for every existing employee.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('shifts')) {
            Schema::create('shifts', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('company_id')->nullable()->index();
                $table->string('name', 120);
                $table->time('start_time');
                $table->time('end_time');
                // Null means: use the company grace from «أوقات الدوام».
                $table->unsignedSmallInteger('grace_minutes')->nullable();
                $table->boolean('is_default')->default(false);
                $table->unsignedSmallInteger('sort_order')->default(0);
                $table->timestamps();
                $table->index(['company_id', 'is_default'], 'shifts_company_default_index');
            });
        }

        if (!Schema::hasTable('shift_cycles')) {
            Schema::create('shift_cycles', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('company_id')->nullable()->index();
                $table->string('name', 120);
                $table->date('start_date');
                $table->timestamps();
            });
        }

        if (!Schema::hasTable('shift_cycle_shifts')) {
            Schema::create('shift_cycle_shifts', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('shift_cycle_id')->index();
                $table->unsignedBigInteger('shift_id')->index();
                $table->unsignedSmallInteger('position')->default(1);
                $table->unsignedSmallInteger('days')->default(1);
                $table->timestamps();
            });
        }

        if (Schema::hasTable('employees')) {
            Schema::table('employees', function (Blueprint $table): void {
                if (!Schema::hasColumn('employees', 'shift_id')) {
                    $table->unsignedBigInteger('shift_id')->nullable()->index();
                }
                if (!Schema::hasColumn('employees', 'shift_cycle_id')) {
                    $table->unsignedBigInteger('shift_cycle_id')->nullable()->index();
                }
                if (!Schema::hasColumn('employees', 'shift_cycle_start_date')) {
                    $table->date('shift_cycle_start_date')->nullable();
                }
            });
        }

        $this->backfillDefaultShifts();
    }

    /**
     * Every company gets its default shift built from the أوقات الدوام settings
     * it already has. Companies without settings rows get the same defaults the
     * settings page shows (09:00 - 17:00, 15 minutes grace).
     */
    private function backfillDefaultShifts(): void
    {
        if (!Schema::hasTable('shifts') || !Schema::hasTable('companies')) {
            return;
        }

        $companies = DB::table('companies')->pluck('id');
        foreach ($companies as $companyId) {
            $exists = DB::table('shifts')->where('company_id', $companyId)->where('is_default', true)->exists();
            if ($exists) {
                continue;
            }

            $settings = [];
            if (Schema::hasTable('hr_operational_settings')) {
                $rows = DB::table('hr_operational_settings')
                    ->where('company_id', $companyId)
                    ->whereIn('setting_key', ['default_shift_start', 'default_shift_end', 'grace_minutes'])
                    ->pluck('setting_value', 'setting_key');
                $settings = $rows->all();
            }

            $start = $this->clock($settings['default_shift_start'] ?? null, '09:00');
            $end = $this->clock($settings['default_shift_end'] ?? null, '17:00');

            DB::table('shifts')->insert([
                'company_id' => $companyId,
                'name' => 'الدوام الرسمي',
                'start_time' => $start,
                'end_time' => $end,
                'grace_minutes' => null,
                'is_default' => true,
                'sort_order' => 0,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    private function clock($value, string $fallback): string
    {
        $value = is_string($value) ? trim($value) : '';
        return preg_match('/^\d{1,2}:\d{2}(:\d{2})?$/', $value) ? substr($value, 0, 5) : $fallback;
    }

    public function down(): void
    {
        // Additive migration: the new columns and tables are kept on rollback so
        // no shift assignment or cycle definition is ever lost.
    }
};
