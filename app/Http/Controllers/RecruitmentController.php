<?php

namespace App\Http\Controllers;

use App\Models\ActivityLog;
use App\Models\Department;
use App\Models\Employee;
use App\Models\Job;
use App\Models\RecruitmentCandidate;
use App\Models\RecruitmentInterview;
use App\Models\RecruitmentJob;
use App\Models\RecruitmentSheetSource;
use App\Rules\VisibleModel;
use App\Services\Imports\SpreadsheetReader;
use App\Services\Recruitment\CandidateIngest;
use App\Services\Recruitment\GoogleSheetFetcher;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Recruitment: jobs, candidates by stage, interviews, and hiring a candidate
 * as an employee. Every model is company-scoped (BelongsToCompany), so a
 * record id from another company is a 404, never readable or writable.
 */
class RecruitmentController extends Controller
{
    private function companyId(): int
    {
        $id = (int) auth()->user()?->company_id;
        abort_if($id === 0, 403, __('التوظيف متاح لحسابات الشركات فقط.'));
        return $id;
    }

    // ------------------------------------------------------------ candidates board

    public function board(Request $request)
    {
        $this->companyId();
        $jobFilter = $request->integer('job') ?: null;
        $stageFilter = in_array($request->input('stage'), RecruitmentCandidate::STAGES, true) ? $request->input('stage') : null;
        $search = trim((string) $request->input('q', ''));

        $query = RecruitmentCandidate::with(['job', 'interviews' => fn ($q) => $q->orderBy('scheduled_at')])
            ->when($jobFilter, function ($q) use ($jobFilter): void {
                // A candidate whose position is this job's title belongs under it, even
                // when the import kept the position as text and never linked the job.
                $title = RecruitmentJob::whereKey($jobFilter)->value('title');
                $q->where(function ($w) use ($jobFilter, $title): void {
                    $w->where('recruitment_job_id', $jobFilter);
                    if (is_string($title) && trim($title) !== '') {
                        $w->orWhere('position_title', $title);
                    }
                });
            })
            ->when($stageFilter, fn ($q) => $q->where('stage', $stageFilter))
            ->when($search !== '', fn ($q) => $q->where(fn ($w) => $w
                ->where('full_name', 'like', '%' . addcslashes($search, '%_\\') . '%')
                ->orWhere('position_title', 'like', '%' . addcslashes($search, '%_\\') . '%')
                ->orWhere('phone', 'like', '%' . addcslashes($search, '%_\\') . '%')))
            ->orderByDesc('id');
        $candidates = $query->get();
        $byStage = $candidates->groupBy('stage');

        $weekStart = now()->startOfWeek(\Carbon\Carbon::SATURDAY);
        $stats = [
            'total' => RecruitmentCandidate::count(),
            'week_interviews' => RecruitmentInterview::where('status', 'scheduled')
                ->whereBetween('scheduled_at', [$weekStart, $weekStart->copy()->addDays(7)])->count(),
            'offers' => RecruitmentCandidate::where('stage', 'offer')->count(),
            'hired_month' => RecruitmentCandidate::where('stage', 'hired')->where('hired_at', '>=', now()->startOfMonth())->count(),
        ];

        return view('recruitment.index', [
            'tab' => 'board',
            'byStage' => $byStage,
            'stats' => $stats,
            'jobs' => RecruitmentJob::orderBy('title')->get(),
            'departments' => Department::where('is_active', 1)->orderBy('name')->get(),
            'sheet' => RecruitmentSheetSource::first(),
            'filters' => ['job' => $jobFilter, 'stage' => $stageFilter, 'q' => $search],
            'nextEmployeeCode' => $this->suggestEmployeeCode(),
        ]);
    }

    private function candidateRules(): array
    {
        return [
            'full_name' => ['required', 'string', 'max:190'],
            'phone' => ['nullable', 'string', 'max:50'],
            'email' => ['nullable', 'email', 'max:190'],
            'recruitment_job_id' => ['nullable', Rule::exists('recruitment_jobs', 'id')->where('company_id', $this->companyId())],
            'notes' => ['nullable', 'string', 'max:2000'],
            'cv' => ['nullable', 'file', 'max:5120', 'mimes:pdf,doc,docx,jpg,jpeg,png'],
        ];
    }

    public function storeCandidate(Request $request)
    {
        $companyId = $this->companyId();
        $data = $request->validate($this->candidateRules());
        $data['phone_key'] = RecruitmentCandidate::phoneKey($data['phone'] ?? null);
        unset($data['cv']);
        $candidate = RecruitmentCandidate::create($data + ['company_id' => $companyId, 'stage' => 'applied', 'source' => 'manual']);
        $this->storeCv($request, $candidate);
        ActivityLog::record('recruitment_candidate_create', "تمت إضافة مرشح: {$candidate->full_name}", $candidate);
        return back()->with('toast', __('تمت إضافة المرشح.'));
    }

    public function updateCandidate(Request $request, RecruitmentCandidate $candidate)
    {
        $data = $request->validate($this->candidateRules());
        $data['phone_key'] = RecruitmentCandidate::phoneKey($data['phone'] ?? null);
        unset($data['cv']);
        $candidate->update($data);
        $this->storeCv($request, $candidate);
        return back()->with('toast', __('تم حفظ بيانات المرشح.'));
    }

    private function storeCv(Request $request, RecruitmentCandidate $candidate): void
    {
        if (! $request->hasFile('cv')) {
            return;
        }
        $file = $request->file('cv');
        $old = $candidate->cv_path;
        $path = $file->store("recruitment/{$candidate->company_id}/cv", 'local');
        $candidate->update(['cv_path' => $path, 'cv_name' => mb_substr($file->getClientOriginalName(), 0, 255)]);
        if ($old && $old !== $path && ! preg_match('#^https://#i', $old)) {
            Storage::disk('local')->delete($old);
        }
    }

    public function cv(RecruitmentCandidate $candidate)
    {
        if ($candidate->cv_path && preg_match('#^https://#i', $candidate->cv_path)) {
            return redirect()->away($candidate->cv_path);
        }
        abort_unless($candidate->cv_path && Storage::disk('local')->exists($candidate->cv_path), 404);
        $ext = pathinfo($candidate->cv_path, PATHINFO_EXTENSION);
        return Storage::disk('local')->download($candidate->cv_path, 'CV-' . $candidate->id . ($ext ? '.' . $ext : ''));
    }

    public function destroyCandidate(RecruitmentCandidate $candidate)
    {
        abort_if($candidate->employee_id, 422, __('المرشح اتحول لموظف، احذفه من صفحة الموظفين لو لازم.'));
        DB::transaction(function () use ($candidate): void {
            RecruitmentInterview::where('candidate_id', $candidate->id)->delete();
            $candidate->delete();
        });
        if ($candidate->cv_path && ! preg_match('#^https://#i', $candidate->cv_path)) {
            Storage::disk('local')->delete($candidate->cv_path);
        }
        return back()->with('toast', __('تم حذف المرشح.'));
    }

    public function moveStage(Request $request, RecruitmentCandidate $candidate)
    {
        $data = $request->validate(['stage' => ['required', Rule::in(RecruitmentCandidate::STAGES)]]);
        if ($candidate->employee_id) {
            return response()->json(['success' => false, 'message' => __('المرشح اتحول لموظف، مينفعش ينقل لمرحلة تانية.')], 422);
        }
        $candidate->update([
            'stage' => $data['stage'],
            'hired_at' => $data['stage'] === 'hired' ? ($candidate->hired_at ?? now()) : null,
        ]);
        return response()->json(['success' => true, 'stage' => $candidate->stage]);
    }

    public function importFile(Request $request, CandidateIngest $ingest)
    {
        $companyId = $this->companyId();
        $request->validate(['file' => ['required', 'file', 'max:5120', 'extensions:xlsx,csv']]);
        $file = $request->file('file');
        try {
            $rows = (new SpreadsheetReader(CandidateIngest::MAX_ROWS + 5))->read($file->getRealPath(), strtolower($file->getClientOriginalExtension()));
            $result = $ingest->ingest($rows, $companyId, 'excel');
        } catch (RuntimeException $e) {
            return back()->with('error', $e->getMessage());
        }
        ActivityLog::record('recruitment_import', "استيراد مرشحين من ملف: {$result['added']} جديد، {$result['updated']} تحديث", null);
        return back()->with('toast', $this->importMessage($result));
    }

    private function importMessage(array $r): string
    {
        $message = __('اتضاف :n مرشح جديد.', ['n' => $r['added']]);
        if (($r['updated'] ?? 0) > 0) {
            $message .= ' ' . __('واتحدثت بيانات :n مرشح.', ['n' => $r['updated']]);
        }
        if (($r['unchanged'] ?? 0) > 0) {
            $message .= ' ' . __('و:n من غير تغيير.', ['n' => $r['unchanged']]);
        }
        if (($r['duplicates'] ?? 0) > 0) {
            $message .= ' ' . __('و:n مكرر في نفس الملف.', ['n' => $r['duplicates']]);
        }
        if (($r['skipped'] ?? 0) > 0) {
            $message .= ' ' . __('و:n صف من غير اسم.', ['n' => $r['skipped']]);
        }
        return $message;
    }

    // ------------------------------------------------------------ google sheet

    public function syncSheet(Request $request, GoogleSheetFetcher $fetcher, CandidateIngest $ingest)
    {
        $companyId = $this->companyId();
        $source = RecruitmentSheetSource::first();
        $data = $request->validate([
            'url' => ['nullable', 'string', 'max:1000'],
            'start_row' => ['nullable', 'integer', 'min:2', 'max:5000'],
        ]);
        $url = trim((string) ($data['url'] ?? ''));
        if ($url === '') {
            $url = (string) $source?->url;
        }
        if ($url === '') {
            return back()->with('error', __('الصق رابط الشيت الأول.'));
        }
        $startRow = (int) ($data['start_row'] ?? 2);
        try {
            $csvUrl = $fetcher->csvUrl($url);
            $result = $ingest->ingest($fetcher->fetchRowsWithLinks($csvUrl), $companyId, 'sheet', $startRow);
            $message = ($startRow > 2 ? __('من الصف :n. ', ['n' => $startRow]) : '') . $this->importMessage($result);
            $status = 'toast';
        } catch (RuntimeException $e) {
            $message = $e->getMessage();
            $status = 'error';
        }
        RecruitmentSheetSource::updateOrCreate(['company_id' => $companyId], [
            'url' => mb_substr($url, 0, 1000),
            'last_synced_at' => $status === 'toast' ? now() : $source?->last_synced_at,
            'last_result' => mb_substr($message, 0, 500),
        ]);
        return back()->with($status, $message);
    }

    public function removeSheet()
    {
        RecruitmentSheetSource::where('company_id', $this->companyId())->delete();
        return back()->with('toast', __('اتفصل رابط الشيت.'));
    }

    // ------------------------------------------------------------ hire

    private function suggestEmployeeCode(): string
    {
        $last = Employee::query()->whereRaw("employee_code REGEXP '^[0-9]+$'")
            ->selectRaw('MAX(CAST(employee_code AS UNSIGNED)) as m')->value('m');
        return (string) max(101, ((int) $last) + 1);
    }

    /** Creates the employee through the normal "add employee" flow, so every rule there still applies. */
    public function hire(Request $request, RecruitmentCandidate $candidate)
    {
        $companyId = $this->companyId();
        if ($candidate->employee_id) {
            return back()->with('error', __('المرشح ده اتحول لموظف قبل كده.'));
        }
        if ($candidate->stage === 'rejected') {
            return back()->with('error', __('المرشح مرفوض. انقله لمرحلة تانية الأول.'));
        }
        $data = $request->validate([
            'employee_code' => ['nullable', 'string', 'max:50'],
            'contract_start_date' => ['required', 'date'],
            'department_id' => ['nullable', new VisibleModel(Department::class)],
            'salary' => ['required', 'numeric', 'min:0.01'],
        ]);

        $payload = [
            'full_name' => $candidate->full_name,
            'phone' => $candidate->phone,
            'email' => $candidate->email,
            'employee_code' => $data['employee_code'] ?? null,
            'contract_start_date' => $data['contract_start_date'],
            'department_id' => $data['department_id'] ?? null,
            'salary_source' => 'gross',
            'salary_value' => $data['salary'],
        ];
        $title = $candidate->job?->title;
        if ($title && ($hrJob = Job::where('title', $title)->first())) {
            $payload['job_id'] = $hrJob->id;
        }
        $payload = array_filter($payload, fn ($v) => $v !== null && $v !== '');

        $sub = Request::create(route('employees.store'), 'POST', $payload);
        $sub->headers->set('Accept', 'application/json');
        $sub->setUserResolver($request->getUserResolver());
        if ($request->hasSession()) {
            $sub->setLaravelSession($request->session());
        }
        try {
            $response = app(EmployeeController::class)->store($sub);
        } catch (HttpException $e) {
            return back()->with('error', $e->getMessage() ?: __('تعذر إضافة الموظف.'));
        }
        $employeeId = (int) ($response->getData(true)['employee']['id'] ?? 0);
        if (! $employeeId) {
            return back()->with('error', __('تعذر إضافة الموظف.'));
        }
        $candidate->update(['stage' => 'hired', 'employee_id' => $employeeId, 'hired_at' => $candidate->hired_at ?? now()]);
        ActivityLog::record('recruitment_hire', "تم تعيين المرشح ({$candidate->full_name}) كموظف.", $candidate);
        return redirect()->route('employees.show', $employeeId)->with('toast', __('اتحول المرشح لموظف بنفس بياناته.'));
    }

    // ------------------------------------------------------------ jobs

    public function jobs(Request $request)
    {
        $this->companyId();
        $status = in_array($request->input('status'), ['open', 'closed'], true) ? $request->input('status') : null;
        $departmentId = $request->integer('department_id') ?: null;
        $search = trim((string) $request->input('q', ''));
        $jobs = RecruitmentJob::with('department')
            ->withCount([
                'candidates as new_count' => fn ($q) => $q->where('stage', 'applied'),
                'candidates as interview_count' => fn ($q) => $q->where('stage', 'interview'),
                'candidates as offer_count' => fn ($q) => $q->where('stage', 'offer'),
                'candidates as total_count',
            ])
            ->when($status, fn ($q) => $q->where('status', $status))
            ->when($departmentId, fn ($q) => $q->where('department_id', $departmentId))
            ->when($search !== '', fn ($q) => $q->where('title', 'like', '%' . addcslashes($search, '%_\\') . '%'))
            ->orderByRaw("status = 'open' desc")->orderByDesc('id')->get();

        $stats = [
            'open' => RecruitmentJob::where('status', 'open')->count(),
            'required' => (int) RecruitmentJob::where('status', 'open')->sum('openings'),
            'candidates' => RecruitmentCandidate::count(),
            'closed' => RecruitmentJob::where('status', 'closed')->count(),
        ];
        return view('recruitment.index', [
            'tab' => 'jobs',
            'jobs' => $jobs,
            'stats' => $stats,
            'departments' => Department::where('is_active', 1)->orderBy('name')->get(),
            'filters' => ['status' => $status, 'department_id' => $departmentId, 'q' => $search],
        ]);
    }

    private function jobRules(): array
    {
        return [
            'title' => ['required', 'string', 'max:150'],
            'department_id' => ['nullable', new VisibleModel(Department::class)],
            'openings' => ['required', 'integer', 'min:1', 'max:1000'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ];
    }

    public function storeJob(Request $request)
    {
        $companyId = $this->companyId();
        $data = $request->validate($this->jobRules());
        RecruitmentJob::create($data + ['company_id' => $companyId, 'status' => 'open']);
        return back()->with('toast', __('تمت إضافة الوظيفة.'));
    }

    public function updateJob(Request $request, RecruitmentJob $job)
    {
        $job->update($request->validate($this->jobRules()));
        return back()->with('toast', __('تم حفظ الوظيفة.'));
    }

    public function toggleJob(RecruitmentJob $job)
    {
        $job->update(['status' => $job->status === 'open' ? 'closed' : 'open']);
        return back()->with('toast', $job->status === 'open' ? __('اتفتحت الوظيفة تاني.') : __('اتقفلت الوظيفة.'));
    }

    // ------------------------------------------------------------ interviews

    public function interviews(Request $request)
    {
        $this->companyId();
        $status = $request->input('status');
        $jobId = $request->integer('job') ?: null;
        $from = $request->filled('from') ? $request->date('from') : null;
        $to = $request->filled('to') ? $request->date('to') : null;

        $rows = RecruitmentInterview::with('candidate.job')
            ->when($jobId, fn ($q) => $q->whereHas('candidate', fn ($c) => $c->where('recruitment_job_id', $jobId)))
            ->when($status === 'awaiting', fn ($q) => $q->where('status', 'scheduled')->where('scheduled_at', '<', now()))
            ->when($status === 'scheduled', fn ($q) => $q->where('status', 'scheduled')->where('scheduled_at', '>=', now()))
            ->when(in_array($status, ['done', 'cancelled'], true), fn ($q) => $q->where('status', $status))
            ->when($from, fn ($q) => $q->where('scheduled_at', '>=', $from->startOfDay()))
            ->when($to, fn ($q) => $q->where('scheduled_at', '<=', $to->endOfDay()))
            ->orderByDesc('scheduled_at')->get();

        $weekStart = now()->startOfWeek(\Carbon\Carbon::SATURDAY);
        $stats = [
            'today' => RecruitmentInterview::where('status', 'scheduled')->whereDate('scheduled_at', today())->count(),
            'week' => RecruitmentInterview::where('status', 'scheduled')->whereBetween('scheduled_at', [$weekStart, $weekStart->copy()->addDays(7)])->count(),
            'awaiting' => RecruitmentInterview::where('status', 'scheduled')->where('scheduled_at', '<', now())->count(),
            'avg' => RecruitmentInterview::whereNotNull('rating')->avg('rating'),
        ];
        return view('recruitment.index', [
            'tab' => 'interviews',
            'rows' => $rows,
            'stats' => $stats,
            'jobs' => RecruitmentJob::orderBy('title')->get(),
            'candidates' => RecruitmentCandidate::whereNotIn('stage', ['rejected'])->whereNull('employee_id')->orderBy('full_name')->get(['id', 'full_name']),
            'filters' => ['status' => $status, 'job' => $jobId, 'from' => $request->input('from'), 'to' => $request->input('to')],
        ]);
    }

    private function interviewRules(): array
    {
        return [
            'candidate_id' => ['required', Rule::exists('recruitment_candidates', 'id')->where('company_id', $this->companyId())],
            'scheduled_at' => ['required', 'date'],
            'interviewer' => ['nullable', 'string', 'max:150'],
            'mode' => ['required', Rule::in(['in_person', 'online'])],
        ];
    }

    public function storeInterview(Request $request)
    {
        $companyId = $this->companyId();
        $data = $request->validate($this->interviewRules());
        $interview = RecruitmentInterview::create($data + ['company_id' => $companyId, 'status' => 'scheduled']);
        RecruitmentCandidate::whereKey($interview->candidate_id)->whereIn('stage', ['applied', 'screening'])->update(['stage' => 'interview']);
        return back()->with('toast', __('اتحددت المقابلة.'));
    }

    public function updateInterview(Request $request, RecruitmentInterview $interview)
    {
        $rules = $this->interviewRules();
        $rules['candidate_id'] = ['sometimes'] + $rules['candidate_id'];
        $interview->update($request->validate($rules));
        return back()->with('toast', __('تم حفظ المقابلة.'));
    }

    public function evaluateInterview(Request $request, RecruitmentInterview $interview)
    {
        $data = $request->validate([
            'rating' => ['required', 'integer', 'min:1', 'max:5'],
            'note' => ['nullable', 'string', 'max:2000'],
        ]);
        $interview->update($data + ['status' => 'done']);
        return back()->with('toast', __('اتسجل تقييم المقابلة.'));
    }

    public function cancelInterview(RecruitmentInterview $interview)
    {
        $interview->update(['status' => 'cancelled']);
        return back()->with('toast', __('اتلغت المقابلة.'));
    }
}
