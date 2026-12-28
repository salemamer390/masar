<?php

namespace App\Services;

use App\Models\Attendance;
use App\Models\Employee;
use App\Support\CompanyContext;
use Carbon\Carbon;

/** Centralized attendance calculations so settings changes can be propagated. */
class AttendanceMetricsService
{
    public function __construct(
        private readonly HrOperationalSettingsService $settings,
        private readonly ShiftScheduleService $shifts,
    ) {}

    /**
     * Late / early-leave / worked hours for one attendance record.
     *
     * $date is the attendance day: it decides which shift of a rotating cycle
     * the record belongs to. When it is omitted the shift is resolved for today,
     * which keeps older callers working.
     */
    public function metrics(Employee $employee, ?string $checkIn, ?string $checkOut, ?string $fallbackStatus = null, $date = null): array
    {
        $assignment = $this->shifts->for($employee, $date ?: today());
        $shiftStart = $this->timeToMinutes($assignment['start']);
        $shiftEnd = $this->timeToMinutes($assignment['end']);
        $night = $shiftEnd <= $shiftStart;
        if ($night) $shiftEnd += 1440;
        $in = $checkIn ? $this->timeToMinutes($checkIn) : null;
        $out = $checkOut ? $this->timeToMinutes($checkOut) : null;
        // On an overnight shift, the early-morning clock belongs to the next
        // calendar day. Allow a pre-shift arrival on the attendance day.
        if ($night && $in !== null && $in < $shiftStart - 360) $in += 1440;
        if ($out !== null && (($in !== null && $out <= $in) || ($night && $in === null && $out < $shiftStart))) $out += 1440;
        $grace = (int) $assignment['grace'];
        $late = $in !== null && $in > $shiftStart + $grace ? $in - $shiftStart : 0;
        return [
            'late_minutes' => $late,
            'early_leave_minutes' => $out !== null ? max(0, $shiftEnd - $out) : 0,
            'worked_hours' => $in !== null && $out !== null ? round(max(0, $out - $in) / 60, 2) : null,
            'status' => ($checkIn || $checkOut) ? ($late > 0 ? 'Late' : 'Present') : ($fallbackStatus ?: 'Absent'),
        ];
    }

    public function recalculateCompany(int $companyId): int
    {
        return CompanyContext::run($companyId, function () {
            $updated = 0;
            // Dates of an archived (closed) period keep the values they were saved with.
            $closed = app(AttendancePeriodArchiveService::class)->closedRanges((int) CompanyContext::id());
            Attendance::withoutGlobalScopes()->with('employee')
                ->where('company_id', CompanyContext::id())
                ->where(function ($query) use ($closed) {
                    foreach ($closed as [$from, $to]) $query->whereNotBetween('attendance_date', [$from, $to]);
                })
                ->chunkById(500, function ($rows) use (&$updated): void {
                    foreach ($rows as $attendance) {
                        if (!$attendance->employee) continue;
                        $values = $this->metrics($attendance->employee, $attendance->check_in, $attendance->check_out, $attendance->status, $attendance->attendance_date);
                        try {
                            $attendance->forceFill($values)->saveQuietly();
                            $updated++;
                        } catch (\Symfony\Component\HttpKernel\Exception\HttpException) {
                            // closed while we were running: keep its saved value
                        }
                    }
                });
            return $updated;
        });
    }

    /**
     * Re-run one employee's open attendance rows after his shift or cycle
     * changes, so his lateness and early leave match his new schedule without
     * touching anybody else or any closed period.
     */
    public function recalculateEmployee(int $employeeId): int
    {
        $employee = Employee::withoutGlobalScopes()->with('company')->find($employeeId);
        if (!$employee) return 0;

        return CompanyContext::run((int) $employee->company_id, function () use ($employee) {
            $updated = 0;
            $closed = app(AttendancePeriodArchiveService::class)->closedRanges((int) CompanyContext::id());
            Attendance::withoutGlobalScopes()->with('employee')
                ->where('employee_id', $employee->id)
                ->where(function ($query) use ($closed) {
                    foreach ($closed as [$from, $to]) $query->whereNotBetween('attendance_date', [$from, $to]);
                })
                ->chunkById(500, function ($rows) use (&$updated): void {
                    foreach ($rows as $attendance) {
                        if (!$attendance->employee) continue;
                        $values = $this->metrics($attendance->employee, $attendance->check_in, $attendance->check_out, $attendance->status, $attendance->attendance_date);
                        try {
                            $attendance->forceFill($values)->saveQuietly();
                            $updated++;
                        } catch (\Symfony\Component\HttpKernel\Exception\HttpException) {
                            // closed while we were running: keep its saved value
                        }
                    }
                });
            return $updated;
        });
    }

    private function timeToMinutes(string $time): int
    {
        $parts = explode(':', trim($time));
        return ((int) ($parts[0] ?? 0) * 60) + (int) ($parts[1] ?? 0);
    }
}
