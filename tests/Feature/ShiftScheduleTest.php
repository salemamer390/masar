<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\Employee;
use App\Models\EmployeeStatus;
use App\Models\Shift;
use App\Models\ShiftCycle;
use App\Models\ShiftCycleShift;
use App\Services\AttendanceMetricsService;
use App\Services\ShiftScheduleService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * The one rule this feature must never break: a company with a single shift
 * calculates exactly as it did before, and a cycle puts the right shift on the
 * right day everywhere (attendance, monthly summary, payroll, employee portal).
 */
class ShiftScheduleTest extends TestCase
{
    use DatabaseTransactions;

    private Company $company;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-12-28 10:00:00', 'Africa/Cairo'));
        EmployeeStatus::firstOrCreate(['name' => 'Active']);
        $this->company = Company::create(['name' => 'Shift Schedule Co', 'slug' => 'shift-schedule-co', 'status' => 'active']);

        foreach ([
            'default_shift_start' => '09:00',
            'default_shift_end' => '17:00',
            'grace_minutes' => '15',
        ] as $key => $value) {
            DB::table('hr_operational_settings')->insert([
                'company_id' => $this->company->id,
                'setting_key' => $key,
                'setting_value' => $value,
                'label' => $key,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function employee(array $attributes = []): Employee
    {
        return Employee::create(array_merge([
            'employee_code' => 'E' . random_int(1000, 9999),
            'full_name' => 'Shift Tester',
            'company_id' => $this->company->id,
            'status_id' => EmployeeStatus::where('name', 'Active')->value('id'),
            'hire_date' => '2025-01-01',
        ], $attributes));
    }

    private function shift(string $name, string $start, string $end, ?int $grace = null): Shift
    {
        return Shift::create([
            'company_id' => $this->company->id,
            'name' => $name,
            'start_time' => $start,
            'end_time' => $end,
            'grace_minutes' => $grace,
        ]);
    }

    public function test_a_company_that_never_opens_the_shifts_page_keeps_one_shift(): void
    {
        $schedule = app(ShiftScheduleService::class);
        $default = $schedule->defaultShift($this->company->id);

        $this->assertNotNull($default);
        $this->assertTrue((bool) $default->is_default);
        $this->assertSame('09:00', $default->startLabel());
        $this->assertSame('17:00', $default->endLabel());

        $assignment = $schedule->for($this->employee(), '2026-12-28');
        $this->assertSame('09:00', $assignment['start']);
        $this->assertSame('17:00', $assignment['end']);
        $this->assertSame(15, $assignment['grace']);
        $this->assertSame('company', $assignment['source']);
    }

    public function test_the_legacy_employee_override_still_wins_over_the_company_default(): void
    {
        $employee = $this->employee(['shift_start' => '08:00', 'shift_end' => '16:00']);

        $assignment = app(ShiftScheduleService::class)->for($employee, '2026-12-28');

        $this->assertSame('08:00', $assignment['start']);
        $this->assertSame('16:00', $assignment['end']);
        $this->assertSame('employee', $assignment['source']);
    }

    public function test_a_fixed_shift_uses_its_own_grace(): void
    {
        $evening = $this->shift('مسائي', '15:00', '23:00', 15);
        $employee = $this->employee(['shift_id' => $evening->id]);

        $assignment = app(ShiftScheduleService::class)->for($employee, '2026-12-28');

        $this->assertSame('15:00', $assignment['start']);
        $this->assertSame('23:00', $assignment['end']);
        $this->assertSame(15, $assignment['grace']);
        $this->assertSame('shift', $assignment['source']);
    }

    public function test_a_cycle_puts_the_right_shift_on_each_day(): void
    {
        $morning = $this->shift('صباحي', '07:00', '15:00', 10);
        $evening = $this->shift('مسائي', '15:00', '23:00', 15);
        $night = $this->shift('ليلي', '23:00', '07:00', 15);

        $cycle = ShiftCycle::create([
            'company_id' => $this->company->id,
            'name' => 'دورة الثلاث ورديات',
            'start_date' => '2026-12-01',
        ]);
        foreach ([[$morning, 1], [$evening, 2], [$night, 3]] as [$shift, $position]) {
            ShiftCycleShift::create([
                'shift_cycle_id' => $cycle->id,
                'shift_id' => $shift->id,
                'position' => $position,
                'days' => 7,
            ]);
        }

        $employee = $this->employee([
            'shift_cycle_id' => $cycle->id,
            'shift_cycle_start_date' => '2026-12-01',
        ]);
        $schedule = app(ShiftScheduleService::class);

        $this->assertSame('صباحي', $schedule->for($employee, '2026-12-07')['name']);
        $this->assertSame('مسائي', $schedule->for($employee, '2026-12-08')['name']);
        $this->assertSame('ليلي', $schedule->for($employee, '2026-12-15')['name']);
        $this->assertSame('صباحي', $schedule->for($employee, '2026-12-22')['name']);
        $this->assertSame('مسائي', $schedule->for($employee, '2026-12-29')['name']);
        $this->assertSame('ليلي', $schedule->for($employee, '2027-01-05')['name']);
        $this->assertSame('cycle', $schedule->for($employee, '2026-12-28')['source']);
        $this->assertSame('الدوام الرسمي', $schedule->for($employee, '2026-11-30')['name']);

        $segments = $schedule->upcoming($employee, '2026-12-28', 3);
        $this->assertCount(3, $segments);
        $this->assertSame('صباحي', $segments[0]['shift']->name);
        $this->assertSame('2026-12-22', $segments[0]['from']->toDateString());
        $this->assertSame('2026-12-28', $segments[0]['to']->toDateString());
        $this->assertSame('مسائي', $segments[1]['shift']->name);
        $this->assertSame('2026-12-29', $segments[1]['from']->toDateString());
    }

    public function test_lateness_and_early_leave_follow_the_shift_of_the_day(): void
    {
        $morning = $this->shift('صباحي', '07:00', '15:00', 10);
        $evening = $this->shift('مسائي', '15:00', '23:00', 15);
        $cycle = ShiftCycle::create(['company_id' => $this->company->id, 'name' => 'دورة', 'start_date' => '2026-12-01']);
        foreach ([[$morning, 1], [$evening, 2]] as [$shift, $position]) {
            ShiftCycleShift::create(['shift_cycle_id' => $cycle->id, 'shift_id' => $shift->id, 'position' => $position, 'days' => 7]);
        }
        $employee = $this->employee(['shift_cycle_id' => $cycle->id, 'shift_cycle_start_date' => '2026-12-01']);
        $metrics = app(AttendanceMetricsService::class);

        // 08/12 is the first مسائي day: 15:00 start with a 15 minute grace.
        $late = $metrics->metrics($employee, '15:20', '23:00', null, '2026-12-08');
        $this->assertSame(20, $late['late_minutes']);

        $insideGrace = $metrics->metrics($employee, '15:15', '23:00', null, '2026-12-08');
        $this->assertSame(0, $insideGrace['late_minutes']);

        // 07/12 is still a صباحي day: 07:00 start with a 10 minute grace.
        $morningLate = $metrics->metrics($employee, '07:20', '15:00', null, '2026-12-07');
        $this->assertSame(20, $morningLate['late_minutes']);

        $early = $metrics->metrics($employee, '07:00', '14:30', null, '2026-12-07');
        $this->assertSame(30, $early['early_leave_minutes']);
    }

    public function test_an_overnight_shift_counts_on_the_day_it_starts(): void
    {
        $night = $this->shift('ليلي', '23:00', '07:00', 15);
        $employee = $this->employee(['shift_id' => $night->id]);
        $schedule = app(ShiftScheduleService::class);
        $metrics = app(AttendanceMetricsService::class);

        $this->assertTrue($night->isOvernight());
        $this->assertSame(1440 + 420, $schedule->endMinutes($employee, '2026-12-28'));

        $record = $metrics->metrics($employee, '23:05', '06:30', null, '2026-12-28');
        $this->assertSame(0, $record['late_minutes']);
        $this->assertSame(30, $record['early_leave_minutes']);
    }

    public function test_editing_the_default_shift_edits_the_working_hours_settings(): void
    {
        $schedule = app(ShiftScheduleService::class);
        $default = $schedule->defaultShift($this->company->id);

        $schedule->saveDefaultShift($default, '08:30', '16:30', 20);
        $schedule->flush();

        $this->assertSame('08:30', DB::table('hr_operational_settings')->where('company_id', $this->company->id)->where('setting_key', 'default_shift_start')->value('setting_value'));
        $this->assertSame('16:30', DB::table('hr_operational_settings')->where('company_id', $this->company->id)->where('setting_key', 'default_shift_end')->value('setting_value'));
        $this->assertSame('20', DB::table('hr_operational_settings')->where('company_id', $this->company->id)->where('setting_key', 'grace_minutes')->value('setting_value'));

        $assignment = $schedule->for($this->employee(), '2026-12-28');
        $this->assertSame('08:30', $assignment['start']);
        $this->assertSame(20, $assignment['grace']);
    }

    public function test_shifts_and_cycles_never_cross_company_lines(): void
    {
        $other = Company::create(['name' => 'Other Shift Co', 'slug' => 'other-shift-co', 'status' => 'active']);
        $foreign = Shift::create([
            'company_id' => $other->id,
            'name' => 'شفت شركة تانية',
            'start_time' => '06:00',
            'end_time' => '14:00',
            'grace_minutes' => 0,
        ]);
        $employee = $this->employee(['shift_id' => $foreign->id]);

        // A shift from another company is not used: the employee falls back to his own company.
        $assignment = app(ShiftScheduleService::class)->for($employee, '2026-12-28');
        $this->assertSame('company', $assignment['source']);
        $this->assertSame('09:00', $assignment['start']);
    }
}
