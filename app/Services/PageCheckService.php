<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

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
    private const SKIP_PREFIXES = ['owner', 'mobile', 'api', 'iclock', '_ignition', 'storage', 'up', 'build', 'vendor'];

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
    public function pages(): array
    {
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

            foreach (self::SKIP_PREFIXES as $prefix) {
                if ($uri === $prefix || str_starts_with($uri, $prefix.'/')) {
                    $skipped[] = ['uri' => '/'.$uri, 'reason' => 'خارج نطاق الشركة ('.$prefix.')'];
                    continue 2;
                }
            }

            if (str_contains($uri, '{')) {
                $skipped[] = ['uri' => '/'.$uri, 'reason' => 'يحتاج معرّفًا أو قيمة في العنوان'];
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
