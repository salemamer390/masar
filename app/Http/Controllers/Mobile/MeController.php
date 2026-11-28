<?php

namespace App\Http\Controllers\Mobile;

use App\Http\Controllers\Controller;
use App\Http\Controllers\{HrRequestController, PayrollController};
use App\Models\{ActivityLog, Attendance, Employee, HrRequest, Leave, PayrollRecord, RequestType};
use App\Services\{AttendanceMetricsService, AttendancePeriodArchiveService, HrOperationalSettingsService, PayrollPeriodGuard, PayrollRunService};
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Employee self-service for the mobile app. Everything is scoped to users.employee_id;
 * any employee id sent by the client is ignored.
 */
class MeController extends Controller
{
    private const GEO_LABELS = [
        'gps_work_lat' => 'خط عرض موقع العمل', 'gps_work_lng' => 'خط طول موقع العمل',
        'gps_radius_m' => 'نطاق الحضور بالمتر', 'gps_required' => 'إلزام الحضور داخل نطاق موقع العمل',
    ];

    private function employee(Request $request): Employee
    {
        $user = $request->user();
        abort_unless($user->employee_id, 403, 'حسابك غير مربوط بملف موظف. تواصل مع الموارد البشرية.');
        return Employee::with(['department', 'job', 'branch', 'status'])->findOrFail($user->employee_id);
    }

    private function geo(HrOperationalSettingsService $settings): array
    {
        $lat = $settings->value('gps_work_lat', '');
        $lng = $settings->value('gps_work_lng', '');
        $hasPoint = is_numeric($lat) && is_numeric($lng);
        return [
            'configured' => $hasPoint,
            'required' => $hasPoint && $settings->value('gps_required', '0') === '1',
            'lat' => $hasPoint ? (float) $lat : null,
            'lng' => $hasPoint ? (float) $lng : null,
            'radius_m' => max(25, min(5000, (int) $settings->value('gps_radius_m', '150'))),
        ];
    }

    public static function distanceMeters(float $lat1, float $lng1, float $lat2, float $lng2): int
    {
        $r = 6371000;
        $a = deg2rad($lat2 - $lat1);
        $b = deg2rad($lng2 - $lng1);
        $h = sin($a / 2) ** 2 + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($b / 2) ** 2;
        return (int) round(2 * $r * asin(min(1, sqrt($h))));
    }

    private function attendanceRow(Attendance $a): array
    {
        return [
            'id' => $a->id, 'date' => $a->attendance_date?->toDateString(), 'check_in' => $a->check_in ? substr((string) $a->check_in, 0, 5) : null,
            'check_out' => $a->check_out ? substr((string) $a->check_out, 0, 5) : null, 'status' => $a->status, 'late_minutes' => (int) $a->late_minutes,
            'worked_hours' => $a->worked_hours, 'source' => $a->source,
            'gps_in' => $a->punch_in_lat !== null, 'gps_out' => $a->punch_out_lat !== null,
        ];
    }

    public function show(Request $request, HrOperationalSettingsService $settings)
    {
        $e = $this->employee($request);
        $today = Attendance::where('employee_id', $e->id)->whereDate('attendance_date', today())->first();
        return response()->json(['data' => [
            'employee' => ['id' => $e->id, 'name' => $e->full_name, 'code' => $e->employee_code, 'department' => $e->department?->name, 'job' => $e->job?->title,
                'branch' => $e->branch?->name, 'status' => $e->status?->name, 'phone' => $e->phone, 'email' => $e->email,
                'shift_start' => substr((string) ($e->shift_start ?: $settings->start()), 0, 5), 'shift_end' => substr((string) ($e->shift_end ?: $settings->end()), 0, 5),
                'contract_start_date' => $e->contract_start_date ? \Carbon\Carbon::parse($e->contract_start_date)->toDateString() : null],
            'today' => $today ? $this->attendanceRow($today) : null,
            'geofence' => $this->geo($settings),
            'server_time' => now()->toIso8601String(),
            'date' => today()->toDateString(),
        ]]);
    }

    public function attendance(Request $request)
    {
        $e = $this->employee($request);
        $page = Attendance::where('employee_id', $e->id)->orderByDesc('attendance_date')->paginate(25);
        return response()->json(['data' => $page->getCollection()->map(fn ($a) => $this->attendanceRow($a))->values(), 'current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total()]);
    }

    public function punch(Request $request, PayrollPeriodGuard $periodGuard, AttendanceMetricsService $metrics, HrOperationalSettingsService $settings)
    {
        $e = $this->employee($request);
        $v = $request->validate([
            'direction' => ['required', 'in:in,out'],
            'latitude' => ['required', 'numeric', 'between:-90,90'],
            'longitude' => ['required', 'numeric', 'between:-180,180'],
            'accuracy' => ['nullable', 'numeric', 'min:0', 'max:100000'],
            'mocked' => ['nullable', 'boolean'],
        ]);
        abort_if($request->boolean('mocked'), 422, 'تم رصد موقع وهمي على الجهاز. أوقف تطبيقات تغيير الموقع ثم حاول مرة أخرى.');
        abort_unless($e->status?->name === null || !in_array($e->status->name, ['Terminated', 'منتهي الخدمة', 'Resigned'], true), 422, 'لا يمكن تسجيل الحضور لحساب موظف منتهي الخدمة.');
        $date = today()->toDateString();
        $periodGuard->ensureOpen($date);
        app(AttendancePeriodArchiveService::class)->ensureDateOpen($date);

        $geo = $this->geo($settings);
        $accuracy = isset($v['accuracy']) ? (int) round($v['accuracy']) : null;
        $distance = $geo['configured'] ? self::distanceMeters((float) $v['latitude'], (float) $v['longitude'], $geo['lat'], $geo['lng']) : null;
        if ($geo['required']) {
            abort_if($accuracy === null || $accuracy > 300, 422, 'دقة تحديد الموقع ضعيفة. اخرج لمكان مفتوح وحاول مرة أخرى.');
            abort_if($distance - min($accuracy, 100) > $geo['radius_m'], 422, 'أنت خارج نطاق موقع العمل ('.$distance.' متر). اقترب من موقع العمل ثم حاول مرة أخرى.');
        }

        $attendance = Attendance::firstOrNew(['employee_id' => $e->id, 'attendance_date' => $date]);
        $dir = $v['direction'];
        abort_if($dir === 'in' && $attendance->check_in, 422, 'تم تسجيل حضورك اليوم بالفعل.');
        abort_if($dir === 'out' && !$attendance->check_in, 422, 'سجّل الحضور أولًا قبل تسجيل الانصراف.');
        abort_if($dir === 'out' && $attendance->check_out, 422, 'تم تسجيل انصرافك اليوم بالفعل.');
        $now = now()->format('H:i');
        $checkIn = $dir === 'in' ? $now : $attendance->check_in;
        $checkOut = $dir === 'out' ? $now : $attendance->check_out;
        $p = $dir === 'in' ? 'punch_in' : 'punch_out';
        $attendance->fill([
            'check_in' => $checkIn, 'check_out' => $checkOut, ...$metrics->metrics($e, $checkIn, $checkOut),
            'source' => 'mobile', 'approval_status' => 'Approved', 'approved_by' => null, 'approved_at' => null,
            $p.'_lat' => round((float) $v['latitude'], 7), $p.'_lng' => round((float) $v['longitude'], 7),
            $p.'_accuracy_m' => $accuracy, $p.'_distance_m' => $distance,
        ])->save();
        app(PayrollRunService::class)->refreshEmployeeInOpenDrafts((int) $e->id);
        ActivityLog::record('attendance_mobile_'.$dir, 'Employee mobile GPS punch recorded.', $attendance, null, $attendance->toArray(), 'attendance');
        return response()->json(['success' => true, 'message' => $dir === 'in' ? 'تم تسجيل حضورك.' : 'تم تسجيل انصرافك.', 'today' => $this->attendanceRow($attendance->fresh()), 'distance_m' => $distance]);
    }

    public function leaves(Request $request)
    {
        $e = $this->employee($request);
        $page = Leave::with('leaveType')->where('employee_id', $e->id)->orderByDesc('start_date')->paginate(25);
        return response()->json(['data' => $page->getCollection()->map(fn ($l) => [
            'id' => $l->id, 'type' => $l->leaveType?->name, 'start_date' => $l->start_date?->toDateString(), 'end_date' => $l->end_date?->toDateString(),
            'days' => $l->days, 'status' => $l->status, 'reason' => $l->reason,
        ])->values(), 'current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total()]);
    }

    public function requests(Request $request)
    {
        $e = $this->employee($request);
        $page = HrRequest::with('requestType')->where('employee_id', $e->id)->orderByDesc('id')->paginate(25);
        return response()->json(['data' => $page->getCollection()->map(fn ($r) => [
            'id' => $r->id, 'title' => $r->title, 'type' => $r->requestType?->display_name ?: $r->request_type, 'source' => $r->requestType?->source_key,
            'status' => $r->status, 'details' => $r->details, 'value' => $r->display_value, 'rejection_reason' => $r->rejection_reason,
            'created_at' => $r->created_at?->toDateString(),
        ])->values(), 'current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total()]);
    }

    public function requestTypes(Request $request)
    {
        $this->employee($request);
        return response()->json(['request_types' => RequestType::active()->where('source_key', '!=', 'leave')->orderBy('id')->get()->map(fn ($t) => ['id' => $t->id, 'name' => $t->display_name, 'source' => $t->source_key])->values()]);
    }

    public function storeRequest(Request $request, PayrollRunService $payrollRuns)
    {
        $e = $this->employee($request);
        // The employee is always the signed-in employee; any submitted id is replaced.
        $request->merge(['employee_id' => $e->id]);
        return app(HrRequestController::class)->store($request, $payrollRuns);
    }

    private function payslipQuery(Employee $e)
    {
        return PayrollRecord::where('employee_id', $e->id)
            ->where(fn ($q) => $q->where('is_locked', true)->orWhereNotNull('paid_at')->orWhereIn('status', ['Approved', 'Locked', 'Paid', 'معتمدة', 'تم الصرف']));
    }

    public function payslips(Request $request)
    {
        $e = $this->employee($request);
        $page = $this->payslipQuery($e)->orderByDesc('payroll_month')->paginate(24);
        return response()->json(['data' => $page->getCollection()->map(fn ($p) => [
            'id' => $p->id, 'month' => $p->payroll_month?->format('Y-m'), 'status' => $p->status, 'paid_at' => $p->paid_at,
            'basic_salary' => $p->basic_salary, 'allowances' => $p->allowances, 'overtime' => $p->total_overtime, 'deductions' => (float) $p->absence_deduction + (float) $p->penalty_deduction + (float) $p->fixed_deductions,
            'net_salary' => $p->net_salary,
        ])->values(), 'current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total()]);
    }

    public function payslipPdf(Request $request, int $record)
    {
        $e = $this->employee($request);
        $payrollRecord = $this->payslipQuery($e)->whereKey($record)->first();
        abort_unless($payrollRecord, 404);
        return app(PayrollController::class)->payslipPdf($payrollRecord);
    }

    /** HR/owner: view and set the company work location used for GPS attendance. */
    public function geofence(Request $request, HrOperationalSettingsService $settings)
    {
        abort_unless($request->user()->hasPermission('attendance.view'), 403);
        return response()->json(['data' => $this->geo($settings)]);
    }

    public function updateGeofence(Request $request, HrOperationalSettingsService $settings)
    {
        abort_unless($request->user()->hasPermission('attendance.edit'), 403);
        $v = $request->validate([
            'lat' => ['nullable', 'numeric', 'between:-90,90', 'required_with:lng'], 'lng' => ['nullable', 'numeric', 'between:-180,180', 'required_with:lat'],
            'radius_m' => ['required', 'integer', 'between:25,5000'], 'required' => ['required', 'boolean'],
        ]);
        $companyId = $request->user()->company_id;
        abort_unless($companyId, 422, 'لا توجد شركة مرتبطة بالحساب.');
        $hasPoint = isset($v['lat'], $v['lng']);
        abort_if($v['required'] && !$hasPoint, 422, 'حدّد موقع العمل أولًا قبل إلزام الحضور داخل النطاق.');
        $values = ['gps_work_lat' => $hasPoint ? (string) round((float) $v['lat'], 7) : '', 'gps_work_lng' => $hasPoint ? (string) round((float) $v['lng'], 7) : '',
            'gps_radius_m' => (string) $v['radius_m'], 'gps_required' => $v['required'] ? '1' : '0'];
        foreach ($values as $key => $value) {
            DB::table('hr_operational_settings')->updateOrInsert(['company_id' => $companyId, 'setting_key' => $key], ['setting_value' => $value, 'label' => self::GEO_LABELS[$key], 'updated_at' => now(), 'created_at' => now()]);
        }
        $settings->flush();
        ActivityLog::record('gps_attendance_settings_update', 'تم تحديث إعدادات الحضور بالموقع.');
        return response()->json(['success' => true, 'data' => $this->geo($settings)]);
    }
}
