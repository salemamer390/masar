<?php

namespace App\Http\Controllers;

use App\Models\Company;
use App\Services\PageCheckService;
use Illuminate\Http\Request;

/**
 * فحص صفحات الشركة من لوحة المالك: الاستضافة المجانية بلا طرفية، فالتشغيل
 * هنا بدفعات صغيرة (start/limit) بدل أمر artisan، بنفس منطق
 * App\Console\Commands\CheckPages وبنفس الخدمة.
 *
 * GET فقط، ولا يرسل أي نموذج. صفحات الرواتب تعيد حساب المسودات عند فتحها،
 * لذلك يُستخدم على شركة اختبار فقط.
 */
class OwnerPageCheckController extends Controller
{
    public function index(Request $request, PageCheckService $checker)
    {
        $companies = Company::query()->orderBy('name')->get(['id', 'name']);

        $companyId = (int) $request->query('company');
        $start = max(0, (int) $request->query('start', 0));
        $limit = min(40, max(5, (int) $request->query('limit', 15)));

        $company = $companyId ? $companies->firstWhere('id', $companyId) : null;
        $user = $company ? $checker->userForCompany($company->id) : null;

        [$covered, $skipped] = $checker->pages();

        $results = [];
        $nextStart = null;

        if ($user) {
            $batch = array_slice($covered, $start, $limit);
            $results = $checker->run($batch, $user);
            $nextStart = ($start + count($batch)) < count($covered) ? $start + count($batch) : null;
        }

        $failures = array_values(array_filter($results, fn ($r) => $r['verdict'] === 'fail'));
        $noPermission = array_values(array_filter($results, fn ($r) => $r['verdict'] === 'skipped'));

        return view('owner.check-pages', [
            'companies' => $companies,
            'company' => $company,
            'user' => $user,
            'results' => $results,
            'failures' => $failures,
            'noPermission' => $noPermission,
            'passed' => count($results) - count($failures) - count($noPermission),
            'total' => count($covered),
            'skipped' => $skipped,
            'start' => $start,
            'limit' => $limit,
            'nextStart' => $nextStart,
        ]);
    }
}
