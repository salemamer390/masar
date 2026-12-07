<?php

namespace App\Http\Middleware;

use App\Models\PayrollRun;
use App\Services\PayrollRunService;
use App\Support\CompanyContext;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/**
 * Hosting without cron never runs payroll:close-periods, so a period whose correction
 * days are over would stay Draft for ever and its employee payslips would never unlock.
 * The same close runs from normal page requests instead: one indexed lookup per request,
 * skipped when nothing is due, for the signed-in user's company only. Every close goes
 * through PayrollRunService::closeRun, the single lock path the command uses, so no
 * payroll rule changes here. It is idempotent and locks the run row, so two requests
 * cannot close the same run twice.
 */
class RunPayrollPeriodClose
{
    /** At most one check per request, whatever the request touches. */
    private static bool $checked = false;

    public function handle(Request $request, Closure $next)
    {
        if (!self::$checked) {
            self::$checked = true;
            $this->closeDue($request);
        }

        return $next($request);
    }

    private function closeDue(Request $request): void
    {
        $companyId = (int) ($request->user()?->company_id ?? 0);
        if (!$companyId || !$request->isMethod('GET')) return;

        try {
            $today = Carbon::today()->toDateString();
            $due = CompanyContext::run($companyId, fn () => PayrollRun::withoutGlobalScopes()
                ->where('company_id', $companyId)
                ->whereIn('status', ['Draft', 'Approved'])
                ->whereNotNull('closes_at')
                ->whereDate('closes_at', '<=', $today)
                ->pluck('id'));

            if ($due->isEmpty()) return;

            $service = app(PayrollRunService::class);
            foreach ($due as $runId) {
                CompanyContext::run($companyId, function () use ($runId, $service) {
                    $run = PayrollRun::withoutGlobalScopes()->find($runId);
                    if (!$run || !in_array($run->status, ['Draft', 'Approved'], true)) return;
                    try {
                        $service->closeRun($run, true);
                    } catch (\Throwable $e) {
                        report($e);
                    }
                });
            }
        } catch (\Throwable $e) {
            report($e);
        }
    }
}
