<?php

namespace App\Http\Controllers;

use App\Models\Attendance;
use App\Models\PayrollRecord;
use App\Services\HrOperationalSettingsService;
use App\Services\PayslipService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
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

        return view('me.index', [
            'employee' => $employee,
            'today' => $today,
            'period' => $period,
            'counters' => $counters,
            'current' => $current,
            'previous' => $previous,
            'currentPeriodOpen' => $current ? $current->payrollRun?->status !== 'Locked' : true,
        ]);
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
