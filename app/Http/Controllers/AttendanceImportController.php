<?php

namespace App\Http\Controllers;

use App\Models\ActivityLog;
use App\Models\Attendance;
use App\Models\Employee;
use App\Services\AttendanceMetricsService;
use App\Services\AttendancePeriodArchiveService;
use App\Services\HrOperationalSettingsService;
use App\Services\Imports\AttendanceSheetAnalyzer;
use App\Services\Imports\PunchAggregator;
use App\Services\Imports\ImportValueNormalizer;
use App\Services\Imports\AttendanceImportEmployeeMatcher;
use App\Services\Imports\DeviceAttlogReader;
use App\Services\Imports\SpreadsheetReader;
use App\Services\PayrollPeriodGuard;
use App\Services\PayrollRunService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Attendance import with a mandatory preview: the workbook is analyzed, the
 * detected sheets/columns are shown for confirmation or remapping, and only
 * the confirmed unit is written. A preview key binds the commit to the exact
 * unit + mapping + options the user last reviewed; any change forces a fresh
 * preview. Tokens are bound to the uploading user and company, expire after
 * 30 minutes, and are consumed once. Existing records are never overwritten
 * silently: the preview counts them and requires explicit confirmation.
 */
class AttendanceImportController extends Controller
{
    private const TOKEN_TTL_MINUTES = 30;

    /** Marks a temp import that came from a fingerprint device export (.dat ATTLOG). */
    private const SOURCE_ATTLOG = 'zkteco_attlog';

    private array $normalizationWarnings = [];
    private ?AttendanceImportEmployeeMatcher $employeeMatcher = null;

    public function __construct(
        private readonly SpreadsheetReader $reader,
        private readonly HrOperationalSettingsService $settings,
        private readonly AttendanceSheetAnalyzer $analyzer,
        private readonly DeviceAttlogReader $attlog,
    ) {}

    public function preview(Request $request)
    {
        $request->validate([
            // The type is decided by the file's content, not its extension: an Excel workbook,
            // a delimited text file, or the .dat ATTLOG export of a fingerprint device.
            'file' => ['required_without:import_token', 'file', 'max:20480'],
            'import_source' => ['nullable', 'string', 'in:excel,device'],
            'import_token' => ['nullable', 'uuid'],
        ]);

        $selectedUnit = null;
        $postedMap = null;
        $postedOptions = null;
        if ($request->hasFile('file')) {
            $this->purgeStaleImports();
            $file = $request->file('file');
            $declaredSource = (string) $request->input('import_source', '');
            try {
                [$sheets, $storedExtension, $source, $deviceStats] = $this->readUploadedFile((string) $file->getRealPath(), $declaredSource);
            } catch (\Throwable $exception) {
                return $this->previewFailure($request, __('تعذر قراءة الملف: ') . $exception->getMessage());
            }
            $token = (string) Str::uuid();
            // A device export is streamed straight into the CSV the pipeline re-reads, so a large
            // export never has to sit in memory; workbooks are kept as uploaded.
            if ($source === self::SOURCE_ATTLOG) {
                Storage::disk('local')->makeDirectory('imports');
                $this->attlog->parseToCsv((string) $file->getRealPath(), Storage::disk('local')->path("imports/{$token}.{$storedExtension}"));
            } else {
                Storage::disk('local')->put("imports/{$token}.{$storedExtension}", (string) file_get_contents($file->getRealPath()));
            }
            Storage::disk('local')->put("imports/{$token}.json", json_encode([
                'company_id' => (int) $request->user()->company_id,
                'user_id' => (int) $request->user()->id,
                'file_name' => $file->getClientOriginalName(),
                'source' => $source,
                'declared_source' => $declaredSource !== '' ? $declaredSource : null,
                'device_stats' => $deviceStats,
                'created_at' => now()->toIso8601String(),
            ]));
            $fileName = $file->getClientOriginalName();
        } else {
            $this->purgeStaleImports();
            $token = (string) $request->input('import_token');
            $temp = $this->loadTempImport($token, $request);
            if (!$temp) {
                return redirect()->route('attendance.index')->withErrors(['file' => __('انتهت صلاحية المعاينة. أعد رفع الملف.')]);
            }
            [$sheets, $fileName] = $temp;
            $selectedUnit = $request->input('unit');
            $postedMap = $this->sanitisePostedMap($request->input('map', []));
            $postedOptions = $this->sanitisePostedOptions($request->input('options', []));
        }

        $analysis = $this->analyzer->analyze($sheets);
        [$units, $skipped] = $this->buildUnits($analysis, $sheets);
        if (!$units) {
            $this->deleteTempImport($token);
            $reasons = collect($skipped)->map(fn ($s) => "ورقة «{$s['name']}»: {$s['skip_reason']}")->implode(' ');
            return $this->previewFailure($request, __('لم يُعثر على ورقة حضور قابلة للاستيراد. ') . $reasons);
        }
        // Upload-progress request: the file is stored and valid, hand the token back and let the page
        // navigate to the normal preview (same POST-with-token flow the preview form already uses).
        if ($request->hasFile('file') && $request->header('X-Import-Upload') === '1') {
            return response()->json(['import_token' => $token]);
        }
        return $this->renderPreview($token, $fileName, $units, $skipped, $sheets, $selectedUnit, $postedMap, $postedOptions);
    }

    /** Errors go back as JSON for the upload-progress request, and as a normal flash otherwise. */
    private function previewFailure(Request $request, string $message)
    {
        if ($request->ajax() || $request->expectsJson() && !$request->accepts('text/html')) {
            return response()->json(['message' => $message, 'errors' => ['file' => [$message]]], 422);
        }
        return back()->withErrors(['file' => $message]);
    }

    /**
     * Decide what the uploaded file is from its content and read it into the
     * sheet shape the rest of the import uses. The type the user picked in the
     * modal is only a hint: content decides, so a file picked through the wrong
     * choice still imports instead of failing.
     *
     * @return array{0: array<int, array{name: string, rows: array<int, array<int, string>>, device?: string}>, 1: string, 2: string, 3: ?array}
     */
    private function readUploadedFile(string $path, string $declaredSource = ''): array
    {
        $head = (string) @file_get_contents($path, false, null, 0, 4096);
        if ($head === '') {
            throw new \RuntimeException('الملف فارغ.');
        }

        if (str_starts_with($head, "PK\x03\x04")) {
            return [$this->reader->readAll($path, 'xlsx'), 'xlsx', 'workbook', null];
        }

        if ($this->attlog->looksLikeAttlog($path)) {
            // Only a sample of rows is kept in memory; the counts cover the whole file.
            $parsed = $this->attlog->parse($path, DeviceAttlogReader::SAMPLE_ROWS);
            return [[[
                'name' => DeviceAttlogReader::SHEET_NAME,
                'rows' => $parsed['rows'],
                'device' => self::SOURCE_ATTLOG,
            ]], 'csv', self::SOURCE_ATTLOG, [
                'punches' => $parsed['punches'],
                'pins' => $parsed['pins'],
                'skipped' => $parsed['skipped'],
                'first_at' => $parsed['first_at'],
                'last_at' => $parsed['last_at'],
            ]];
        }

        // A binary device file (a real .dat that is not the text export) must never be read as text.
        if (str_contains($head, "\0") || preg_match('/[\x01-\x08\x0B\x0C\x0E-\x1F]/', $head)) {
            throw new \RuntimeException('هذا الملف ليس ملف تصدير بصمات مدعومًا من الجهاز. صدّر البصمات من برنامج الجهاز بصيغة .dat النصية أو Excel ثم أعد المحاولة.');
        }

        if ($declaredSource === 'device') {
            throw new \RuntimeException('الملف ليس ملف بصمات نصيًا من الجهاز: لم يُعثر فيه على بصمات بالصيغة المتوقعة (كود، تاريخ ووقت، نوع البصمة). صدّره من برنامج الجهاز بصيغة .dat النصية أو استخدم «استيراد من ملف Excel».');
        }

        return [$this->reader->readAll($path, 'csv'), 'csv', 'workbook', null];
    }

    public function store(Request $request, PayrollPeriodGuard $periodGuard, PayrollRunService $payrollRuns)
    {
        $validated = $request->validate([
            'import_token' => ['required', 'uuid'],
            'unit' => ['required', 'string'],
            'map' => ['nullable', 'array'],
            'options' => ['nullable', 'array'],
            'preview_key' => ['nullable', 'string', 'size:64'],
        ]);

        $this->purgeStaleImports();
        $token = $validated['import_token'];

        $lock = Cache::lock('attendance-import:' . $token, 60);
        if (!$lock->get()) {
            return redirect()->route('attendance.index')->withErrors(['file' => __('استيراد هذا الملف قيد التنفيذ بالفعل. انتظر ثوانيًا ثم أعد المحاولة.')]);
        }

        try {
            // Loaded inside the lock: a consumed token can never be replayed by a concurrent request.
            $temp = $this->loadTempImport($token, $request);
            if (!$temp) {
                return redirect()->route('attendance.index')->withErrors(['file' => __('انتهت صلاحية المعاينة. أعد رفع الملف.')]);
            }
            [$sheets, $fileName] = $temp;
            $analysis = $this->analyzer->analyze($sheets);
            [$units, $skipped] = $this->buildUnits($analysis, $sheets);
            $unit = collect($units)->firstWhere('key', $validated['unit']);
            if (!$unit) {
                $this->deleteTempImport($token);
                return redirect()->route('attendance.index')->withErrors(['file' => __('اختيار الورقة لم يعد صالحًا. أعد رفع الملف.')]);
            }

            $postedMap = $this->sanitisePostedMap($validated['map'] ?? []);
            $postedOptions = $this->sanitisePostedOptions($validated['options'] ?? []);
            $map = $this->applyPostedMap($unit['map'], $postedMap, count($unit['headers']));
            $options = $this->normaliseOptions($postedOptions);

            // The commit must match the exact interpretation last shown to the user.
            if (!hash_equals($this->previewKey($token, $unit['key'], $map, $options), (string) $request->input('preview_key', ''))) {
                return $this->renderPreview($token, $fileName, $units, $skipped, $sheets, $unit['key'], $postedMap, $postedOptions,
                    'تغيّرت الورقة أو التعيين بعد آخر معاينة، والمعاينة اتحدّثت دلوقتي. راجعها ثم اضغط «اعتماد واستيراد».');
            }
            if ($error = $this->validateMapForLayout($unit['layout'], $map, $options)) {
                return $this->renderPreview($token, $fileName, $units, $skipped, $sheets, $unit['key'], $postedMap, $postedOptions, $error);
            }
            if ($this->unitHasAmbiguousDates($unit, $map, $sheets) && $options['date_format'] === '') {
                return $this->renderPreview($token, $fileName, $units, $skipped, $sheets, $unit['key'], $postedMap, $postedOptions,
                    'الورقة تحتوي تواريخ نصية غامضة مثل 03/04/2026. ارجع لخطوة الأوراق وحدد «تنسيق التاريخ النصي»، والمعاينة بتتحدّث لوحدها بعد الاختيار.');
            }

            $unit['map'] = $map;
            [$rows, $parseErrors] = $this->parseUnit($unit, $map, $sheets, $options);

            // Existing records are never replaced silently.
            $overwriteStats = $this->overwriteStats($rows);
            if ($overwriteStats['total'] > 0) abort_unless($request->user()->hasPermission('attendance.edit'),403);
            if ($overwriteStats['total'] > 0 && !$options['overwrite']) {
                return $this->renderPreview($token, $fileName, $units, $skipped, $sheets, $unit['key'], $postedMap, $postedOptions,
                    "سيُحدَّث {$overwriteStats['total']} سجلًا موجودًا"
                    . ($overwriteStats['manual'] ? " (منها {$overwriteStats['manual']} مُدخل يدويًا أو معتمد)" : '')
                    . '. علّم على «أؤكد تحديث» في نفس الرسالة فوق، ثم اضغط «اعتماد واستيراد».');
            }

            $batch = \App\Models\AttendanceImportBatch::create([
                'company_id' => $request->user()->company_id, 'user_id' => $request->user()->id,
                'file_name' => $fileName, 'layout' => $unit['layout'],
                'original_data' => ['unit' => $unit, 'map' => $map, 'options' => $options, 'sheets' => array_values(array_map(fn ($sheet) => $sheets[$sheet['index']], $unit['sheets'])), 'errors' => $parseErrors, 'warnings' => array_values(array_unique($this->normalizationWarnings))],
            ]);
            $deferred = 0; $imported = 0; $skippedRows = 0; $errors = $parseErrors; $affectedEmployeeIds = [];
            // تحذيرات لا تمنع الاستيراد: وحدات أخرى في نفس الملف، صفوف مكررة، وموظف غير نشط.
            $importWarnings = [];
            $otherUnits = [];
            foreach ($units as $candidate) {
                if ($candidate['key'] === $unit['key']) continue;
                $names = array_map(fn ($sheet) => (string) ($sheet['name'] ?? ''), $candidate['sheets']);
                $otherUnits[] = implode('، ', array_filter($names)) ?: __('وحدة أخرى');
            }
            if ($otherUnits) {
                $importWarnings[] = __('الملف فيه :count وحدة، واستُوردت واحدة فقط. لاستيراد الباقي أعد رفع نفس الملف واختر: :list.', [
                    'count' => count($units), 'list' => implode(' · ', $otherUnits),
                ]);
            }
            $seenKeys = [];
            $inactiveSeen = [];
            $duplicateRefs = [];
            $importedKeys = [];
            foreach ($rows as $row) {
                try {
                    DB::transaction(function () use ($row, $batch, &$seenKeys, &$duplicateRefs, &$affectedEmployeeIds) {
                        $periodGuard = app(PayrollPeriodGuard::class);
                        $periodGuard->ensureOpen($row['date']);
                        app(AttendancePeriodArchiveService::class)->ensureDateOpen($row['date']);
                        $punches = $row['punches'] ?? array_values(array_filter([
                            $row['check_in'] ? ['slot' => 'in', 'time' => $row['check_in'], 'ref' => $row['ref']] : null,
                            $row['check_out'] ? ['slot' => 'out', 'time' => $row['check_out'], 'ref' => $row['ref']] : null,
                        ]));
                        $issue = $row['issue'] ?? (($row['check_in'] || $row['check_out']) && (!$row['check_in'] || !$row['check_out']) ? 'missing' : null);
                        $rowKey = (int) $row['employee']->id . '|' . (string) $row['date'];
                        if (isset($seenKeys[$rowKey])) {
                            $duplicateRefs[] = (string) ($row['ref'] ?? $rowKey);
                        }
                        $seenKeys[$rowKey] = true;
                        $lineage = \App\Models\AttendanceImportDay::create([
                            'batch_id' => $batch->id, 'employee_id' => $row['employee']->id, 'work_date' => $row['date'],
                            'original_punches' => $punches, 'current_punches' => $punches,
                            'issue' => $issue, 'resolution' => $issue ? 'pending' : 'resolved',
                        ]);
                        if ($issue === 'extra' || !empty($row['incomplete'])) return; // saved for explicit review; never silently reduce 3+ punches
                        $metrics = app(AttendanceMetricsService::class)->metrics($row['employee'], $row['check_in'], $row['check_out'], $row['status'], $row['date']);
                        $attendance = Attendance::updateOrCreate(
                            ['employee_id' => $row['employee']->id, 'attendance_date' => $row['date']],
                            ['check_in' => $row['check_in'], 'check_out' => $row['check_out'], ...$metrics, 'source' => 'import', 'approval_status' => 'Approved', 'approved_by' => null, 'approved_at' => null]
                        );
                        $lineage->update(['attendance_id' => $attendance->id]);
                        $affectedEmployeeIds[] = (int) $row['employee']->id;
                    });
                    $rowKey = (int) $row['employee']->id . '|' . (string) $row['date'];
                    if (($row['issue'] ?? null) !== 'extra' && empty($row['incomplete'])) {
                        if (!isset($importedKeys[$rowKey])) { $importedKeys[$rowKey] = true; $imported++; }
                    } else {
                        if (!isset($importedKeys[$rowKey])) { $importedKeys[$rowKey] = true; $deferred++; }
                    }
                    $statusName = (string) ($row['employee']->status?->name ?? '');
                    if ($statusName !== '' && in_array($statusName, \App\Models\Employee::INACTIVE_STATUS_NAMES, true) && !isset($inactiveSeen[$row['employee']->id])) {
                        $inactiveSeen[$row['employee']->id] = true;
                        $importWarnings[] = __('الموظف «:name» حالته :status — سُجّل حضوره بالرغم من ذلك. راجع السجل.', ['name' => $row['employee']->full_name, 'status' => arabic_label($statusName)]);
                    }
                } catch (\Throwable $exception) {
                    $skippedRows++;
                    $errors[] = "{$row['ref']}: {$exception->getMessage()}";
                }
            }

            if (!empty($duplicateRefs)) {
                $importWarnings[] = __('صفوف مكررة لنفس الموظف واليوم (:count): :refs — احتُسب آخر صف فقط.', [
                    'count' => count($duplicateRefs), 'refs' => implode(' · ', array_slice(array_unique($duplicateRefs), 0, 10)),
                ]);
            }

            $refreshWarnings = 0;
            foreach (array_unique($affectedEmployeeIds) as $employeeId) {
                try {
                    $payrollRuns->refreshEmployeeInOpenDrafts($employeeId);
                } catch (\Throwable $exception) {
                    $refreshWarnings++;
                }
            }
            if ($refreshWarnings > 0) {
                $errors[] = "تعذر تحديث مسودات الرواتب المفتوحة لـ {$refreshWarnings} موظفًا؛ السجلات استُوردت، أعد حساب المسودات يدويًا.";
            }

            $this->deleteTempImport($token);
            ActivityLog::record('attendance_import', 'Attendance records imported.', null, null, ['imported' => $imported, 'skipped' => $skippedRows, 'refresh_warnings' => $refreshWarnings, 'errors' => $errors], 'attendance');
            $message = "تم استيراد {$imported} سجل حضور"
                . ($deferred ? " ونقل {$deferred} يومًا ببصمات ناقصة إلى صفحة الحضور والانصراف ضمن «أخطاء البصمات»" : '')
                . ($skippedRows ? " وتخطي {$skippedRows} سجل بأخطاء" : '')
                . ($refreshWarnings ? " مع تنبيه في تحديث مسودات الرواتب" : '') . '.';
            $reportToken = (string) Str::uuid();
            Storage::disk('local')->put("imports/{$reportToken}.json", json_encode([
                'company_id' => (int) $request->user()->company_id, 'user_id' => (int) $request->user()->id,
                'created_at' => now()->toIso8601String(),
            ]));
            Storage::disk('local')->put("imports/{$reportToken}.report", encrypt([
                'fileName' => $fileName, 'message' => $message, 'imported' => $imported,
                'deferred' => $deferred, 'failed' => $skippedRows, 'error_count' => count($errors),
                'errors' => array_slice($errors, 0, 25),
                'warnings' => array_values(array_unique(array_merge($this->normalizationWarnings, $importWarnings))),
                'export' => $this->errorExportRows($errors, $unit, $sheets),
                'batch_id' => $batch->id,
            ]));
            if ($request->input('wizard') === '1') return redirect()->route('attendance.import.result', $reportToken);
            return redirect()->route('attendance.index')->with('toast', $message)->with('attendance_import_errors', array_slice($errors, 0, 25))
                ->with('attendance_import_report', route('attendance.import.result', $reportToken));
        } finally {
            $lock->release();
        }
    }

    /** Download every validation message with the assigned source cells. Never re-imports data. */
    public function rejected(Request $request)
    {
        $request->validate(['import_token' => ['required', 'uuid'], 'unit' => ['required', 'string'], 'map' => ['nullable', 'array'], 'options' => ['nullable', 'array']]);
        $temp = $this->loadTempImport((string) $request->input('import_token'), $request);
        abort_unless($temp, 410, __('انتهت صلاحية الملف. أعد رفعه.'));
        [$sheets] = $temp;
        [$units] = $this->buildUnits($this->analyzer->analyze($sheets), $sheets);
        $unit = collect($units)->firstWhere('key', $request->input('unit'));
        abort_unless($unit, 422);
        $map = $this->applyPostedMap($unit['map'], $this->sanitisePostedMap($request->input('map', [])), count($unit['headers']));
        $options = $this->normaliseOptions($this->sanitisePostedOptions($request->input('options', [])));
        $unit['map'] = $map;
        [, $errors] = $this->parseUnit($unit, $map, $sheets, $options);
        return $this->downloadErrorRows($this->errorExportRows($errors, $unit, $sheets));
    }

    public function result(Request $request, string $token)
    {
        $report = $this->loadReport($request, $token);
        return response()->view('attendance.import-result', ['report' => $report, 'reportToken' => $token])->header('Cache-Control', 'private, no-store');
    }

    public function resultRejected(Request $request, string $token)
    {
        return $this->downloadErrorRows($this->loadReport($request, $token)['export']);
    }

    private function loadReport(Request $request, string $token): array
    {
        abort_unless(Str::isUuid($token), 404);
        $disk = Storage::disk('local');
        $meta = $disk->exists("imports/{$token}.json") ? json_decode($disk->get("imports/{$token}.json"), true) : null;
        abort_unless(is_array($meta) && (int) ($meta['company_id'] ?? 0) === (int) $request->user()->company_id
            && (int) ($meta['user_id'] ?? 0) === (int) $request->user()->id, 404);
        abort_if(Carbon::parse($meta['created_at'])->lt(now()->subMinutes(self::TOKEN_TTL_MINUTES)), 410, __('انتهت صلاحية تقرير الاستيراد. راجع سجل الاستيراد.'));
        abort_unless($disk->exists("imports/{$token}.report"), 404);
        return decrypt($disk->get("imports/{$token}.report"));
    }

    private function downloadErrorRows(array $rows)
    {
        $path = tempnam(sys_get_temp_dir(), 'attendance-rejected-');
        (new \App\Services\Imports\XlsxWriter())->write($path, ['الورقة / الصف', 'سبب الرفض أو المراجعة', 'قيم الأعمدة المرتبطة'], $rows);
        return response()->download($path, 'attendance-rejected.xlsx', ['Cache-Control' => 'private, no-store'])->deleteFileAfterSend(true);
    }

    private function errorExportRows(array $errors, array $unit, array $sheets): array
    {
        $result = [];
        foreach ($errors as $error) {
            $source = ''; $values = [];
            if (preg_match('/«(.+?)»\s*\/\s*الصف (\d+)/u', $error, $match)) {
                $source = $match[1] . ' / ' . $match[2];
                $sheet = collect($sheets)->firstWhere('name', $match[1]);
                $row = $sheet['rows'][(int) $match[2]] ?? [];
                foreach ($unit['map'] as $field => $index) {
                    $values[] = ($this->fieldLabels()[$field] ?? $field) . ': ' . ($row[$index] ?? '');
                }
            }
            $result[] = [$source, (string) $error, implode(' | ', $values)];
        }
        return $result;
    }

    /** Render the preview page; posted map/options overrides drive the shown stats/sample for the selected unit. */
    private function renderPreview(string $token, string $fileName, array $units, array $skipped, array $sheets, ?string $selectedUnit, ?array $postedMap, ?array $postedOptions, ?string $error = null)
    {
        $selected = collect($units)->firstWhere('key', $selectedUnit) ?? $units[0];
        foreach ($units as &$unit) {
            $unit['options'] = [];
            if ($postedMap !== null && $unit['key'] === $selected['key']) {
                $unit['map'] = $this->applyPostedMap($unit['map'], $postedMap, count($unit['headers']));
            }
            if ($postedOptions !== null && $unit['key'] === $selected['key']) {
                $unit['options'] = $this->normaliseOptions($postedOptions);
            }
            $unit['preview'] = $this->previewUnit($unit, $sheets);
        }
        unset($unit);
        $selected = collect($units)->firstWhere('key', $selected['key']);
        return response()->view('attendance.import-preview', [
            'token' => $token,
            'fileName' => $fileName,
            'units' => $units,
            'skipped' => $skipped,
            'fields' => AttendanceSheetAnalyzer::MAPPABLE_FIELDS,
            'fieldLabels' => $this->fieldLabels(),
            'selectedUnit' => $selected['key'],
            'previewKey' => $this->previewKey($token, $selected['key'], $selected['map'], $this->normaliseOptions($selected['options'] ?? [])),
            'error' => $error,
        ], $error ? 422 : 200);
    }

    /** @return array{0: array, 1: string}|null sheets + original file name when the token is valid for this user. */
    private function loadTempImport(string $token, Request $request): ?array
    {
        $file = collect(Storage::disk('local')->files('imports'))->first(fn ($f) => str_starts_with(basename($f), $token . '.') && in_array(pathinfo($f, PATHINFO_EXTENSION), ['xlsx', 'csv', 'txt'], true));
        $metaRaw = Storage::disk('local')->exists("imports/{$token}.json") ? Storage::disk('local')->get("imports/{$token}.json") : null;
        $meta = $metaRaw ? json_decode($metaRaw, true) : null;
        if (!$file || !is_array($meta)) return null;
        if ((int) ($meta['company_id'] ?? 0) !== (int) $request->user()->company_id) return null;
        if ((int) ($meta['user_id'] ?? 0) !== (int) $request->user()->id) return null;
        try { $createdAt = isset($meta['created_at']) ? Carbon::parse($meta['created_at']) : null; } catch (\Throwable) { $createdAt = null; }
        if (!$createdAt || $createdAt->lt(now()->subMinutes(self::TOKEN_TTL_MINUTES))) {
            $this->deleteTempImport($token);
            return null;
        }
        $isDevice = ($meta['source'] ?? '') === self::SOURCE_ATTLOG;
        try {
            // A device export is one line per punch: far more rows than a workbook, so the CSV row cap is raised.
            $reader = $isDevice ? new SpreadsheetReader(DeviceAttlogReader::MAX_PUNCHES + 100) : $this->reader;
            $sheets = $reader->readAll(Storage::disk('local')->path($file), pathinfo($file, PATHINFO_EXTENSION));
        } catch (\Throwable) {
            $this->deleteTempImport($token);
            return null;
        }
        if ($isDevice) {
            foreach ($sheets as &$sheet) {
                $sheet['device'] = self::SOURCE_ATTLOG;
                $sheet['device_stats'] = $meta['device_stats'] ?? null;
            }
            unset($sheet);
        }
        return [$sheets, (string) ($meta['file_name'] ?? basename($file))];
    }

    private function deleteTempImport(string $token): void
    {
        foreach (Storage::disk('local')->files('imports') as $file) {
            if (str_starts_with(basename($file), $token . '.')) Storage::disk('local')->delete($file);
        }
    }

    /** Abandoned previews leave private workbooks on disk; pruned on import requests and hourly by the scheduler. */
    private function purgeStaleImports(): void
    {
        self::purgeStaleImportFiles(self::TOKEN_TTL_MINUTES);
    }

    public static function purgeStaleImportFiles(int $ttlMinutes = self::TOKEN_TTL_MINUTES): void
    {
        $cutoff = now()->subMinutes($ttlMinutes);
        foreach (Storage::disk('local')->files('imports') as $file) {
            if (!Storage::disk('local')->exists($file)) continue;
            if (!str_ends_with($file, '.json')) {
                $metaPath = 'imports/' . pathinfo(basename($file), PATHINFO_FILENAME) . '.json';
                if (!Storage::disk('local')->exists($metaPath) && Storage::disk('local')->lastModified($file) < $cutoff->timestamp) Storage::disk('local')->delete($file);
                continue;
            }
            $meta = json_decode((string) Storage::disk('local')->get($file), true);
            try { $createdAt = is_array($meta) && isset($meta['created_at']) ? Carbon::parse($meta['created_at']) : null; } catch (\Throwable) { $createdAt = null; }
            if (!$createdAt || $createdAt->lt($cutoff)) {
                $token = pathinfo(basename($file), PATHINFO_FILENAME);
                foreach (Storage::disk('local')->files('imports') as $candidate) {
                    if (str_starts_with(basename($candidate), $token . '.')) Storage::disk('local')->delete($candidate);
                }
            }
        }
    }

    private function previewKey(string $token, string $unitKey, array $map, array $options): string
    {
        ksort($map);
        // Only inputs that change the interpretation belong in the key: the column map and the
        // text-date format. The overwrite acknowledgement is commit-time consent checked in
        // store(), so toggling it must not invalidate the preview.
        $interpretation = ['date_format' => $options['date_format'] ?? ''];
        return hash('sha256', $token . '|' . $unitKey . '|' . json_encode($map) . '|' . json_encode($interpretation));
    }

    /** Keep only known fields; values are '' (unassign) or a column index. */
    private function sanitisePostedMap(array $map): array
    {
        $clean = [];
        foreach ($map as $field => $column) {
            if (!in_array($field, AttendanceSheetAnalyzer::MAPPABLE_FIELDS, true)) continue;
            $clean[$field] = $column === '' || $column === null ? '' : (int) $column;
        }
        return $clean;
    }

    /** Keep only known option keys; values are whitelisted. */
    private function sanitisePostedOptions(array $options): array
    {
        $clean = [];
        if (array_key_exists('overwrite', $options)) $clean['overwrite'] = (bool) $options['overwrite'];
        if (array_key_exists('date_format', $options) && in_array($options['date_format'], ['dmy', 'mdy'], true)) $clean['date_format'] = $options['date_format'];
        return $clean;
    }

    private function normaliseOptions(array $options): array
    {
        return [
            'overwrite' => !empty($options['overwrite']),
            'date_format' => in_array($options['date_format'] ?? '', ['dmy', 'mdy'], true) ? $options['date_format'] : '',
        ];
    }

    private function applyPostedMap(array $autoMap, array $postedMap, int $columnCount): array
    {
        $map = $autoMap;
        foreach ($postedMap as $field => $column) {
            if ($column === '' || $column < 0 || $column >= max(1, $columnCount)) {
                unset($map[$field]);
            } else {
                $map[$field] = $column;
            }
        }
        return $map;
    }

    /**
     * Group analyzed sheets into importable units. Daily and punch sheets are
     * one unit each; per-employee sheets with the same table shape form one
     * combined unit. Everything else is reported, never dropped silently.
     */
    private function buildUnits(array $analysis, array $sheets = []): array
    {
        $units = [];
        $skipped = [];
        $perEmployeeGroups = [];
        foreach ($analysis as $sheet) {
            if ($sheet['layout'] === AttendanceSheetAnalyzer::LAYOUT_PER_EMPLOYEE) {
                $perEmployeeGroups[$this->analyzer->headerSignature($sheet['headers'])][] = $sheet;
                continue;
            }
            if ($sheet['layout'] === null) {
                $skipped[] = $sheet;
                continue;
            }
            $units[] = [
                'key' => 'sheet-' . $sheet['index'],
                'layout' => $sheet['layout'],
                'sheets' => [$sheet],
                'headers' => $sheet['headers'],
                'map' => $sheet['map'],
                'raw_sample' => $this->rawSample($sheet, $sheets[$sheet['index']]['rows'] ?? []),
                'device' => $sheet['device'] ?? null,
                'device_stats' => $sheet['device_stats'] ?? null,
            ];
        }
        foreach ($perEmployeeGroups as $signature => $group) {
            $units[] = [
                'key' => 'group-' . substr(md5($signature), 0, 12),
                'layout' => AttendanceSheetAnalyzer::LAYOUT_PER_EMPLOYEE,
                'sheets' => $group,
                'headers' => $group[0]['headers'],
                'map' => $group[0]['map'],
                'raw_sample' => $this->rawSample($group[0], $sheets[$group[0]['index']]['rows'] ?? []),
            ];
        }
        return [$units, $skipped];
    }

    /**
     * The first rows of the sheet exactly as the file was read, so the mapping
     * step shows real data before anything is resolved against employees.
     *
     * @return array<int, array<int, string>>
     */
    private function rawSample(array $sheet, ?array $rows = null, int $limit = 8): array
    {
        $rows = $rows ?? ($sheet['rows'] ?? []);
        ksort($rows);
        $headerRow = (int) ($sheet['header_row'] ?? 0);
        $columns = count($sheet['headers'] ?? []);
        $sample = [];
        foreach ($rows as $number => $row) {
            if ((int) $number <= $headerRow) continue;
            $cells = [];
            for ($i = 0; $i < $columns; $i++) $cells[] = trim((string) ($row[$i] ?? ''));
            if (implode('', $cells) === '') continue;
            $sample[] = $cells;
            if (count($sample) >= $limit) break;
        }
        return $sample;
    }

    private function validateMapForLayout(string $layout, array $map, array $options = []): ?string
    {
        $required = match ($layout) {
            AttendanceSheetAnalyzer::LAYOUT_DAILY => ['employee_code', 'date', 'check_in', 'check_out'],
            AttendanceSheetAnalyzer::LAYOUT_PUNCHES => ['employee_code', 'punch_at'],
            AttendanceSheetAnalyzer::LAYOUT_PER_EMPLOYEE => ['date', 'check_in', 'check_out'],
            default => [],
        };
        $missing = array_filter($required, fn ($field) => !isset($map[$field]));
        return $missing ? 'أكمل ربط الحقول المطلوبة: ' . implode('، ', array_map(fn ($field) => $this->fieldLabels()[$field], $missing)) . '.' : null;
    }

    /** Parse the confirmed unit into uniform rows: employee, date, check_in, check_out, status, ref. */
    private function parseUnit(array $unit, array $map, array $sheets, array $options): array
    {
        $this->normalizationWarnings = [];
        $this->employeeMatcher = new AttendanceImportEmployeeMatcher();
        return match ($unit['layout']) {
            AttendanceSheetAnalyzer::LAYOUT_DAILY => $this->parseDaily($unit, $map, $sheets, $options),
            AttendanceSheetAnalyzer::LAYOUT_PUNCHES => $this->parsePunches($unit, $map, $sheets, $options),
            AttendanceSheetAnalyzer::LAYOUT_PER_EMPLOYEE => $this->parsePerEmployee($unit, $map, $sheets, $options),
            default => [[], []],
        };
    }

    private function dataRows(array $sheet, array $sheets): array
    {
        $rows = $sheets[$sheet['index']]['rows'] ?? [];
        ksort($rows);
        return array_filter($rows, fn ($r, $n) => $n > $sheet['header_row'] && count(array_filter($r, fn ($v) => trim((string) $v) !== '')) >= 1, ARRAY_FILTER_USE_BOTH);
    }

    /** Tell the user how many days have a missing punch and where they will be found. */
    private function noteIncompleteDays(array $rows): void
    {
        $n = count(array_filter($rows, fn ($r) => !empty($r['incomplete'])));
        if ($n > 0) $this->normalizationWarnings[] = "يوجد {$n} يومًا ببصمات ناقصة (حضور أو انصراف غير مسجّل). لم تُرفض، وستُنقل إلى صفحة الحضور والانصراف ضمن «أخطاء البصمات» لمراجعتها.";
    }

    private function parseDaily(array $unit, array $map, array $sheets, array $options): array
    {
        $rows = [];
        $errors = [];
        foreach ($unit['sheets'] as $sheet) {
            foreach ($this->dataRows($sheet, $sheets) as $line => $row) {
                $ref = "«{$sheet['name']}» / الصف {$line}";
                [$employee, $error] = $this->resolveEmployee($row[$map['employee_code'] ?? -1] ?? null, $row[$map['employee_name'] ?? -1] ?? null);
                if (!$employee) { $errors[] = "$ref: $error"; continue; }
                $date = $this->parseDateStrict($row[$map['date'] ?? -1] ?? null, $options['date_format'], $ambiguous);
                if (!$date) { $errors[] = "$ref: " . ($ambiguous ? 'تاريخ نصي غامض — حدد تنسيق التاريخ من خيارات الورقة.' : 'تاريخ الحضور غير صالح.'); continue; }
                try { app(\App\Services\CurrentPayrollPeriodImportGuard::class)->ensureWithinCurrentPeriod($date, 'الحضور'); } catch (\RuntimeException $e) { $errors[] = "$ref: {$e->getMessage()}"; continue; }
                $checkIn = $this->parseTime($row[$map['check_in'] ?? -1] ?? null);
                $checkOut = $this->parseTime($row[$map['check_out'] ?? -1] ?? null);
                if ((filled($row[$map['check_in'] ?? -1] ?? null) && !$checkIn) || (filled($row[$map['check_out'] ?? -1] ?? null) && !$checkOut)) {
                    $errors[] = "$ref: توقيت حضور أو انصراف غير صالح؛ لم يُستورد الصف."; continue;
                }
                $status = 'Present';
                if (!$checkIn || !$checkOut) {
                    // Missing punch or absence: never rejected; kept as a punch error for review.
                    $rows[] = ['employee' => $employee, 'date' => $date, 'check_in' => $checkIn, 'check_out' => $checkOut, 'status' => $status, 'ref' => $ref, 'incomplete' => true, 'issue' => 'missing',
                        'punches' => array_values(array_filter([$checkIn ? ['slot' => 'in', 'time' => $checkIn, 'ref' => $ref] : null, $checkOut ? ['slot' => 'out', 'time' => $checkOut, 'ref' => $ref] : null]))];
                    continue;
                }
                $rows[] = ['employee' => $employee, 'date' => $date, 'check_in' => $checkIn, 'check_out' => $checkOut, 'status' => $status, 'ref' => $ref];
            }
        }
        $this->noteIncompleteDays($rows);
        return [$rows, $errors];
    }

    private function parsePunches(array $unit, array $map, array $sheets, array $options): array
    {
        $isDevice = ($unit['device'] ?? null) === self::SOURCE_ATTLOG;
        // The device punch state is only trusted while the default column mapping is untouched.
        $statusColumn = ($isDevice && ($map['employee_code'] ?? null) === DeviceAttlogReader::COLUMN_PIN && ($map['punch_at'] ?? null) === DeviceAttlogReader::COLUMN_AT)
            ? DeviceAttlogReader::COLUMN_STATUS
            : null;
        $punches = [];
        $employees = [];
        $errors = [];
        $unmatched = [];
        $statusByRef = [];
        foreach ($unit['sheets'] as $sheet) {
            foreach ($this->dataRows($sheet, $sheets) as $line => $row) {
                $ref = "«{$sheet['name']}» / الصف {$line}";
                [$employee, $error] = $this->resolveEmployee($row[$map['employee_code'] ?? -1] ?? null, $row[$map['employee_name'] ?? -1] ?? null);
                if (!$employee) {
                    if ($isDevice) {
                        // A device file carries hundreds of PINs: report them once each, with a count.
                        $pin = trim((string) ($row[$map['employee_code'] ?? -1] ?? ''));
                        $pin = $pin !== '' ? $pin : '—';
                        $unmatched[$pin] = ($unmatched[$pin] ?? 0) + 1;
                        continue;
                    }
                    $errors[] = "$ref: $error";
                    continue;
                }
                $at = $this->parseDateTimeStrict($row[$map['punch_at']] ?? null, $options['date_format'], $ambiguous);
                if (!$at) { $errors[] = "$ref: " . ($ambiguous ? 'تاريخ نصي غامض — حدد تنسيق التاريخ من خيارات الورقة.' : 'توقيت البصمة غير صالح.'); continue; }
                $employees[$employee->id] = $employee;
                if ($statusColumn !== null) {
                    $statusByRef[$ref] = (int) ($row[$statusColumn] ?? 0);
                }
                $punches[] = ['key' => (string) $employee->id, 'at' => $at, 'line' => $ref];
            }
        }
        if ($isDevice) {
            $this->noteDeviceFileSummary($unit, count($punches));
            $this->noteUnmatchedDevicePins($unmatched);
        }
        $aggregator = new PunchAggregator();
        $shiftSchedule = app(\App\Services\ShiftScheduleService::class);
        $result = $aggregator->aggregate($punches, function (string $key, $day = null) use ($employees, $shiftSchedule) {
            $employee = $employees[(int) $key];
            $day = $day ?: today();
            // A cycle can change the shift from one day to the next, so the
            // window is resolved for the day the punch may belong to.
            return [
                $shiftSchedule->startMinutes($employee, $day),
                $shiftSchedule->endMinutes($employee, $day),
            ];
        });
        foreach ($result['errors'] as $ref) {
            if (str_ends_with($ref, '|AMBIGUOUS')) {
                $errors[] = substr($ref, 0, -10) . ': البصمة تقع في نطاق ورديتين متداخلتين؛ راجعها يدويًا.';
            } else {
                $errors[] = "$ref: البصمة خارج نطاق أي وردية؛ راجعها يدويًا.";
            }
        }
        $rows = [];
        foreach ($result['days'] as $day) {
            $ref = "«بصمات» {$day['date']}";
            try { app(\App\Services\CurrentPayrollPeriodImportGuard::class)->ensureWithinCurrentPeriod($day['date'], 'الحضور'); } catch (\RuntimeException $e) { $errors[] = "$ref: {$e->getMessage()}"; continue; }
            if (($day['punch_count'] ?? 0) > 2) {
                $errors[] = "$ref: اليوم يحتوي " . $day['punch_count'] . " بصمات؛ سيُحفظ اليوم للمراجعة في أخطاء البصمات بكل بصماته، دون إنشاء سجل حضور تلقائيًا.";
            }
            $checkIn = $day['check_in'];
            $checkOut = $day['check_out'];
            if ($isDevice && ($day['punch_count'] ?? 0) === 1) {
                // A lone punch the device recorded as "out" is a check-out, not a check-in.
                $only = $day['punches'][0] ?? null;
                $state = $only ? ($statusByRef[$only['ref']] ?? null) : null;
                if ($state !== null && DeviceAttlogReader::isOutbound($state)) {
                    $checkIn = null;
                    $checkOut = Carbon::parse($only['at'])->format('H:i');
                }
            }
            $rows[] = ['employee' => $employees[(int) $day['key']], 'date' => $day['date'], 'check_in' => $checkIn, 'check_out' => $checkOut, 'status' => 'Present', 'ref' => $ref, 'punches' => $day['punches'], 'issue' => count($day['punches']) > 2 ? 'extra' : (count($day['punches']) === 1 ? 'missing' : null)];
        }
        return [$rows, $errors];
    }

    /** What was read from the device export, so the preview shows the file was understood. */
    private function noteDeviceFileSummary(array $unit, int $matchedPunches): void
    {
        $stats = $unit['device_stats'] ?? null;
        if (!is_array($stats)) {
            return;
        }
        $range = $stats['first_at'] && $stats['last_at'] ? " من {$stats['first_at']} إلى {$stats['last_at']}" : '';
        $this->normalizationWarnings[] = 'قُرئ من ملف جهاز البصمة ' . number_format((int) ($stats['punches'] ?? 0)) . ' بصمة لـ ' . number_format((int) ($stats['pins'] ?? 0)) . ' كود موظف' . $range . '؛ طابق منها ' . number_format($matchedPunches) . ' بصمة موظفين في الشركة.';
        if ((int) ($stats['skipped'] ?? 0) > 0) {
            $this->normalizationWarnings[] = 'تجاهل ' . number_format((int) $stats['skipped']) . ' سطرًا في الملف لم يكن بصمة صالحة (صيغة غير متوقعة أو تاريخ غير صحيح).';
        }
    }

    /** @param array<string, int> $unmatched PIN => number of punches */
    private function noteUnmatchedDevicePins(array $unmatched): void
    {
        if (!$unmatched) {
            return;
        }
        arsort($unmatched);
        $total = array_sum($unmatched);
        $pins = array_keys($unmatched);
        $shown = array_slice($pins, 0, 50);
        $list = implode('، ', array_map(fn ($pin) => $pin . ' (' . $unmatched[$pin] . ')', $shown));
        $more = count($pins) > count($shown) ? ' و' . (count($pins) - count($shown)) . ' كودًا آخر' : '';
        $this->normalizationWarnings[] = 'لم يُطابق ' . count($pins) . ' كود بصمة (' . number_format($total) . ' بصمة) أي موظف في الشركة، ولم تُستورد: ' . $list . $more . '. راجع «كود الموظف» في صفحة الموظفين أو صحّح أكواد الجهاز ثم أعد الاستيراد.';
    }

    private function parsePerEmployee(array $unit, array $map, array $sheets, array $options): array
    {
        $rows = [];
        $errors = [];
        foreach ($unit['sheets'] as $sheet) {
            [$employee, $error] = $this->resolveEmployee($sheet['hint']['code'], $sheet['hint']['name'], allowNameFallback: true);
            if (!$employee) { $errors[] = "«{$sheet['name']}»: $error"; continue; }
            foreach ($this->dataRows($sheet, $sheets) as $line => $row) {
                $ref = "«{$sheet['name']}» / الصف {$line}";
                $date = $this->parseDateStrict($row[$map['date'] ?? -1] ?? null, $options['date_format'], $ambiguous);
                if (!$date) {
                    // Per-employee sheets often repeat metadata under the table; only real failures surface.
                    if (count(array_filter($row, fn ($v) => trim((string) $v) !== '')) >= 2) {
                        $errors[] = "$ref: " . ($ambiguous ? 'تاريخ نصي غامض — حدد تنسيق التاريخ من خيارات الورقة.' : 'تاريخ الحضور غير صالح.');
                    }
                    continue;
                }
                try { app(\App\Services\CurrentPayrollPeriodImportGuard::class)->ensureWithinCurrentPeriod($date, 'الحضور'); } catch (\RuntimeException $e) { $errors[] = "$ref: {$e->getMessage()}"; continue; }
                $checkIn = $this->parseTime($row[$map['check_in'] ?? -1] ?? null);
                $checkOut = $this->parseTime($row[$map['check_out'] ?? -1] ?? null);
                if ((filled($row[$map['check_in'] ?? -1] ?? null) && !$checkIn) || (filled($row[$map['check_out'] ?? -1] ?? null) && !$checkOut)) {
                    $errors[] = "$ref: توقيت حضور أو انصراف غير صالح؛ لم يُستورد الصف."; continue;
                }
                $status = 'Present';
                if (!$checkIn || !$checkOut) {
                    // Missing punch or absence: never rejected; kept as a punch error for review.
                    $rows[] = ['employee' => $employee, 'date' => $date, 'check_in' => $checkIn, 'check_out' => $checkOut, 'status' => $status, 'ref' => $ref, 'incomplete' => true, 'issue' => 'missing',
                        'punches' => array_values(array_filter([$checkIn ? ['slot' => 'in', 'time' => $checkIn, 'ref' => $ref] : null, $checkOut ? ['slot' => 'out', 'time' => $checkOut, 'ref' => $ref] : null]))];
                    continue;
                }
                $rows[] = ['employee' => $employee, 'date' => $date, 'check_in' => $checkIn, 'check_out' => $checkOut, 'status' => $status, 'ref' => $ref];
            }
        }
        $this->noteIncompleteDays($rows);
        return [$rows, $errors];
    }

    /** Preview card data for one unit: resolution stats, sample rows, overwrite counts, early errors. */
    private function previewUnit(array $unit, array $sheets): array
    {
        $options = $this->normaliseOptions($unit['options'] ?? []);
        [$rows, $errors] = $this->parseUnit($unit, $unit['map'], $sheets, $options);
        if ($missing = $this->validateMapForLayout($unit['layout'], $unit['map'], $options)) $errors = array_merge([$missing], $errors);
        $byEmployee = [];
        foreach ($rows as $row) {
            $byEmployee[$row['employee']->id] = $row['employee'];
        }
        $overwrites = $this->overwriteStats($rows);
        $existing = $this->existingAttendanceKeys($rows);
        return [
            'row_count' => count($rows),
            'employee_count' => count($byEmployee),
            'overwrites' => $overwrites['total'],
            'overwrites_manual' => $overwrites['manual'],
            'deferred_existing' => count(array_filter($rows, fn ($row) => ($row['issue'] ?? null) === 'extra' && isset($existing[$row['employee']->id.'|'.$row['date']]))),
            'ambiguous_dates' => $this->unitHasAmbiguousDates($unit, $unit['map'], $sheets),
            'sample' => array_map(fn ($row) => [
                'employee' => $row['employee']->full_name,
                'code' => $row['employee']->employee_code,
                'date' => $row['date'],
                'check_in' => ($row['issue'] ?? null) === 'extra' ? 'مراجعة البصمات الزائدة' : ($row['check_in'] ?? '—'),
                'check_out' => ($row['issue'] ?? null) === 'extra' ? 'مراجعة البصمات الزائدة' : ($row['check_out'] ?? '—'),
                'exists' => isset($existing[$row['employee']->id . '|' . $row['date']]),
                'deferred' => ($row['issue'] ?? null) === 'extra',
            ], $rows),
            'errors' => $errors,
            'warnings' => array_values(array_unique($this->normalizationWarnings)),
        ];
    }

    /** @return array<string, true> set of employee_id|date keys that already have an attendance row. */
    private function existingAttendanceKeys(array $rows): array
    {
        if (!$rows) return [];
        $employeeIds = array_values(array_unique(array_map(fn ($r) => $r['employee']->id, $rows)));
        $dates = array_values(array_unique(array_map(fn ($r) => $r['date'], $rows)));
        $keys = [];
        foreach (Attendance::whereIn('employee_id', $employeeIds)->whereIn('attendance_date', $dates)->get(['employee_id', 'attendance_date']) as $record) {
            $keys[$record->employee_id . '|' . Carbon::parse($record->attendance_date)->toDateString()] = true;
        }
        return $keys;
    }

    /** @return array{total: int, manual: int} existing rows the import would update; manual = not previously imported. */
    private function overwriteStats(array $rows): array
    {
        if (!$rows) return ['total' => 0, 'manual' => 0];
        $employeeIds = array_values(array_unique(array_map(fn ($r) => $r['employee']->id, $rows)));
        $dates = array_values(array_unique(array_map(fn ($r) => $r['date'], $rows)));
        $existing = Attendance::whereIn('employee_id', $employeeIds)->whereIn('attendance_date', $dates)->get(['employee_id', 'attendance_date', 'source']);
        $wanted = [];
        foreach ($rows as $row) {
            if (($row['issue'] ?? null) === 'extra' || !empty($row['incomplete'])) continue;
            $wanted[$row['employee']->id . '|' . $row['date']] = true;
        }
        $total = 0; $manual = 0;
        foreach ($existing as $record) {
            $key = $record->employee_id . '|' . Carbon::parse($record->attendance_date)->toDateString();
            if (!isset($wanted[$key])) continue;
            $total++;
            if ($record->source !== 'import') $manual++;
        }
        return ['total' => $total, 'manual' => $manual];
    }

    /** True when any date/punch cell holds an ambiguous d/m or m/d text date. */
    private function unitHasAmbiguousDates(array $unit, array $map, array $sheets): bool
    {
        $field = $unit['layout'] === AttendanceSheetAnalyzer::LAYOUT_PUNCHES ? 'punch_at' : 'date';
        if (!isset($map[$field])) return false;
        foreach ($unit['sheets'] as $sheet) {
            foreach ($this->dataRows($sheet, $sheets) as $row) {
                if ($this->isAmbiguousTextDate($row[$map[$field]] ?? null)) return true;
            }
        }
        return false;
    }

    private function isAmbiguousTextDate(mixed $value): bool
    {
        $value = trim(app(ImportValueNormalizer::class)->digits((string) $value));
        if (!preg_match('/^(\d{1,2})[\/\-\.](\d{1,2})[\/\-\.](\d{2,4})(\s|$)/', $value, $m)) return false;
        return (int) $m[1] <= 12 && (int) $m[2] <= 12;
    }

    /**
     * Strict date parse: ambiguous text dates need the user-confirmed format;
     * components are validated with checkdate so impossible dates (31/02,
     * 04/25, 13/13) are rejected instead of rolling over into another month.
     * Excel serials and ISO dates parse directly.
     */
    private function parseDateStrict(mixed $value, string $format, ?bool &$ambiguous = null): ?string
    {
        $ambiguous = false;
        $raw = trim(app(ImportValueNormalizer::class)->digits((string) $value));
        if ($raw === '') return null;
        if ($format !== '' && preg_match('/^(\d{1,2})[\/\-\.](\d{1,2})[\/\-\.](\d{2,4})/', $raw, $m)) {
            $date = $this->componentsToDate($m[1], $m[2], $m[3], $format);
            return $date?->toDateString();
        }
        if ($this->isAmbiguousTextDate($raw)) { $ambiguous = true; return null; }
        // d/m-shaped but unambiguous (one part > 12): the large part is the day.
        if (preg_match('/^(\d{1,2})[\/\-\.](\d{1,2})[\/\-\.](\d{2,4})(\s|$)/', $raw, $m)) {
            $formatGuess = (int) $m[1] > 12 ? 'dmy' : 'mdy';
            $date = $this->componentsToDate($m[1], $m[2], $m[3], $formatGuess);
            return $date?->toDateString();
        }
        return $this->parseCanonicalDateTime($raw)?->toDateString();
    }

    private function parseDateTimeStrict(mixed $value, string $format, ?bool &$ambiguous = null): ?Carbon
    {
        $ambiguous = false;
        $raw = trim(app(ImportValueNormalizer::class)->digits((string) $value));
        if ($raw === '') return null;
        if ($format !== '' && preg_match('/^(\d{1,2})[\/\-\.](\d{1,2})[\/\-\.](\d{2,4})(.*)$/', $raw, $m)) {
            $date = $this->componentsToDate($m[1], $m[2], $m[3], $format);
            if (!$date) return null;
            $time = trim($m[4]);
            if ($time !== '') { $time = $this->parseTime($time); if ($time === null) return null; }
            try {
                return $time !== '' ? $date->setTimeFromTimeString($time) : $date;
            } catch (\Throwable) {
                return null;
            }
        }
        if ($this->isAmbiguousTextDate($raw)) { $ambiguous = true; return null; }
        if (preg_match('/^(\d{1,2})[\/\-\.](\d{1,2})[\/\-\.](\d{2,4})(.*)$/', $raw, $m)) {
            $formatGuess = (int) $m[1] > 12 ? 'dmy' : 'mdy';
            $date = $this->componentsToDate($m[1], $m[2], $m[3], $formatGuess);
            if (!$date) return null;
            $time = trim($m[4]);
            if ($time !== '') { $time = $this->parseTime($time); if ($time === null) return null; }
            try {
                return $time !== '' ? $date->setTimeFromTimeString($time) : $date;
            } catch (\Throwable) {
                return null;
            }
        }
        return $this->parseCanonicalDateTime($raw);
    }

    private function parseCanonicalDateTime(string $raw): ?Carbon
    {
        // Only numeric Excel dates or ISO date/time, never relative natural language.
        if (preg_match('/^\d{5}(?:\.\d+)?$/', $raw) && (float) $raw > 20000 && (float) $raw < 80000) {
            return Carbon::create(1899, 12, 30, 0, 0, 0)->addSeconds((int) round((float) $raw * 86400));
        }
        if (!preg_match('/^(\d{4})-(\d{1,2})-(\d{1,2})(?:[ T](\d{1,2}):(\d{2})(?::(\d{2}))?)?$/', $raw, $m)) return null;
        if (!checkdate((int) $m[2], (int) $m[3], (int) $m[1]) || (int) ($m[4] ?? 0) > 23 || (int) ($m[5] ?? 0) > 59 || (int) ($m[6] ?? 0) > 59) return null;
        return Carbon::create((int) $m[1], (int) $m[2], (int) $m[3], (int) ($m[4] ?? 0), (int) ($m[5] ?? 0), (int) ($m[6] ?? 0));
    }

    /** Build a date from validated d/m/y or m/d/y components; null when impossible. */
    private function componentsToDate(int|string $first, int|string $second, int|string $year, string $format): ?Carbon
    {
        $year = (int) $year;
        if ($year < 100) $year += 2000;
        [$day, $month] = $format === 'mdy' ? [(int) $second, (int) $first] : [(int) $first, (int) $second];
        if (!checkdate($month, $day, $year)) return null;
        return Carbon::create($year, $month, $day, 0, 0, 0);
    }

    /**
     * Identity is the employee code — the user's confirmed basis for punch
     * imports. The name is review context only, never a lookup key: rows
     * without a code are rejected for clarification, not resolved by name.
     *
     * @return array{0: ?Employee, 1: ?string}
     */
    private function resolveEmployee(mixed $code, mixed $name, bool $allowNameFallback = false): array
    {
        $code = filled($code) ? app(ImportValueNormalizer::class)->identifier((string) $code) : null;
        $name = filled($name) ? trim((string) $name) : null;
        if ($code === null || $code === '') {
            return [null, 'كود الموظف مطلوب؛ المطابقة بالكود فقط والاسم للمراجعة.'];
        }
        try {
            $employee = ($this->employeeMatcher ??= new AttendanceImportEmployeeMatcher())->byCode($code);
        } catch (\RuntimeException $exception) {
            return [null, $exception->getMessage()];
        }
        if (!$employee) {
            return [null, "كود الموظف «{$code}» غير موجود في النظام."];
        }
        if ($name && !$allowNameFallback && $this->normalisePersonName($employee->full_name) !== $this->normalisePersonName($name)) {
            return [null, "كود الموظف «{$code}» لا يطابق اسم الموظف الموجود في النظام («{$employee->full_name}»)."];
        }
        if ($warning = app(ImportValueNormalizer::class)->nameWarning($employee->full_name, $name)) {
            $this->normalizationWarnings[] = 'كود ' . $code . ': ' . $warning;
        }
        return [$employee, null];
    }

    private function fieldLabels(): array
    {
        return [
            'employee_code' => 'كود الموظف', 'employee_name' => 'اسم الموظف', 'date' => 'التاريخ',
            'punch_at' => 'التاريخ والوقت (بصمات خام)', 'check_in' => 'الحضور / أول بصمة', 'check_out' => 'الانصراف / آخر بصمة',
        ];
    }

    public function layoutLabel(string $layout): string
    {
        return match ($layout) {
            AttendanceSheetAnalyzer::LAYOUT_DAILY => 'سجلات يومية (صف لكل موظف ويوم)',
            AttendanceSheetAnalyzer::LAYOUT_PUNCHES => 'بصمات خام (صف لكل بصمة؛ تُجمَّع حسب الوردية)',
            AttendanceSheetAnalyzer::LAYOUT_PER_EMPLOYEE => 'ورقة لكل موظف (الموظف من بيانات الورقة)',
            default => $layout,
        };
    }

    private function minutes(string $time): int { $c = Carbon::parse($time); return $c->hour * 60 + $c->minute; }
    private function normalisePersonName(mixed $value): string
    {
        return app(ImportValueNormalizer::class)->key((string) $value);
    }

    private function parseTime(mixed $value): ?string
    {
        return app(ImportValueNormalizer::class)->time($value);
    }


}
