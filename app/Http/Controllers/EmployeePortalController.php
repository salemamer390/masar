<?php

namespace App\Http\Controllers;

use App\Enums\AttendanceSource;
use App\Models\ActivityLog;
use App\Models\Attendance;
use App\Models\PayrollRecord;
use App\Services\AttendanceMetricsService;
use App\Services\HrOperationalSettingsService;
use App\Services\PayrollPeriodGuard;
use App\Services\PayrollRunService;
use App\Services\PayslipService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

/**
 * The employee's one page. Everything here reads the employee_id from the
 * authenticated account, never from the URL, so an employee can only ever see
 * his own record.
 */
class EmployeePortalController extends Controller
{
    public function __construct(private HrOperationalSettingsService $settings)
    {
    }

    public function show(Request $request)
    {
        $user = $request->user();
        $employee = $user->employee()->with(['department', 'job', 'status'])->first();
        abort_if(!$employee, 403, __('هذا الحساب غير مرتبط بملف موظف.'));

        $period = $this->settings->payrollPeriod(now());

        $today = Attendance::query()
            ->where('employee_id', $employee->id)
            ->whereDate('attendance_date', today())
            ->first();

        $periodRows = Attendance::query()
            ->where('employee_id', $employee->id)
            ->whereBetween('attendance_date', [$period['start']->toDateString(), $period['end']->toDateString()])
            ->get(['attendance_date', 'status', 'late_minutes']);

        $counters = [
            'present' => $periodRows->filter(fn ($row) => !in_array($row->status, ['Absent', 'غائب', 'غياب'], true))->count(),
            'late' => $periodRows->filter(fn ($row) => (int) $row->late_minutes > 0 || in_array($row->status, ['Late', 'متأخر'], true))->count(),
            'absent' => $periodRows->filter(fn ($row) => in_array($row->status, ['Absent', 'غائب', 'غياب'], true))->count(),
        ];

        $records = PayrollRecord::query()
            ->with('payrollRun')
            ->where('employee_id', $employee->id)
            ->orderByDesc('payroll_month')
            ->limit(12)
            ->get();

        $currentMonth = $this->settings->payrollMonthForDate(today())->format('Y-m');
        $current = $records->first(fn ($record) => $record->payroll_month?->format('Y-m') === $currentMonth);
        $previous = $records->reject(fn ($record) => $record === $current)->values();

        // «شفتك اليوم»: the shift the punch and lateness are judged against.
        $shiftSchedule = app(\App\Services\ShiftScheduleService::class);
        $shiftToday = $shiftSchedule->for($employee, today());
        $shiftTomorrow = $shiftSchedule->for($employee, today()->addDay());
        $shiftGraceLimit = \Carbon\Carbon::parse(today()->toDateString().' '.$shiftToday['start'])->addMinutes((int) $shiftToday['grace']);

        return view('me.index', [
            'employee' => $employee,
            'today' => $today,
            'shiftToday' => $shiftToday,
            'shiftTomorrow' => $shiftTomorrow,
            'shiftGraceLimit' => $shiftGraceLimit,
            'period' => $period,
            'counters' => $counters,
            'current' => $current,
            'previous' => $previous,
            'currentPeriodOpen' => $current ? $current->payrollRun?->status !== 'Locked' : true,
            'workSite' => $this->settings->workSite(),
        ]);
    }

    /**
     * حضور / انصراف from the employee's own phone. One pair per day, and only
     * inside the work site HR set (point + radius), otherwise nothing is written.
     * The punch lands in the same attendance row the monthly sheet reads.
     */
    public function punch(Request $request, PayrollPeriodGuard $periodGuard)
    {
        $data = $request->validate([
            'latitude' => ['required', 'numeric', 'between:-90,90'],
            'longitude' => ['required', 'numeric', 'between:-180,180'],
        ]);

        $employee = $request->user()->employee()->first();
        abort_if(!$employee, 403, __('هذا الحساب غير مرتبط بملف موظف.'));

        // 0,0 is what a browser sends when it never got a real fix; treat it as no position.
        if (abs((float) $data['latitude']) < 0.000001 && abs((float) $data['longitude']) < 0.000001) {
            return $this->refusePunch((int) $employee->id, 'no_fix');
        }

        $site = $this->settings->workSite();
        if (!$site['configured']) {
            return $this->refusePunch((int) $employee->id, 'no_work_site');
        }

        $distance = $this->distanceMetres((float) $data['latitude'], (float) $data['longitude'], (float) $site['lat'], (float) $site['lng']);
        if ($distance > (float) $site['radius']) {
            return $this->refusePunch((int) $employee->id, 'outside_radius', [
                'distance_m' => (int) round($distance),
                'radius_m' => (int) $site['radius'],
            ]);
        }

        $date = today()->toDateString();
        $attendance = Attendance::firstOrNew(['employee_id' => $employee->id, 'attendance_date' => $date]);

        if ($attendance->check_in && $attendance->check_out) {
            Log::notice('me.punch refused: day_complete', ['employee_id' => $employee->id, 'distance_m' => (int) round($distance)]);
            return back()->with('punch_error', __('حضور اليوم وانصرافه مسجلين خلاص.'));
        }

        $direction = $attendance->check_in ? 'out' : 'in';
        $now = now()->format('H:i');
        $checkIn = $direction === 'in' ? $now : $attendance->check_in;
        $checkOut = $direction === 'out' ? $now : $attendance->check_out;

        try {
            $periodGuard->ensureOpen($date);
            $attendance->fill([
                'check_in' => $checkIn,
                'check_out' => $checkOut,
                ...app(AttendanceMetricsService::class)->metrics($employee, $checkIn, $checkOut, null, today()),
                'source' => AttendanceSource::SelfPunch->value,
                'approval_status' => 'Approved',
                'approved_by' => null,
                'approved_at' => null,
            ])->save();
        } catch (\Symfony\Component\HttpKernel\Exception\HttpExceptionInterface|\DomainException $closed) {
            // A closed attendance period or a finalized payroll run refuses the write.
            Log::notice('me.punch refused: period_closed', ['employee_id' => $employee->id, 'distance_m' => (int) round($distance)]);
            return back()->with('punch_error', __('الفترة دي اتقفلت، كلم الـ HR.'));
        }

        app(PayrollRunService::class)->refreshEmployeeInOpenDrafts((int) $employee->id);
        ActivityLog::record('attendance_self_punch_' . $direction, 'Employee punch from his own page.', $attendance, null, ['latitude' => $data['latitude'], 'longitude' => $data['longitude'], 'distance_m' => (int) round($distance)], 'attendance');

        return back()->with('toast', $direction === 'in'
            ? __('تم تسجيل الحضور :time', ['time' => $checkIn])
            : __('تم تسجيل الانصراف :time', ['time' => $checkOut]));
    }

    /**
     * Every refusal shows the employee one sentence and leaves a log line with the
     * reason and the measured distance, never the coordinates.
     */
    private function refusePunch(int $employeeId, string $reason, array $context = [])
    {
        Log::notice('me.punch refused: ' . $reason, array_merge(['employee_id' => $employeeId], $context));

        return back()->with('punch_error', __('أنت خارج نطاق موقع العمل، مينفعش تسجل الحضور.'));
    }

    /** Great-circle distance in metres between two points. */
    private function distanceMetres(float $lat1, float $lng1, float $lat2, float $lng2): float
    {
        $earth = 6371000.0;
        $dLat = deg2rad($lat2 - $lat1);
        $dLng = deg2rad($lng2 - $lng1);
        $a = sin($dLat / 2) ** 2 + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLng / 2) ** 2;

        return 2 * $earth * asin(min(1.0, sqrt($a)));
    }

    public function updatePassword(Request $request)
    {
        $data = $request->validate([
            'current_password' => ['required', 'string'],
            'password' => ['required', 'string', 'min:8', 'confirmed'],
        ]);

        $user = $request->user();

        if (!Hash::check($data['current_password'], $user->password)) {
            throw ValidationException::withMessages(['current_password' => __('كلمة المرور الحالية غير صحيحة.')]);
        }

        $user->forceFill(['password' => Hash::make($data['password'])])->save();

        // Changing your own password must not end your own session.
        $request->session()->put('password_hash_web_' . $user->id, $user->getAuthPassword());

        return back()->with('toast', __('تم تغيير كلمة المرور.'));
    }

    /**
     * Payslip download. Only the employee's own record, and only once the
     * payroll run of that month is closed (locked). Everything else is 403.
     */
    public function payslip(Request $request, PayrollRecord $payrollRecord, PayslipService $payslips)
    {
        $employeeId = $request->user()->employee_id;
        abort_if(!$employeeId || (int) $payrollRecord->employee_id !== (int) $employeeId, 403, __('غير مصرح.'));
        abort_if(($payrollRecord->payrollRun?->status ?? null) !== 'Locked', 403, __('قسيمة الشهر ده هتتاح بعد ما الشهر يتقفل.'));

        // Same renderer as the HR payslip screen, so both show identical numbers.
        return $payslips->pdf($payrollRecord);
    }
}
