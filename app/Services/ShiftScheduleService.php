<?php

namespace App\Services;

use App\Models\Employee;
use App\Models\Shift;
use App\Models\ShiftCycle;
use App\Models\ShiftCycleShift;
use App\Support\CompanyContext;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The one place that answers "which shift does this employee work on this day?".
 *
 * Before shifts existed every calculation read `employee.shift_start ?: company
 * default`. That pattern is now resolved here so attendance, the monthly
 * summary, payroll and the employee portal can never disagree:
 *
 *   1. an assigned shift cycle (the cycle decides the shift for the day)
 *   2. an assigned fixed shift
 *   3. the employee's legacy shift_start / shift_end override
 *   4. the company default shift, which mirrors «أوقات الدوام»
 *
 * The default shift row is created from the company settings, so a company
 * with a single shift keeps the numbers it had before this feature existed.
 */
class ShiftScheduleService
{
    /** @var array<string, array> */
    private array $assignmentCache = [];

    /** @var array<int, Shift|null> */
    private array $shiftCache = [];

    /** @var array<int, ShiftCycle|null> */
    private array $cycleCache = [];

    /** @var array<int, Shift|null> */
    private array $defaultCache = [];

    /** @var array<int, int> */
    private array $graceCache = [];

    /** @var array<int, array{0:string,1:string}> */
    private array $defaultsCache = [];

    public function __construct(private readonly HrOperationalSettingsService $settings)
    {
    }

    public function flush(): void
    {
        $this->assignmentCache = [];
        $this->shiftCache = [];
        $this->cycleCache = [];
        $this->defaultCache = [];
        $this->graceCache = [];
        $this->defaultsCache = [];
    }

    /**
     * The shift in force for an employee on a date.
     *
     * @return array{shift:?Shift,name:string,start:string,end:string,grace:int,overnight:bool,source:string,cycle:?ShiftCycle,segment:?array}
     */
    public function for(Employee $employee, $date): array
    {
        $day = $this->day($date);
        $companyId = (int) ($employee->company_id ?? CompanyContext::id() ?? 0);
        $cacheKey = ($employee->id ?? 'new') . '|' . $companyId . '|' . $day->toDateString();
        if (isset($this->assignmentCache[$cacheKey])) {
            return $this->assignmentCache[$cacheKey];
        }

        // 1. Shift cycle.
        if ($employee->shift_cycle_id) {
            $cycle = $this->cycle((int) $employee->shift_cycle_id, $companyId);
            if ($cycle) {
                $anchor = $employee->shift_cycle_start_date ?: $cycle->start_date;
                $segment = $this->cycleSegment($cycle, $day, $anchor);
                if ($segment && $segment['shift']) {
                    return $this->assignmentCache[$cacheKey] = $this->build(
                        $segment['shift'], $companyId, 'cycle', $cycle, $segment
                    );
                }
            }
        }

        // 2. Fixed shift.
        if ($employee->shift_id) {
            $shift = $this->shift((int) $employee->shift_id, $companyId);
            if ($shift) {
                return $this->assignmentCache[$cacheKey] = $this->build($shift, $companyId, 'shift');
            }
        }

        // 3. Legacy per-employee override. The old code resolved each side
        // separately (shift_start ?: company start), so a half-filled override
        // keeps mixing the employee value with the company one.
        $legacyStart = $this->clock($employee->shift_start);
        $legacyEnd = $this->clock($employee->shift_end);
        if ($legacyStart !== null || $legacyEnd !== null) {
            [$companyStart, $companyEnd] = $this->companyDefaults($companyId);
            $legacyStart ??= $companyStart;
            $legacyEnd ??= $companyEnd;
            return $this->assignmentCache[$cacheKey] = [
                'shift' => null,
                'name' => __('دوام الموظف'),
                'start' => $legacyStart,
                'end' => $legacyEnd,
                'grace' => $this->companyGrace($companyId),
                'overnight' => $this->minutesOf($legacyEnd) <= $this->minutesOf($legacyStart),
                'source' => 'employee',
                'cycle' => null,
                'segment' => null,
            ];
        }

        // 4. Company default shift.
        $default = $this->defaultShift($companyId);
        if ($default) {
            return $this->assignmentCache[$cacheKey] = $this->build($default, $companyId, 'company');
        }

        [$start, $end] = $this->companyDefaults($companyId);

        return $this->assignmentCache[$cacheKey] = [
            'shift' => null,
            'name' => __('الدوام الرسمي'),
            'start' => $start,
            'end' => $end,
            'grace' => $this->companyGrace($companyId),
            'overnight' => $this->minutesOf($end) <= $this->minutesOf($start),
            'source' => 'company',
            'cycle' => null,
            'segment' => null,
        ];
    }

    /** @return array{0:Carbon,1:Carbon} shift start and end as concrete datetimes on that day */
    public function window(Employee $employee, $date): array
    {
        $assignment = $this->for($employee, $date);
        $day = $this->day($date);
        $start = Carbon::parse($day->toDateString() . ' ' . $assignment['start']);
        $end = Carbon::parse($day->toDateString() . ' ' . $assignment['end']);
        if ($end->lte($start)) {
            $end->addDay();
        }

        return [$start, $end];
    }

    /** Shift start as minutes from midnight of the attendance day. */
    public function startMinutes(Employee $employee, $date): int
    {
        return $this->minutesOf($this->for($employee, $date)['start']);
    }

    /** Shift end as minutes from midnight of the attendance day (past 1440 when overnight). */
    public function endMinutes(Employee $employee, $date): int
    {
        $assignment = $this->for($employee, $date);
        $start = $this->minutesOf($assignment['start']);
        $end = $this->minutesOf($assignment['end']);

        return $end <= $start ? $end + 1440 : $end;
    }

    public function graceMinutes(Employee $employee, $date): int
    {
        return (int) $this->for($employee, $date)['grace'];
    }

    /**
     * The segment of a cycle that covers a date.
     *
     * @return array{shift:?Shift,entry:ShiftCycleShift,index:int,from:Carbon,to:Carbon,day_number:int,length:int}|null
     */
    public function cycleSegment(ShiftCycle $cycle, $date, $anchor = null): ?array
    {
        $entries = $cycle->relationLoaded('entries') ? $cycle->entries : $cycle->entries()->with('shift')->get();
        if ($entries->isEmpty()) {
            return null;
        }

        $anchorDay = $this->day($anchor ?: $cycle->start_date);
        $day = $this->day($date);
        if ($day->lt($anchorDay)) {
            return null;
        }

        $total = 0;
        foreach ($entries as $entry) {
            $total += max(1, (int) $entry->days);
        }
        if ($total <= 0) {
            return null;
        }

        $offset = (int) $anchorDay->diffInDays($day);
        $position = $offset % $total;
        $occurrenceStart = $anchorDay->copy()->addDays($offset - $position);

        $cursor = 0;
        foreach ($entries->values() as $index => $entry) {
            $length = max(1, (int) $entry->days);
            if ($position < $cursor + $length) {
                $from = $occurrenceStart->copy()->addDays($cursor);

                return [
                    'shift' => $entry->shift,
                    'entry' => $entry,
                    'index' => $index,
                    'from' => $from,
                    'to' => $from->copy()->addDays($length - 1),
                    'day_number' => $position - $cursor + 1,
                    'length' => $length,
                ];
            }
            $cursor += $length;
        }

        return null;
    }

    /**
     * The employee's cycle segments starting from a date: the one covering that
     * day first, then the following ones.
     *
     * @return array<int, array>
     */
    public function upcoming(Employee $employee, $from, int $count = 3): array
    {
        if (!$employee->shift_cycle_id) {
            return [];
        }
        $companyId = (int) ($employee->company_id ?? CompanyContext::id() ?? 0);
        $cycle = $this->cycle((int) $employee->shift_cycle_id, $companyId);
        if (!$cycle) {
            return [];
        }

        $anchor = $this->day($employee->shift_cycle_start_date ?: $cycle->start_date);
        $cursor = $this->day($from);
        if ($cursor->lt($anchor)) {
            $cursor = $anchor->copy();
        }

        $segments = [];
        for ($i = 0; $i < $count; $i++) {
            $segment = $this->cycleSegment($cycle, $cursor, $anchor);
            if (!$segment) {
                break;
            }
            $segments[] = $segment;
            $cursor = $segment['to']->copy()->addDay();
            if ($i > 60) {
                break;
            }
        }

        return $segments;
    }

    /** Every shift of the company, default first, then by order and name. */
    public function shifts(?int $companyId = null): Collection
    {
        $companyId = (int) ($companyId ?? CompanyContext::id() ?? 0);

        return Shift::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->orderByDesc('is_default')
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();
    }

    /** Every cycle of the company with its ordered entries. */
    public function cycles(?int $companyId = null): Collection
    {
        $companyId = (int) ($companyId ?? CompanyContext::id() ?? 0);

        return ShiftCycle::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->with(['entries.shift'])
            ->orderBy('name')
            ->get();
    }

    /**
     * The company's default shift. Created from «أوقات الدوام» the first time it
     * is needed, so a brand-new company opens on the fixed shift.
     */
    public function defaultShift(?int $companyId = null): ?Shift
    {
        $companyId = (int) ($companyId ?? CompanyContext::id() ?? 0);
        if (!$companyId) {
            return null;
        }
        if (array_key_exists($companyId, $this->defaultCache)) {
            return $this->defaultCache[$companyId];
        }

        $shift = Shift::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->where('is_default', true)
            ->first();
        if ($shift) {
            return $this->defaultCache[$companyId] = $shift;
        }

        [$start, $end] = $this->companyDefaults($companyId);
        $id = DB::table('shifts')->insertGetId([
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

        return $this->defaultCache[$companyId] = Shift::withoutGlobalScopes()->find($id);
    }

    /** Push the saved «أوقات الدوام» values onto the default shift row. */
    public function syncDefaultShift(?int $companyId = null): void
    {
        $companyId = (int) ($companyId ?? CompanyContext::id() ?? 0);
        if (!$companyId) {
            return;
        }
        $shift = $this->defaultShift($companyId);
        if (!$shift) {
            return;
        }

        // Called right after «أوقات الدوام» is saved: read the new values, not the cached ones.
        $this->settings->flush();
        [$start, $end] = $this->companyDefaults($companyId);
        DB::table('shifts')->where('id', $shift->id)->update([
            'start_time' => $start,
            'end_time' => $end,
            'grace_minutes' => null,
            'updated_at' => now(),
        ]);
        $this->flush();
    }

    /**
     * Editing the default shift edits «أوقات الدوام» itself, so the settings tab
     * and the shifts page can never hold two different answers.
     */
    public function saveDefaultShift(Shift $shift, string $start, string $end, ?int $graceMinutes = null): void
    {
        $companyId = (int) $shift->company_id;
        $rows = [
            'default_shift_start' => [$start, 'بداية الدوام الافتراضية'],
            'default_shift_end' => [$end, 'نهاية الدوام الافتراضية'],
        ];
        if ($graceMinutes !== null) {
            $rows['grace_minutes'] = [(string) max(0, min(1440, $graceMinutes)), 'فترة السماح بالدقائق'];
        }

        foreach ($rows as $key => [$value, $label]) {
            DB::table('hr_operational_settings')->updateOrInsert(
                ['company_id' => $companyId, 'setting_key' => $key],
                ['setting_value' => $value, 'label' => $label, 'updated_at' => now(), 'created_at' => now()]
            );
        }

        DB::table('shifts')->where('id', $shift->id)->update([
            'start_time' => $start,
            'end_time' => $end,
            'grace_minutes' => null,
            'updated_at' => now(),
        ]);

        $this->settings->flush();
        $this->flush();
    }

    private function build(Shift $shift, int $companyId, string $source, ?ShiftCycle $cycle = null, ?array $segment = null): array
    {
        return [
            'shift' => $shift,
            'name' => (string) $shift->name,
            'start' => $shift->startLabel(),
            'end' => $shift->endLabel(),
            'grace' => $shift->grace_minutes === null ? $this->companyGrace($companyId) : (int) $shift->grace_minutes,
            'overnight' => $shift->isOvernight(),
            'source' => $source,
            'cycle' => $cycle,
            'segment' => $segment,
        ];
    }

    private function shift(int $id, int $companyId): ?Shift
    {
        if (array_key_exists($id, $this->shiftCache)) {
            return $this->shiftCache[$id];
        }

        return $this->shiftCache[$id] = Shift::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->find($id);
    }

    private function cycle(int $id, int $companyId): ?ShiftCycle
    {
        if (array_key_exists($id, $this->cycleCache)) {
            return $this->cycleCache[$id];
        }

        return $this->cycleCache[$id] = ShiftCycle::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->with(['entries.shift'])
            ->find($id);
    }

    private function companyGrace(int $companyId): int
    {
        if (isset($this->graceCache[$companyId])) {
            return $this->graceCache[$companyId];
        }

        return $this->graceCache[$companyId] = (int) CompanyContext::run($companyId ?: null, fn () => $this->settings->grace());
    }

    /** @return array{0:string,1:string} */
    private function companyDefaults(int $companyId): array
    {
        if (isset($this->defaultsCache[$companyId])) {
            return $this->defaultsCache[$companyId];
        }

        return $this->defaultsCache[$companyId] = CompanyContext::run($companyId ?: null, fn () => [$this->settings->start(), $this->settings->end()]);
    }

    private function day($date): Carbon
    {
        if ($date instanceof Carbon) {
            return $date->copy()->startOfDay();
        }
        if ($date instanceof \DateTimeInterface) {
            return Carbon::instance($date)->startOfDay();
        }

        return Carbon::parse((string) $date)->startOfDay();
    }

    private function clock($value): ?string
    {
        $value = is_string($value) ? trim($value) : '';
        return preg_match('/^\d{1,2}:\d{2}/', $value) ? substr($value, 0, 5) : null;
    }

    private function minutesOf(string $time): int
    {
        $parts = explode(':', $time);
        return ((int) ($parts[0] ?? 0) * 60) + (int) ($parts[1] ?? 0);
    }
}
