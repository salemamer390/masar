<?php

namespace App\Http\Controllers;

use App\Models\Employee;
use App\Models\Shift;
use App\Models\ShiftCycle;
use App\Models\ShiftCycleShift;
use App\Services\AttendanceMetricsService;
use App\Services\PayrollRunService;
use App\Services\ShiftScheduleService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * «الشفتات»: the company's named working windows.
 *
 * The default shift («الدوام الرسمي») is the old أوقات الدوام: editing it edits
 * the settings themselves, so a one-shift company keeps exactly one answer.
 */
class ShiftController extends Controller
{
    public function __construct(private readonly ShiftScheduleService $schedule)
    {
    }

    public function index(Request $request)
    {
        $companyId = (int) $request->user()->company_id;
        $this->schedule->defaultShift($companyId);
        $this->schedule->flush();

        $search = trim((string) $request->query('search', ''));
        $shifts = $this->schedule->shifts($companyId);
        if ($search !== '') {
            $shifts = $shifts->filter(fn (Shift $shift) => mb_stripos($shift->name, $search) !== false)->values();
        }

        $all = $this->schedule->shifts($companyId);
        $default = $all->firstWhere('is_default', true);
        $overnight = $all->filter(fn (Shift $shift) => $shift->isOvernight())->count();
        $grace = $this->companyGrace($companyId);

        return view('shifts.index', [
            'shifts' => $shifts,
            'totalShifts' => $all->count(),
            'overnightCount' => $overnight,
            'defaultShift' => $default,
            'defaultGrace' => $grace,
            'search' => $search,
            'cyclesCount' => ShiftCycle::withoutGlobalScopes()->where('company_id', $companyId)->count(),
        ]);
    }

    public function store(Request $request)
    {
        $data = $this->validated($request);
        $companyId = (int) $request->user()->company_id;
        $this->schedule->defaultShift($companyId);

        $this->assertNameFree($companyId, $data['name']);

        $sort = (int) Shift::withoutGlobalScopes()->where('company_id', $companyId)->max('sort_order');

        $shift = Shift::create([
            'company_id' => $companyId,
            'name' => $data['name'],
            'start_time' => $data['start_time'],
            'end_time' => $data['end_time'],
            'grace_minutes' => $data['grace_minutes'] ?? null,
            'is_default' => false,
            'sort_order' => $sort + 1,
        ]);
        $this->schedule->flush();

        return back()->with('toast', __('تمت إضافة الشفت.'));
    }

    public function update(Request $request, Shift $shift)
    {
        $data = $this->validated($request);
        $companyId = (int) $request->user()->company_id;
        $this->assertNameFree($companyId, $data['name'], (int) $shift->id);

        if ($shift->is_default) {
            // The default shift is «أوقات الدوام»: write the settings, then let
            // every open calculation follow, exactly like saving that tab.
            $this->schedule->saveDefaultShift($shift, $data['start_time'], $data['end_time'], $data['grace_minutes'] ?? null);
            DB::table('shifts')->where('id', $shift->id)->update(['name' => $data['name'], 'updated_at' => now()]);
            $this->schedule->flush();

            $attendance = app(AttendanceMetricsService::class)->recalculateCompany($companyId);
            $drafts = app(PayrollRunService::class)->refreshOpenDraftsForCompany($companyId);

            return back()->with('toast', __('تم حفظ الشفت الافتراضي — وهو نفسه أوقات الدوام، واتحدثت الحسابات.'));
        }

        $shift->update([
            'name' => $data['name'],
            'start_time' => $data['start_time'],
            'end_time' => $data['end_time'],
            'grace_minutes' => $data['grace_minutes'] ?? null,
        ]);
        $this->schedule->flush();
        $this->recalculate($companyId, $this->employeesOnShift((int) $shift->id, $companyId));

        return back()->with('toast', __('تم تحديث الشفت واتحدثت حسابات الموظفين عليه.'));
    }

    public function destroy(Request $request, Shift $shift)
    {
        $companyId = (int) $request->user()->company_id;
        if ($shift->is_default) {
            return back()->withErrors(['shift' => __('الشفت الافتراضي هو دوام الشركة نفسه، مينفعش يتحذف. عدّله بدل ما تحذفه.')]);
        }

        $usedByCycle = ShiftCycleShift::query()
            ->where('shift_id', $shift->id)
            ->with('cycle')
            ->get()
            ->pluck('cycle.name')
            ->filter()
            ->unique()
            ->values();
        if ($usedByCycle->isNotEmpty()) {
            return back()->withErrors(['shift' => __('الشفت مستخدم في دورة: :names. شيله من الدورة الأول.', ['names' => $usedByCycle->implode('، ')])]);
        }

        $employees = Employee::withoutGlobalScopes()->where('company_id', $companyId)->where('shift_id', $shift->id)->count();
        if ($employees > 0) {
            return back()->withErrors(['shift' => __('الشفت مسند لـ :count موظف. غيّر دوامهم الأول وبعدين احذفه.', ['count' => $employees])]);
        }

        $shift->delete();
        $this->schedule->flush();

        return back()->with('toast', __('تم حذف الشفت.'));
    }

    /** @return array{name:string,start_time:string,end_time:string,grace_minutes:?int} */
    private function validated(Request $request): array
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'start_time' => ['required', 'date_format:H:i'],
            'end_time' => ['required', 'date_format:H:i'],
            'grace_minutes' => ['nullable', 'integer', 'min:0', 'max:1440'],
        ]);

        return [
            'name' => trim($data['name']),
            'start_time' => $data['start_time'],
            'end_time' => $data['end_time'],
            'grace_minutes' => isset($data['grace_minutes']) && $data['grace_minutes'] !== '' ? (int) $data['grace_minutes'] : null,
        ];
    }

    private function assertNameFree(int $companyId, string $name, ?int $ignoreId = null): void
    {
        $query = Shift::withoutGlobalScopes()->where('company_id', $companyId)->where('name', $name);
        if ($ignoreId) {
            $query->where('id', '!=', $ignoreId);
        }
        if ($query->exists()) {
            throw \Illuminate\Validation\ValidationException::withMessages(['name' => __('يوجد شفت بنفس الاسم بالفعل.')]);
        }
    }

    private function companyGrace(int $companyId): int
    {
        return (int) \App\Support\CompanyContext::run($companyId, fn () => app(\App\Services\HrOperationalSettingsService::class)->grace());
    }

    /** @return array<int, int> */
    private function employeesOnShift(int $shiftId, int $companyId): array
    {
        $cycleIds = ShiftCycleShift::query()->where('shift_id', $shiftId)->pluck('shift_cycle_id')->unique()->values();

        return Employee::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->where(function ($query) use ($shiftId, $cycleIds): void {
                $query->where('shift_id', $shiftId);
                if ($cycleIds->isNotEmpty()) {
                    $query->orWhereIn('shift_cycle_id', $cycleIds);
                }
            })
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    /** @param array<int, int> $employeeIds */
    private function recalculate(int $companyId, array $employeeIds): void
    {
        if ($employeeIds === []) {
            return;
        }
        $metrics = app(AttendanceMetricsService::class);
        $payroll = app(PayrollRunService::class);
        foreach ($employeeIds as $employeeId) {
            $metrics->recalculateEmployee($employeeId);
        }
        foreach ($employeeIds as $employeeId) {
            $payroll->refreshEmployeeInOpenDrafts($employeeId);
        }
    }
}
