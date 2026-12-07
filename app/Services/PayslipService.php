<?php

namespace App\Services;

use App\Models\PayrollRecord;
use Mpdf\Mpdf;
use Symfony\Component\HttpFoundation\Response;

/**
 * One payslip, rendered one way. The HR payslip screen and the employee's own
 * download both go through here, so the two can never show different numbers.
 */
class PayslipService
{
    /** Earnings, deductions and totals exactly as the payslip prints them. */
    public function viewData(PayrollRecord $payrollRecord): array
    {
        $payrollRecord->loadMissing(['employee.department', 'employee.job', 'salary']);
        $snapshot = (array) ($payrollRecord->calculation_snapshot ?? []);
        $inputs = (array) ($snapshot['inputs'] ?? []);
        $positive = static fn ($value): bool => (float) $value > 0;
        $advance = (float) data_get($inputs, 'advance_earnings', data_get($snapshot, 'advance_earnings', 0));

        $allowances = array_values(array_filter([
            [__('بدل السكن'), (float) $payrollRecord->housing_allowance],
            [__('بدل الانتقال'), (float) $payrollRecord->transportation_allowance],
            [__('بدل الوجبة'), (float) $payrollRecord->meal_allowance],
            [__('بدل ملبس'), (float) $payrollRecord->clothing_allowance],
        ], fn ($item) => $positive($item[1])));
        if (!$allowances && (float) $payrollRecord->allowances > 0) {
            $allowances[] = [__('البدلات'), (float) $payrollRecord->allowances];
        }

        $overtime = array_values(array_filter([
            [__('الإضافي النهاري'), (float) ($payrollRecord->day_overtime_amount ?: $payrollRecord->ot_day_amount)],
            [__('الإضافي الليلي'), (float) ($payrollRecord->night_overtime_amount ?: $payrollRecord->ot_night_amount)],
            [__('عمل يوم عطلة رسمية'), (float) $payrollRecord->official_holiday_amount],
            [__('عمل يوم راحة'), (float) $payrollRecord->weekly_rest_amount],
            [__('الإضافي'), (float) $payrollRecord->overtime_amount],
        ], fn ($item) => $positive($item[1])));
        if (count($overtime) > 1) {
            $overtime = array_values(array_filter($overtime, fn ($item) => $item[0] !== __('الإضافي')));
        }

        $additional = array_values(array_filter([
            [__('المكافآت'), (float) $payrollRecord->bonus],
            [__('الحوافز'), (float) $payrollRecord->incentives],
            [__('العمولات'), (float) $payrollRecord->commission],
            [__('نصيب الأرباح'), (float) $payrollRecord->profit_share],
            [__('استحقاقات أخرى'), (float) $payrollRecord->other_earnings],
            [__('السلفة المصروفة'), $advance],
        ], fn ($item) => $positive($item[1])));

        $earnings = array_merge(
            [[__('المستحق حتى اليوم'), (float) data_get($snapshot, 'to_date_entitlement', $payrollRecord->basic_salary)]],
            $allowances,
            $overtime,
            $additional,
        );
        $deductions = array_values(array_filter([
            [__('تأمين الموظف'), (float) $payrollRecord->employee_insurance],
            [__('الضريبة'), (float) $payrollRecord->income_tax],
            [__('صندوق الشهداء'), (float) $payrollRecord->martyrs_fund],
            [__('خصم الغياب'), (float) $payrollRecord->absence_deduction],
            [__('خصم الجزاءات'), (float) $payrollRecord->penalty_deduction],
            ...$this->timeDeductionLines($snapshot, (float) ($payrollRecord->attendance_time_deduction ?? 0)),
            [__('قسط السلفة'), (float) $payrollRecord->loans],
            [__('استقطاعات أخرى'), (float) $payrollRecord->other_deductions],
        ], fn ($item) => $positive($item[1])));

        return [
            'record' => $payrollRecord,
            'earnings' => $earnings,
            'deductions' => $deductions,
            'earningsTotal' => collect($earnings)->sum(fn ($item) => (float) $item[1]),
            'deductionsTotal' => collect($deductions)->sum(fn ($item) => (float) $item[1]),
            'net' => (float) $payrollRecord->net_salary,
        ];
    }

    /** Render a standalone, print-ready payslip. The screen drawer is not used. */
    public function pdf(PayrollRecord $payrollRecord): Response
    {
        $payrollRecord->load(['employee.department', 'employee.job', 'salary']);
        $snapshot = (array) ($payrollRecord->calculation_snapshot ?? []);
        $inputs = (array) ($snapshot['inputs'] ?? []);
        $positive = static fn ($value): bool => (float) $value > 0;
        $advance = (float) data_get($inputs, 'advance_earnings', data_get($snapshot, 'advance_earnings', 0));

        $allowances = array_values(array_filter([
            [__('بدل السكن'), (float) $payrollRecord->housing_allowance],
            [__('بدل الانتقال'), (float) $payrollRecord->transportation_allowance],
            [__('بدل الوجبة'), (float) $payrollRecord->meal_allowance],
            [__('بدل ملبس'), (float) $payrollRecord->clothing_allowance],
        ], fn ($item) => $positive($item[1])));
        if (!$allowances && (float) $payrollRecord->allowances > 0) {
            $allowances[] = [__('البدلات'), (float) $payrollRecord->allowances];
        }

        $overtime = array_values(array_filter([
            [__('الإضافي النهاري'), (float) ($payrollRecord->day_overtime_amount ?: $payrollRecord->ot_day_amount)],
            [__('الإضافي الليلي'), (float) ($payrollRecord->night_overtime_amount ?: $payrollRecord->ot_night_amount)],
            [__('عمل يوم عطلة رسمية'), (float) $payrollRecord->official_holiday_amount],
            [__('عمل يوم راحة'), (float) $payrollRecord->weekly_rest_amount],
            [__('الإضافي'), (float) $payrollRecord->overtime_amount],
        ], fn ($item) => $positive($item[1])));
        if (count($overtime) > 1) {
            $overtime = array_values(array_filter($overtime, fn ($item) => $item[0] !== __('الإضافي')));
        }

        $additional = array_values(array_filter([
            [__('المكافآت'), (float) $payrollRecord->bonus],
            [__('الحوافز'), (float) $payrollRecord->incentives],
            [__('العمولات'), (float) $payrollRecord->commission],
            [__('نصيب الأرباح'), (float) $payrollRecord->profit_share],
            [__('استحقاقات أخرى'), (float) $payrollRecord->other_earnings],
            [__('السلفة المصروفة'), $advance],
        ], fn ($item) => $positive($item[1])));

        $earnings = array_merge(
            [[__('المستحق حتى اليوم'), (float) data_get($snapshot, 'to_date_entitlement', $payrollRecord->basic_salary)]],
            $allowances,
            $overtime,
            $additional,
        );
        $deductions = array_values(array_filter([
            [__('تأمين الموظف'), (float) $payrollRecord->employee_insurance],
            [__('الضريبة'), (float) $payrollRecord->income_tax],
            [__('صندوق الشهداء'), (float) $payrollRecord->martyrs_fund],
            [__('خصم الغياب'), (float) $payrollRecord->absence_deduction],
            [__('خصم الجزاءات'), (float) $payrollRecord->penalty_deduction],
            ...$this->timeDeductionLines($snapshot, (float) ($payrollRecord->attendance_time_deduction ?? 0)),
            [__('قسط السلفة'), (float) $payrollRecord->loans],
            [__('استقطاعات أخرى'), (float) $payrollRecord->other_deductions],
        ], fn ($item) => $positive($item[1])));

        $viewData = $this->viewData($payrollRecord);

        $viewData = $this->viewData($payrollRecord);

        $tempDir = storage_path('app/mpdf');
        if (!is_dir($tempDir)) {
            mkdir($tempDir, 0775, true);
        }

        $employeeName = trim((string) ($payrollRecord->employee?->full_name ?? 'employee'));
        // Keep the employee's name (including Arabic letters) in the downloaded filename.
        $employeeName = preg_replace('/[^\pL\pN]+/u', '-', $employeeName) ?: 'employee';
        $employeeName = trim($employeeName, '-_');
        $monthName = $payrollRecord->payroll_month?->format('Y-m') ?: 'period';
        $fileName = 'payslip-' . $employeeName . '-' . $monthName . '.pdf';
        $encodedFileName = rawurlencode($fileName);
        $title = 'Payslip - ' . ($payrollRecord->employee?->full_name ?? $payrollRecord->id);

        // Try the normal size first, then slightly smaller sizes. Keep automatic page
        // breaks enabled in every attempt so content is never clipped.
        $render = function (float $scale, bool $allowPageBreaks) use ($viewData, $tempDir, $title): Mpdf {
            $mpdf = new Mpdf([
                'mode' => 'utf-8',
                'format' => 'A4',
                'orientation' => 'P',
                'tempDir' => $tempDir,
                'default_font' => 'dejavusans',
                'directionality' => app()->getLocale() === 'ar' ? 'rtl' : 'ltr',
                'margin_left' => 14, 'margin_right' => 14,
                'margin_top' => 14, 'margin_bottom' => 14,
                'margin_header' => 0, 'margin_footer' => 0,
                'shrink_tables_to_fit' => 1,
            ]);
            if (!$allowPageBreaks) {
                $mpdf->SetAutoPageBreak(false);
            }
            $mpdf->SetTitle($title);
            $html = view('payroll.payslip-pdf', $viewData + ['scale' => $scale])->render();
            // The PDF view is server-rendered only; no scripts or buttons may affect pagination.
            $html = preg_replace('~<script\\b[^>]*>.*?</script>~is', '', $html);
            $html = preg_replace('~<button\\b[^>]*>.*?</button>~is', '', $html);
            $mpdf->WriteHTML($html);

            return $mpdf;
        };

        $mpdf = null;
        foreach ([1.0, 0.92, 0.84, 0.76] as $scale) {
            $attempt = $render($scale, true);
            if ((int) $attempt->page === 1) {
                $mpdf = $attempt;
                break;
            }
            \Illuminate\Support\Facades\Log::warning('Payslip PDF overflowed one page', ['record' => $payrollRecord->id, 'pages' => (int) $attempt->page, 'scale' => $scale]);
        }
        $mpdf ??= $render(0.76, true);

        return response($mpdf->Output('', 'S'), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="' . $fileName . '"; filename*=UTF-8\'\'' . $encodedFileName,
            'Cache-Control' => 'no-store, no-cache, must-revalidate',
        ]);
    }

    private function timeDeductionAmounts(mixed $snapshot, float $combined): array
    {
        $late = data_get($snapshot, 'attendance_late_deduction');
        $early = data_get($snapshot, 'attendance_early_deduction');
        if ($late === null && $early === null) {
            $late = $combined;
            $early = 0.0;
        }

        return array_filter(['late' => (float) $late, 'early' => (float) $early], fn (float $amount) => $amount > 0);
    }

    /** The two lines shown on the draft drawer and the payslip; a line appears only when it has an amount. */
    private function timeDeductionLines(mixed $snapshot, float $combined): array
    {
        $labels = ['late' => __('خصم وقت التأخير'), 'early' => __('خصم وقت الانصراف المبكر')];

        return array_map(fn (string $kind, float $amount) => [$labels[$kind], $amount], array_keys($amounts = $this->timeDeductionAmounts($snapshot, $combined)), $amounts);
    }
}
