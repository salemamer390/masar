<?php

namespace App\Services\Recruitment;

use App\Models\RecruitmentCandidate;
use App\Models\RecruitmentJob;
use RuntimeException;

/**
 * Turns spreadsheet rows (from an uploaded Excel/CSV file or a Google Sheet)
 * into candidates of one company. Duplicates are skipped by phone or email,
 * against existing candidates and inside the same file.
 */
class CandidateIngest
{
    public const MAX_ROWS = 2000;

    private const HEADERS = [
        'name' => ['fullname', 'name', 'الاسم', 'اسم'],
        'phone' => ['phone', 'mobile', 'tel', 'whatsapp', 'تليفون', 'هاتف', 'موبايل', 'محمول', 'واتس', 'رقم'],
        'email' => ['email', 'mail', 'بريد', 'ايميل', 'إيميل'],
        'job' => ['job', 'position', 'role', 'وظيف', 'المسمى', 'المنصب'],
    ];

    /**
     * @param array<int, array<int, string>> $rows spreadsheet rows, first non-empty row is the header
     * @return array{added:int,duplicates:int,skipped:int}
     */
    public function ingest(array $rows, int $companyId, string $source): array
    {
        $rows = array_values(array_filter($rows, fn ($r) => is_array($r) && trim(implode('', array_map('strval', $r))) !== ''));
        if (count($rows) < 2) {
            throw new RuntimeException(__('الملف فارغ أو فيه صف العناوين فقط.'));
        }
        if (count($rows) - 1 > self::MAX_ROWS) {
            throw new RuntimeException(__('الملف أكبر من الحد المسموح (:max صف).', ['max' => self::MAX_ROWS]));
        }

        $map = $this->mapHeaders(array_shift($rows));
        if (! isset($map['name'])) {
            throw new RuntimeException(__('ماقدرتش ألاقي عمود الاسم. اكتب في الصف الأول عناوين الأعمدة، وعمود اسمه «الاسم».'));
        }

        $jobs = RecruitmentJob::query()->where('company_id', $companyId)->get()
            ->mapWithKeys(fn ($j) => [mb_strtolower(trim($j->title)) => $j->id]);

        $existing = RecruitmentCandidate::query()->where('company_id', $companyId)->get(['phone_key', 'email']);
        $phones = $existing->pluck('phone_key')->filter()->flip()->all();
        $emails = $existing->pluck('email')->filter()->map(fn ($e) => mb_strtolower($e))->flip()->all();

        $added = $duplicates = $skipped = 0;
        foreach ($rows as $row) {
            $name = trim((string) ($row[$map['name']] ?? ''));
            $phone = isset($map['phone']) ? trim((string) ($row[$map['phone']] ?? '')) : '';
            $email = isset($map['email']) ? trim((string) ($row[$map['email']] ?? '')) : '';
            $jobText = isset($map['job']) ? trim((string) ($row[$map['job']] ?? '')) : '';
            if ($name === '') {
                $skipped++;
                continue;
            }
            if ($email !== '' && ! filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $email = '';
            }
            $phoneKey = RecruitmentCandidate::phoneKey($phone);
            if ($phoneKey !== null && strlen($phoneKey) < 7) {
                $phoneKey = null;
            }
            $emailKey = $email !== '' ? mb_strtolower($email) : null;
            if (($phoneKey !== null && isset($phones[$phoneKey])) || ($emailKey !== null && isset($emails[$emailKey]))) {
                $duplicates++;
                continue;
            }
            $jobId = $jobText !== '' ? ($jobs[mb_strtolower($jobText)] ?? null) : null;
            RecruitmentCandidate::create([
                'company_id' => $companyId,
                'recruitment_job_id' => $jobId,
                'full_name' => mb_substr($name, 0, 190),
                'phone' => $phone !== '' ? mb_substr($phone, 0, 50) : null,
                'phone_key' => $phoneKey,
                'email' => $email !== '' ? mb_substr($email, 0, 190) : null,
                'stage' => 'applied',
                'source' => $source,
                'notes' => ($jobText !== '' && $jobId === null) ? mb_substr(__('الوظيفة المذكورة في الملف:') . ' ' . $jobText, 0, 500) : null,
            ]);
            if ($phoneKey !== null) {
                $phones[$phoneKey] = true;
            }
            if ($emailKey !== null) {
                $emails[$emailKey] = true;
            }
            $added++;
        }

        return ['added' => $added, 'duplicates' => $duplicates, 'skipped' => $skipped];
    }

    /** @return array<string,int> */
    private function mapHeaders(array $header): array
    {
        $map = [];
        foreach ($header as $index => $label) {
            $text = mb_strtolower(preg_replace('/[\s_\-]+/u', '', trim((string) $label)));
            if ($text === '') {
                continue;
            }
            foreach (self::HEADERS as $field => $needles) {
                if (isset($map[$field])) {
                    continue;
                }
                foreach ($needles as $needle) {
                    if (str_contains($text, $needle)) {
                        // "اسم الوظيفة" is the job, not the candidate name.
                        if ($field === 'name' && (str_contains($text, 'وظيف') || str_contains($text, 'job'))) {
                            continue;
                        }
                        $map[$field] = $index;
                        continue 3;
                    }
                }
            }
        }
        return $map;
    }
}
