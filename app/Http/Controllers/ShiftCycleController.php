<?php

namespace App\Http\Controllers;

use App\Models\Employee;
use App\Models\Shift;
use App\Models\ShiftCycle;
use App\Models\ShiftCycleShift;
use App\Services\AttendanceMetricsService;
use App\Services\PayrollRunService;
use App\Services\ShiftScheduleService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * «دورات الشفتات»: a named, ordered list of shifts with a length in days for
 * each, anchored on a start date and repeating with no end date.
 */
class ShiftCycleController extends Controller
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
        $cycles = $this->schedule->cycles($companyId);
        if ($search !== '') {
            $cycles = $cycles->filter(fn (ShiftCycle $cycle) => mb_stripos($cycle->name, $search) !== false)->values();
        }

        $all = $this->schedule->cycles($companyId);
        $longest = $all->map(fn (ShiftCycle $cycle) => $cycle->durationDays())->max() ?? 0;

        return view('shift-cycles.index', [
            'cycles' => $cycles,
            'totalCycles' => $all->count(),
            'longestCycle' => (int) $longest,
            'shifts' => $this->schedule->shifts($companyId),
            'search' => $search,
        ]);
    }

    public function store(Request $request)
    {
        $companyId = (int) $request->user()->company_id;
        $data = $this->validated($request, $companyId);
        $this->assertNameFree($companyId, $data['name']);

        DB::transaction(function () use ($companyId, $data): void {
            $cycle = ShiftCycle::create([
                'company_id' => $companyId,
                'name' => $data['name'],
                'start_date' => $data['start_date'],
            ]);
            $this->saveEntries($cycle, $data['entries']);
        });
        $this->schedule->flush();

        return back()->with('toast', __('تمت إضافة الدورة.'));
    }

    public function update(Request $request, ShiftCycle $cycle)
    {
        $companyId = (int) $request->user()->company_id;
        $data = $this->validated($request, $companyId);
        $this->assertNameFree($companyId, $data['name'], (int) $cycle->id);

        DB::transaction(function () use ($cycle, $data): void {
            $cycle->update(['name' => $data['name'], 'start_date' => $data['start_date']]);
            ShiftCycleShift::where('shift_cycle_id', $cycle->id)->delete();
            $this->saveEntries($cycle, $data['entries']);
        });
        $this->schedule->flush();

        $employeeIds = Employee::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->where('shift_cycle_id', $cycle->id)
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();
        $this->recalculate($employeeIds);

        return back()->with('toast', __('تم تحديث الدورة واتحدثت حسابات الموظفين عليها.'));
    }

    public function destroy(Request $request, ShiftCycle $cycle)
    {
        $companyId = (int) $request->user()->company_id;
        $employees = Employee::withoutGlobalScopes()->where('company_id', $companyId)->where('shift_cycle_id', $cycle->id)->count();
        if ($employees > 0) {
            return back()->withErrors(['cycle' => __('الدورة مسندة لـ :count موظف. غيّر دوامهم الأول وبعدين احذفها.', ['count' => $employees])]);
        }

        DB::transaction(function () use ($cycle): void {
            ShiftCycleShift::where('shift_cycle_id', $cycle->id)->delete();
            $cycle->delete();
        });
        $this->schedule->flush();

        return back()->with('toast', __('تم حذف الدورة.'));
    }

    /** @return array{name:string,start_date:string,entries:array<int, array{shift_id:int,days:int}>} */
    private function validated(Request $request, int $companyId): array
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'start_date' => ['required', 'date'],
            'entries' => ['required', 'array', 'min:1'],
            'entries.*.shift_id' => ['required', 'integer'],
            'entries.*.days' => ['required', 'integer', 'min:1', 'max:366'],
        ], [], [
            'name' => __('اسم الدورة'),
            'start_date' => __('تاريخ بداية الدورة'),
            'entries' => __('شفتات الدورة'),
            'entries.*.shift_id' => __('الشفت'),
            'entries.*.days' => __('مدة الشفت'),
        ]);

        $companyShiftIds = Shift::withoutGlobalScopes()->where('company_id', $companyId)->pluck('id')->map(fn ($id) => (int) $id)->all();
        $entries = [];
        foreach (array_values($data['entries']) as $entry) {
            $shiftId = (int) $entry['shift_id'];
            if (!in_array($shiftId, $companyShiftIds, true)) {
                throw \Illuminate\Validation\ValidationException::withMessages(['entries' => __('الشفت المختار مش ضمن شفتات الشركة.')]);
            }
            $entries[] = ['shift_id' => $shiftId, 'days' => max(1, (int) $entry['days'])];
        }

        return [
            'name' => trim($data['name']),
            'start_date' => Carbon::parse($data['start_date'])->toDateString(),
            'entries' => $entries,
        ];
    }

    /** @param array<int, array{shift_id:int,days:int}> $entries */
    private function saveEntries(ShiftCycle $cycle, array $entries): void
    {
        foreach ($entries as $index => $entry) {
            ShiftCycleShift::create([
                'shift_cycle_id' => $cycle->id,
                'shift_id' => $entry['shift_id'],
                'position' => $index + 1,
                'days' => $entry['days'],
            ]);
        }
    }

    private function assertNameFree(int $companyId, string $name, ?int $ignoreId = null): void
    {
        $query = ShiftCycle::withoutGlobalScopes()->where('company_id', $companyId)->where('name', $name);
        if ($ignoreId) {
            $query->where('id', '!=', $ignoreId);
        }
        if ($query->exists()) {
            throw \Illuminate\Validation\ValidationException::withMessages(['name' => __('يوجد دورة بنفس الاسم بالفعل.')]);
        }
    }

    /** @param array<int, int> $employeeIds */
    private function recalculate(array $employeeIds): void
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
