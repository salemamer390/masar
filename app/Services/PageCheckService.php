<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * فحص صفحات الشركة: يفتح كل مسار GET مسجّل داخل نفس العملية (بدون شبكة)،
 * بحساب مدير الشركة، ويسجّل لكل صفحة الحالة وسبب الفشل.
 *
 * لماذا داخل نفس العملية؟ لأن الاستضافة المجانية تضع تحدي جافاسكربت على كل
 * طلب وتحدّ عدد الطلبات، فأي فحص يمر على الشبكة سيرى صفحة التحدي لا التطبيق.
 *
 * الفحص للقراءة فقط: لا يرسل أي نموذج. بعض صفحات GET تعيد حساب مسودات
 * الرواتب أو تسجّل غياب اليوم عند فتحها، لذلك يُشغَّل على شركة اختبار فقط.
 */
class PageCheckService
{
    /** مسارات خارج نطاق الشركة: لوحة المالك، تطبيق الموبايل، وملفات النظام. */
    private const SKIP_PREFIXES = ['owner', 'mobile', 'api', 'iclock', '_ignition', 'storage', 'up', 'build', 'vendor',
        'reset-password', 'email', 'join', 'locale'];

    /** علامات خطأ داخل الصفحة نفسها: صفحة 200 قد تكون صفحة خطأ. */
    private const BODY_MARKERS = [
        'Whoops',
        'Server Error',
        'not defined',
        'Route [',
        'SQLSTATE',
        'Undefined variable',
        'Undefined array key',
        'htmlspecialchars()',
        'Call to a member function',
        'Too few arguments',
        'Class "',
        'Target class',
        'Trying to access array offset',
        'Uncaught',
    ];

    /**
     * @return array{0: array<int, array{uri: string, name: ?string}>, 1: array<int, array{uri: string, reason: string}>}
     */
    public function pages(int $companyId = 0): array
    {
        // المتصل قد يمرّر الشركة؛ وإلا نأخذها من رابط الفحص (?company=) أو من الإعداد.
        if (!$companyId) {
            $companyId = (int) (request()->query('company') ?: config('app.page_check_company'));
        }

        $covered = [];
        $skipped = [];

        foreach (app('router')->getRoutes() as $route) {
            if (!in_array('GET', $route->methods(), true)) {
                continue;
            }

            $uri = trim($route->uri(), '/');
            $name = $route->getName();

            if ($name === 'logout') {
                continue;
            }

            // حساب الموظف شيء وحساب مدير الشركة شيء آخر: بوابة الموظف ترفض المدير
            // عن قصد، ففحصها بحساب المدير لا يقول شيئًا عن سلامتها.
            if ($uri === 'me' || str_starts_with($uri, 'me/')) {
                $skipped[] = ['uri' => '/'.$uri, 'reason' => 'صفحة حساب الموظف — تُفتح بحساب موظف لا بحساب مدير الشركة'];
                continue;
            }

            foreach (self::SKIP_PREFIXES as $prefix) {
                if ($uri === $prefix || str_starts_with($uri, $prefix.'/')) {
                    $skipped[] = ['uri' => '/'.$uri, 'reason' => 'خارج نطاق الشركة ('.$prefix.')'];
                    continue 2;
                }
            }

            if (str_contains($uri, '{')) {
                try {
                    [$resolved, $why] = $companyId
                        ? $this->resolvePage($uri, $companyId)
                        : [null, 'يحتاج معرّفًا أو قيمة في العنوان'];
                } catch (\Throwable $e) {
                    [$resolved, $why] = [null, 'تعذّر تجهيز معرّف: '.$e->getMessage()];
                }

                if ($resolved === null) {
                    $skipped[] = ['uri' => '/'.$uri, 'reason' => $why];
                    continue;
                }

                $covered[] = ['uri' => '/'.$resolved, 'name' => $name, 'auth' => true];
                continue;
            }

            $covered[] = [
                'uri' => '/'.$uri,
                'name' => $name,
                // صفحة محمية؟ التحويل منها إلى تسجيل الدخول يعني أن الجلسة لم تُعتمد.
                'auth' => (bool) preg_grep('/^auth(:|$)/', $route->gatherMiddleware()),
            ];
        }

        usort($covered, fn ($a, $b) => strcmp($a['uri'], $b['uri']));

        return [$covered, $skipped];
    }


    /**
     * صفحة تحتاج معرّفًا: نستخدم سجلًا حقيقيًا من شركة الفحص نفسها، أو نقول
     * ما البيانات الناقصة بدل تخطيها بصمت. لا يُستخدم أي سجل من شركة أخرى.
     *
     * @return array{0: ?string, 1: string}
     */
    private function resolvePage(string $uri, int $companyId): array
    {
        $employee = DB::table('employees')->where('company_id', $companyId)->orderBy('id')->value('id');
        $viaEmployee = function (string $table) use ($companyId) {
            return DB::table($table.' as t')
                ->join('employees as e', 'e.id', '=', 't.employee_id')
                ->where('e.company_id', $companyId)->orderBy('t.id')->value('t.id');
        };
        $own = fn (string $table) => DB::table($table)->where('company_id', $companyId)->orderBy('id')->value('id');

        $need = fn (string $what) => [null, 'يحتاج '.$what.' في شركة الاختبار'];

        return match (true) {
            $uri === 'employees/{employee}' => $employee ? ['employees/'.$employee, ''] : $need('موظفًا'),
            $uri === 'employees/{employee}/photo' => ($id = DB::table('employees')->where('company_id', $companyId)
                ->whereNotNull('profile_photo_path')->where('profile_photo_path', '!=', '')->orderBy('id')->value('id'))
                ? ['employees/'.$id.'/photo', ''] : $need('موظفًا له صورة شخصية'),
            str_starts_with($uri, 'employees/{employee}/') => $employee ? [str_replace('{employee}', (string) $employee, $uri), ''] : $need('موظفًا'),
            $uri === 'employees/import-rows/{row}' => ($id = $own('employee_import_rows')) ? ['employees/import-rows/'.$id, ''] : $need('بطاقة استيراد'),
            $uri === 'attendance/archive/{archive}' || $uri === 'attendance/archive/{archive}/export' => ($id = $own('attendance_period_archives'))
                ? [str_replace('{archive}', (string) $id, $uri), ''] : $need('فترة حضور مؤرشفة'),
            $uri === 'attendance/import-batches/{batch}' => ($id = Schema::hasColumn('attendance_import_batches', 'company_id') ? $own('attendance_import_batches') : null)
                ? ['attendance/import-batches/'.$id, ''] : $need('دفعة استيراد'),
            $uri === 'attendance/exceptions/{day}' => ($id = $own('attendance_import_days')) ? ['attendance/exceptions/'.$id, ''] : $need('يوم بصمة للمراجعة'),
            str_starts_with($uri, 'attendance/import-result/') => [null, 'يحتاج توكن استيراد حيًّا (ينتهي بعد ٣٠ دقيقة)'],
            // كشف الراتب يأخذ معرّف سجل الراتب لا معرّف الموظف، وأحدث سجل هو الذي تفتحه الصفحة فعلًا.
            $uri === 'employee-salaries/{payrollRecord}/payslip-pdf' || $uri === 'payslips/{payrollRecord}/pdf' => ($id = DB::table('payroll_records as r')
                ->join('employees as e', 'e.id', '=', 'r.employee_id')
                ->where('r.company_id', $companyId)->orderByDesc('r.id')->value('r.id'))
                ? [str_replace('{payrollRecord}', (string) $id, $uri), ''] : $need('سجل راتب مربوط بالشركة'),
            $uri === 'salaries/{salary}/details' => ($id = $viaEmployee('salaries')) ? ['salaries/'.$id.'/details', ''] : $need('هيكل راتب'),
            $uri === 'settlements/{settlement}' => ($id = $own('settlements')) ? ['settlements/'.$id, ''] : $need('تسوية خدمة'),
            $uri === 'documents/{document}/preview' => ($id = $viaEmployee('documents')) ? ['documents/'.$id.'/preview', ''] : $need('مستندًا مرفوعًا'),
            $uri === 'leaves/{leave}/document' => ($id = $viaEmployee('leaves')) ? ['leaves/'.$id.'/document', ''] : $need('إجازة لها مرفق'),
            $uri === 'requests/{hrRequest}/edit-data' => ($id = $viaEmployee('hr_requests')) ? ['requests/'.$id.'/edit-data', ''] : $need('طلب HR'),
            $uri === 'insurance/{insuranceRecord}/form' => ($id = $viaEmployee('insurance_records')) ? ['insurance/'.$id.'/form', ''] : $need('سجل تأمين'),
            $uri === 'recruitment/candidates/{candidate}/cv' => ($id = $own('recruitment_candidates')) ? ['recruitment/candidates/'.$id.'/cv', ''] : $need('مرشّحًا له سيرة ذاتية'),
            $uri === 'jobs/summary-history/{snapshot}' || $uri === 'jobs/summary-history/{snapshot}/export' => ($id = $own('monthly_summary_snapshots'))
                ? [str_replace('{snapshot}', (string) $id, $uri), ''] : $need('لقطة ملخص محفوظة'),
            $uri === 'fingerprint/devices/{fingerprintDevice}' || $uri === 'fingerprint/devices/{fingerprintDevice}/edit' => ($id = Schema::hasColumn('fingerprint_devices', 'company_id') ? $own('fingerprint_devices') : null)
                ? [str_replace('{fingerprintDevice}', (string) $id, $uri), ''] : $need('جهاز بصمة مسجّلًا'),
            $uri === 'dashboard/details/{type}' => ['dashboard/details/employees', ''],
            $uri === 'master/{type}' => ['master/departments', ''],
            $uri === 'reports/{type}' => ['reports/summary', ''],
            $uri === 'reports/{type}/export' => ['reports/summary/export', ''],
            str_starts_with($uri, 'solutions/') || str_starts_with($uri, 'articles/') => [null, 'صفحة تسويقية تحتاج slug منشورًا'],
            default => [null, 'لا يوجد معرّف معروف لهذا المسار'],
        };
    }

    /** مدير الشركة الذي يُفحص بها الموقع. */
    public function userForCompany(int $companyId, ?string $email = null): ?User
    {
        $query = User::query()->where('company_id', $companyId);

        if ($email) {
            return (clone $query)->where('email', $email)->first();
        }

        return (clone $query)->whereHas('role', fn ($role) => $role->where('name', 'company_manager'))->first()
            ?? (clone $query)->orderByDesc('id')->first();
    }

    /**
     * @param  array<int, array{uri: string, name: ?string}>  $pages
     * @return array<int, array<string, mixed>>
     */
    public function run(array $pages, User $user, int $pauseMs = 0): array
    {
        $kernel = app(\Illuminate\Contracts\Http\Kernel::class);
        $results = [];

        foreach ($pages as $page) {
            $logStart = $this->logSize();
            $status = null;
            $location = null;
            $body = '';
            $thrown = null;

            try {
                $request = Request::create($page['uri'], 'GET', [], [], [], $this->serverVars());
                // الجلسة تُزرع بمستخدم الشركة: بعض الصفحات (كشف الراتب مثلًا) تقارن
                // شركة السجل بشركة المستخدم من الجلسة، فبدونها ترد 404 داخل الفحص
                // بينما تفتح عادي في المتصفح.
                $request->setLaravelSession(app('session.store'));
                $request->session()->put(Auth::guard('web')->getName(), $user->getAuthIdentifier());
                $request->session()->save();
                Auth::shouldUse('web');
                Auth::guard('web')->setUser($user);
                $response = $kernel->handle($request);
                $status = $response->getStatusCode();
                $location = $response->headers->get('Location');
                $body = (string) $response->getContent();
                $kernel->terminate($request, $response);
            } catch (\Throwable $e) {
                $thrown = get_class($e).': '.$e->getMessage();
                $status = 500;
            }

            $logLine = $this->newLog($logStart);
            [$exceptionClass, $exceptionMessage] = $this->parseLog($logLine);

            [$verdict, $reason] = $this->judge($page, $status, $location, $body, $thrown, $exceptionClass, $exceptionMessage);

            // 404 على مسار مسجّل: نذكر الحساب الذي فُحص به، لأن الفرق بين الفحص
            // والطلب الحقيقي يكون غالبًا في حساب الدخول نفسه.
            if ($status === 404) {
                $reason .= ' — فُحص بمستخدم #'.(Auth::guard('web')->id() ?? '؟')
                    .' شركة '.(Auth::guard('web')->user()?->company_id ?? '؟');
            }

            $results[] = [
                'uri' => $page['uri'],
                'name' => $page['name'],
                'status' => $status,
                'verdict' => $verdict,
                'reason' => $reason,
                'location' => $location,
            ];

            if ($pauseMs > 0) {
                usleep($pauseMs * 1000);
            }
        }

        return $results;
    }

    /** عنوان الموقع الحقيقي، حتى تُبنى الروابط في الصفحات كما يراها المستخدم. */
    private function serverVars(): array
    {
        $url = parse_url((string) config('app.url'));
        $host = $url['host'] ?? 'localhost';
        $secure = ($url['scheme'] ?? 'http') === 'https';

        return [
            'HTTP_HOST' => $host,
            'SERVER_NAME' => $host,
            'SERVER_PORT' => $secure ? '443' : '80',
            'HTTPS' => $secure ? 'on' : 'off',
        ];
    }

    /** @return array{0: string, 1: string} */
    private function judge(array $page, ?int $status, ?string $location, string $body, ?string $thrown, string $exceptionClass, string $exceptionMessage): array
    {
        $exception = $thrown ?: ($exceptionClass !== '' ? $exceptionClass.': '.$exceptionMessage : '');

        if ($status !== null && $status >= 500) {
            return ['fail', $exception !== '' ? $exception : 'استجابة '.$status];
        }

        if ($status === 404) {
            return ['fail', 'صفحة غير موجودة (404) على مسار مسجّل'.($exception !== '' ? ' — '.$exception : '')];
        }

        if ($status === 403) {
            return ['skipped', 'المستخدم لا يملك صلاحية هذه الصفحة'];
        }

        if ($status === 419) {
            return ['fail', 'انتهت صلاحية الجلسة (419)'];
        }

        if ($exception !== '') {
            return ['fail', $exception];
        }

        if ($location) {
            if (!str_contains($location, '/login')) {
                return ['pass', 'تحويل إلى '.$location];
            }

            // صفحة عامة تحوّل إلى الدخول بنفسها: هذا سلوكها لا فشل.
            return !empty($page['auth'])
                ? ['fail', 'صفحة محمية حوّلت إلى تسجيل الدخول: الجلسة لم تُعتمد']
                : ['pass', 'تحويل مقصود إلى '.$location];
        }

        $marker = $this->bodyMarker($body);
        if ($marker !== null) {
            return ['fail', 'الصفحة نفسها صفحة خطأ: '.$marker];
        }

        return ['pass', ''];
    }

    private function bodyMarker(string $body): ?string
    {
        if ($body === '') {
            return null;
        }

        foreach (self::BODY_MARKERS as $marker) {
            if (stripos($body, $marker) !== false) {
                return $marker;
            }
        }

        return null;
    }

    private function logPath(): string
    {
        return storage_path('logs/laravel.log');
    }

    private function logSize(): int
    {
        $path = $this->logPath();

        return is_file($path) ? (int) filesize($path) : 0;
    }

    private function newLog(int $from): string
    {
        $path = $this->logPath();
        if (!is_file($path)) {
            return '';
        }

        $size = (int) filesize($path);
        if ($size <= $from) {
            return '';
        }

        $handle = @fopen($path, 'rb');
        if (!$handle) {
            return '';
        }

        fseek($handle, $from);
        $chunk = (string) fread($handle, min(200000, $size - $from));
        fclose($handle);

        return $chunk;
    }

    /** @return array{0: string, 1: string} */
    private function parseLog(string $log): array
    {
        if ($log === '' || !preg_match('/production\.ERROR: (.+?) \{/', $log, $m)) {
            return ['', ''];
        }

        $line = $m[1];

        if (preg_match('/\[object\] \(([\\\\A-Za-z0-9_]+)\(code: \d+\): (.+?) at /', $log, $c)) {
            return [$c[1], $c[2]];
        }

        return ['', $line];
    }
}
