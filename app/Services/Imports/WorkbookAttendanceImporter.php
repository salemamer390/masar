<?php

namespace App\Services\Imports;

use App\Models\Attendance;
use App\Models\Employee;
use App\Services\HrOperationalSettingsService;
use App\Services\PayrollPeriodGuard;
use App\Services\PayrollRunService;
use Carbon\Carbon;

/** Imports attendance sheets found in a workbook after employee import. */
/**
 * When the user reviews the import, their confirmed per-sheet header row and
 * column mapping drive the parser directly; without a review the importer
 * falls back to its own header detection.
 */
class WorkbookAttendanceImporter
{
    private ?AttendanceImportEmployeeMatcher $employeeMatcher = null;
    public function __construct(
        private readonly SpreadsheetReader $reader,
        private readonly HrOperationalSettingsService $settings,
    ) {}

    public const MAPPABLE_FIELDS = ['code' => 'كود الموظف', 'name' => 'اسم الموظف', 'date' => 'التاريخ', 'in' => 'وقت الحضور', 'out' => 'وقت الانصراف'];

    /** Detected header row + field map for one sheet, exposed for the review UI. */
    public function detectConfig(array $rows): ?array
    {
        foreach ($rows as $number => $row) {
            $joined = $this->normalise(implode(' ', array_map(static fn ($value) => (string) $value, $row)));
            if (str_contains($joined, 'التاريخ') && (str_contains($joined, 'كودالموظف') || str_contains($joined, 'اسمالموظف'))) {
                return ['header_row' => (int) $number, 'headers' => array_map(static fn ($v) => (string) $v, $row), 'map' => $this->mapHeaders($row)];
            }
        }
        foreach ($rows as $number => $row) {
            if (count(array_filter($row, fn ($value) => trim((string) $value) !== '')) < 2) continue;
            return ['header_row' => (int) $number, 'headers' => array_map(static fn ($v) => (string) $v, $row), 'map' => $this->mapHeaders($row)];
        }

        return null;
    }

    public function import(string $path, string $extension, PayrollPeriodGuard $periodGuard, PayrollRunService $payrollRuns, ?array $onlySheets = null, ?array $configs = null): array
    {
        $this->employeeMatcher = new AttendanceImportEmployeeMatcher();
        $sheets = $this->reader->readAll($path, $extension);
        $imported = 0; $skipped = 0; $deferred = 0; $outOfPeriod = 0; $errors = []; $failures = []; $affected = []; $warnings = []; $punchBatch = null;
        foreach ($sheets as $sheet) {
            if ($onlySheets !== null && !in_array((string) $sheet['name'], $onlySheets, true)) continue;
            $config = $configs[$sheet['name']] ?? null;
            if ($config !== null) {
                $headerRow = (int) ($config['header_row'] ?? -1);
                $headers = $sheet['rows'][$headerRow] ?? [];
                $rows = array_filter($sheet['rows'] ?? [], fn ($unused, $line) => $line > $headerRow, ARRAY_FILTER_USE_BOTH);
                $map = array_map('intval', $config['map'] ?? []);
            } else {
                [$headers, $rows] = $this->splitHeader($sheet['rows'] ?? []);
                $map = $this->mapHeaders($headers);
            }
            if (!isset($map['code'], $map['in'], $map['out']) || (!isset($map['date']) && empty($config['default_date']))) {
                $errors[] = $sheet['name'] . ': أعمدة الحضور المطلوبة: كود الموظف، التاريخ، وقت الحضور، وقت الانصراف. أكمل الربط.';
                continue;
            }
            foreach ($rows as $line => $row) {
                try {
                    foreach (['code' => 'كود الموظف'] as $field => $label) {
                        if (blank($row[$map[$field] ?? -1] ?? null)) throw new \RuntimeException($label . ' مطلوب.');
                    }
                    $employee = $this->employee($row[$map['code'] ?? -1] ?? null, $row[$map['name'] ?? -1] ?? null);
                    if (!$employee) throw new \RuntimeException('لا يوجد موظف بالكود «' . (trim((string) ($row[$map['code'] ?? -1] ?? '')) === '' ? 'فارغ' : trim((string) ($row[$map['code'] ?? -1] ?? ''))) . '» والاسم «' . (trim((string) ($row[$map['name'] ?? -1] ?? '')) === '' ? 'فارغ' : trim((string) ($row[$map['name'] ?? -1] ?? ''))) . '» في هذه الشركة.');
                    if ($warning = app(ImportValueNormalizer::class)->nameWarning($employee->full_name, $row[$map['name'] ?? -1] ?? null)) { $warnings[] = "{$sheet['name']} / الصف {$line}: $warning"; }
                    $date = $this->date($row[$map['date'] ?? -1] ?? ($config['default_date'] ?? null));
                    if (!$date) throw new \RuntimeException('تاريخ الحضور غير صالح أو مفقود (في الملف: «' . (trim((string) ($row[$map['date'] ?? -1] ?? '')) === '' ? 'فارغ' : trim((string) ($row[$map['date'] ?? -1] ?? ''))) . '»).');
                    app(\App\Services\CurrentPayrollPeriodImportGuard::class)->ensureWithinCurrentPeriod($date, 'الحضور');
                    $periodGuard->ensureOpen($date); app(\App\Services\AttendancePeriodArchiveService::class)->ensureDateOpen($date);
                    $in = $this->time($row[$map['in'] ?? -1] ?? null);
                    $out = $this->time($row[$map['out'] ?? -1] ?? null);
                    if ((filled($row[$map['in'] ?? -1] ?? null) && !$in) || (filled($row[$map['out'] ?? -1] ?? null) && !$out)) throw new \RuntimeException('توقيت غير صالح: الحضور «' . (trim((string) ($row[$map['in'] ?? -1] ?? '')) === '' ? 'فارغ' : trim((string) ($row[$map['in'] ?? -1] ?? ''))) . '»، الانصراف «' . (trim((string) ($row[$map['out'] ?? -1] ?? '')) === '' ? 'فارغ' : trim((string) ($row[$map['out'] ?? -1] ?? ''))) . '»؛ لم يُستورد الصف.');
                    $status = 'Present';
                    if (!$in || !$out) {
                        // Missing punch or absence: never rejected. Kept as a punch error (أخطاء البصمات) for review; no attendance record is written.
                        $punchBatch ??= \App\Models\AttendanceImportBatch::create([
                            'company_id' => auth()->user()?->company_id ?? $employee->company_id, 'user_id' => auth()->id(),
                            'file_name' => basename($path), 'layout' => 'daily',
                            'original_data' => ['unit' => ['sheets' => []], 'map' => [], 'options' => [], 'sheets' => [], 'errors' => [], 'warnings' => []],
                        ]);
                        $punches = array_values(array_filter([
                            $in ? ['slot' => 'in', 'time' => $in, 'ref' => "{$sheet['name']} / الصف {$line}"] : null,
                            $out ? ['slot' => 'out', 'time' => $out, 'ref' => "{$sheet['name']} / الصف {$line}"] : null,
                        ]));
                        \App\Models\AttendanceImportDay::create([
                            'batch_id' => $punchBatch->id, 'employee_id' => $employee->id, 'work_date' => $date,
                            'original_punches' => $punches, 'current_punches' => $punches, 'issue' => 'missing', 'resolution' => 'pending',
                        ]);
                        $deferred++;
                        continue;
                    }
                    $metrics = app(\App\Services\AttendanceMetricsService::class)->metrics($employee, $in, $out, $status, $date);
                    Attendance::updateOrCreate(
                        ['employee_id' => $employee->id, 'attendance_date' => $date],
                        ['check_in' => $in, 'check_out' => $out, ...$metrics, 'source' => 'import', 'approval_status' => 'Approved']
                    );
                    $affected[] = (int) $employee->id;
                    $imported++;
                } catch (\Throwable $exception) {
                    $skipped++;
                    if ($exception instanceof OutsidePayrollPeriodException) $outOfPeriod++;
                    if (count($errors) < 25) $errors[] = "{$sheet['name']} / الصف {$line}: {$exception->getMessage()}";
                    if (count($failures) < 100) $failures[] = ['sheet' => $sheet['name'], 'line' => $line, 'headers' => array_map(static fn ($v) => (string) $v, $headers), 'values' => array_map(static fn ($v) => (string) $v, $row), 'errors' => [$exception->getMessage()], 'reason_code' => $exception instanceof OutsidePayrollPeriodException ? 'outside_payroll_period' : null];
                }
            }
        }
        if ($deferred > 0) $warnings[] = "يوجد {$deferred} يومًا ببصمات ناقصة (حضور أو انصراف غير مسجّل). لم تُرفض، وستُنقل إلى صفحة الحضور والانصراف ضمن «أخطاء البصمات» للمراجعة.";
        foreach (array_unique($affected) as $employeeId) $payrollRuns->refreshEmployeeInOpenDrafts($employeeId);
        return compact('imported', 'skipped', 'errors', 'failures', 'warnings', 'deferred') + ['out_of_period_count' => $outOfPeriod];
    }

    private function splitHeader(array $rows): array
    {
        foreach ($rows as $number => $row) {
            $joined = $this->normalise(implode(' ', array_map(static fn ($value) => (string) $value, $row)));
            if (str_contains($joined, 'التاريخ') && (str_contains($joined, 'كودالموظف') || str_contains($joined, 'اسمالموظف'))) {
                return [$row, array_filter($rows, fn ($unused, $key) => $key > $number, ARRAY_FILTER_USE_BOTH)];
            }
        }
        foreach ($rows as $number => $row) {
            if (count(array_filter($row, fn ($value) => trim((string) $value) !== '')) < 2) continue;
            return [$row, array_filter($rows, fn ($unused, $key) => $key > $number, ARRAY_FILTER_USE_BOTH)];
        }
        return [[], []];
    }

    private function mapHeaders(array $headers): array
    {
        // Adapt canonical names only. Keep this importer's supported layout
        // and last-column-wins behavior unchanged; raw punches stay unsupported.
        $names = ['employee_code' => 'code', 'employee_name' => 'name', 'date' => 'date', 'check_in' => 'in', 'check_out' => 'out'];
        $aliases = [];
        $shared = AttendanceHeaderDictionary::forHeaders($headers);
        foreach ($names as $canonical => $field) $aliases[$field] = $shared[$canonical];
        $map = [];
        foreach ($headers as $index => $header) {
            $key = $this->normalise($header);
            foreach ($aliases as $field => $values) if (in_array($key, array_map(fn ($value) => $this->normalise($value), $values), true)) { $map[$field] = $index; break; }
        }
        return $map;
    }

    private function employee(mixed $code, mixed $name): ?Employee
    {
        if (filled($code)) {
            $code = app(ImportValueNormalizer::class)->identifier((string) $code);
            $employee = ($this->employeeMatcher ??= new AttendanceImportEmployeeMatcher())->byCode($code);
            // A supplied code is a load-bearing identifier: an unknown code is
            // rejected with an explicit reason, never swapped for a name match.
            if (!$employee) throw new \RuntimeException('كود الموظف «' . $code . '» غير موجود في الشركة.');
            if (filled($name) && $this->person($employee->full_name) !== $this->person($name)) throw new \RuntimeException('كود الموظف لا يطابق الاسم.');
            return $employee;
        }
        if (!filled($name)) return null;
        // A bare name matches only when it identifies exactly one employee of
        // the company (the tenant global scope applies) - duplicates and
        // conflicts are rejected and parked for review, never silently picked.
        $matches = Employee::where('full_name', trim((string) $name))->get();
        if ($matches->count() > 1) throw new \RuntimeException('الاسم يطابق أكثر من موظف؛ حدّد كود الموظف بدلًا من التخمين.');
        return $matches->first();
    }

    private function normalise(mixed $value): string { return app(ImportValueNormalizer::class)->key((string) $value); }
    private function person(mixed $value): string { return app(ImportValueNormalizer::class)->key((string) $value); }
    private function date(mixed $value): ?string { return ImportDateParser::toDate($value); }
    private function time(mixed $value): ?string { return app(ImportValueNormalizer::class)->time($value); }
    private function late(?string $value, string $start): int { if (!$value) return 0; return max(0, Carbon::parse($value)->diffInMinutes(Carbon::parse($start), false) * -1); }
    private function early(?string $value, string $end): int { if (!$value) return 0; return max(0, Carbon::parse($end)->diffInMinutes(Carbon::parse($value), false)); }
    private function worked(?string $in, ?string $out): ?float { if (!$in || !$out) return null; return round(Carbon::parse($in)->diffInMinutes(Carbon::parse($out)) / 60, 2); }
}
