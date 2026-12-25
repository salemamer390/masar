<?php

namespace App\Console\Commands;

use App\Models\Company;
use App\Services\PageCheckService;
use Illuminate\Console\Command;

/**
 * فحص كل صفحات الشركة بعد أي رفع: يفتح المسارات GET المسجّلة بحساب مدير
 * الشركة ويسجّل من يفشل ولماذا. لا يرسل أي نموذج ولا يغيّر بيانات.
 */
class CheckPages extends Command
{
    protected $signature = 'app:check-pages
        {--company= : رقم الشركة المطلوب فحصها}
        {--user= : بريد المستخدم الذي يتم الدخول به (الافتراضي: مدير الشركة)}
        {--start=0 : رقم أول صفحة في هذه الدفعة}
        {--limit=25 : أقصى عدد صفحات في التشغيل الواحد}
        {--pause=0 : انتظار بالمللي ثانية بين الصفحات}
        {--only= : فحص المسارات التي تبدأ بهذه البادئات فقط، مفصولة بفاصلة}';

    protected $description = 'فحص صفحات الشركة والتأكد أنها تفتح بدون أخطاء';

    public function handle(PageCheckService $checker): int
    {
        $companyId = (int) ($this->option('company') ?: config('app.page_check_company'));
        $email = $this->option('user') ?: config('app.page_check_user');

        if (!$companyId) {
            $companies = Company::query()->orderBy('id')->get(['id', 'name'])
                ->map(fn ($c) => $c->id.' = '.$c->name)->implode(' | ');
            $this->error('حدد الشركة: --company=رقم الشركة. الشركات: '.$companies);
            $this->line('استخدم شركة اختبار فقط: صفحات الرواتب تعيد حساب المسودات عند فتحها.');

            return self::FAILURE;
        }

        $user = $checker->userForCompany($companyId, $email);
        if (!$user) {
            $this->error('لا يوجد مستخدم لهذه الشركة. حدد --user=بريد المستخدم.');

            return self::FAILURE;
        }

        [$covered, $skipped] = $checker->pages();

        $only = array_values(array_filter(array_map('trim', explode(',', (string) $this->option('only')))));
        if ($only) {
            $covered = array_values(array_filter($covered, function ($page) use ($only) {
                foreach ($only as $prefix) {
                    if (str_starts_with(ltrim($page['uri'], '/'), trim($prefix, '/'))) {
                        return true;
                    }
                }

                return false;
            }));
        }

        $start = max(0, (int) $this->option('start'));
        $limit = max(1, (int) $this->option('limit'));
        $batch = array_slice($covered, $start, $limit);

        $this->line('الدخول بحساب: '.$user->email.' — شركة #'.$user->company_id);
        $this->line('صفحات مسجّلة: '.count($covered).' — تُفحص الآن: '.count($batch)
            .' (من '.($start + 1).' إلى '.($start + count($batch)).')');

        $results = $checker->run($batch, $user, max(0, (int) $this->option('pause')));

        $this->newLine();
        $this->table(
            ['الصفحة', 'الحالة', 'النتيجة', 'السبب'],
            array_map(fn ($r) => [
                $r['uri'],
                (string) $r['status'],
                $this->verdictLabel($r['verdict']),
                mb_substr((string) $r['reason'], 0, 90),
            ], $results)
        );

        $failures = array_values(array_filter($results, fn ($r) => $r['verdict'] === 'fail'));
        $skippedByPermission = array_values(array_filter($results, fn ($r) => $r['verdict'] === 'skipped'));
        $passed = count($results) - count($failures) - count($skippedByPermission);

        $this->newLine();
        $this->info('تم فحص '.count($results).' صفحة: '.$passed.' سليمة، '.count($failures).' فاشلة، '
            .count($skippedByPermission).' بدون صلاحية.');

        if ($failures) {
            $this->error('الصفحات الفاشلة:');
            foreach ($failures as $failure) {
                $this->line(' - '.$failure['uri'].' ('.$failure['status'].'): '.$failure['reason']);
            }
        }

        if ($skippedByPermission) {
            $this->warn('بدون صلاحية (لم تُحسب فاشلة): '.implode(', ', array_column($skippedByPermission, 'uri')));
        }

        if ($skipped) {
            $this->line('صفحات غير مشمولة: '.count($skipped).' — '.implode(', ', array_slice(array_column($skipped, 'uri'), 0, 15))
                .(count($skipped) > 15 ? ' …' : ''));
        }

        $next = $start + count($batch);
        if ($next < count($covered)) {
            $this->warn('بقيت صفحات. أكمل بـ: php artisan app:check-pages --company='.$companyId.' --start='.$next);
        }

        return $failures ? self::FAILURE : self::SUCCESS;
    }

    private function verdictLabel(string $verdict): string
    {
        return match ($verdict) {
            'pass' => 'سليمة',
            'skipped' => 'بدون صلاحية',
            default => 'فاشلة',
        };
    }
}
