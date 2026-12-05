<?php

namespace App\Services\Recruitment;

use App\Models\RecruitmentCandidate;
use App\Models\RecruitmentJob;
use RuntimeException;

/**
 * Turns spreadsheet rows (from an uploaded Excel/CSV file or a Google Sheet)
 * into candidates of one company.
 *
 * A row that matches an existing candidate of the same company (same phone or
 * email) updates that candidate instead of being skipped, so syncing the same
 * sheet again refreshes the name, position, job, CV link, notes and stage. The
 * sheet is only allowed to move a card forward, so a stage the user dragged on
 * the board is never pulled back by the next sync.
 *
 * The position column is kept as plain text on the candidate, so what the person
 * applied for shows on the card without a job being created in the jobs page. A
 * position that matches an existing job title also links that job.
 */
class CandidateIngest
{
    public const MAX_ROWS = 2000;

    private const HEADERS = [
        'name' => ['fullname', 'name', 'candidate', 'الاسم', 'اسم', 'مرشح'],
        'phone' => ['phone', 'mobile', 'tel', 'whatsapp', 'تليفون', 'هاتف', 'موبايل', 'محمول', 'واتس', 'رقم'],
        'email' => ['email', 'mail', 'بريد', 'ايميل', 'إيميل'],
        'job' => ['job', 'position', 'role', 'وظيف', 'المسمى', 'المنصب'],
        'cv' => ['cvlink', 'resume', 'cv', 'سيرة', 'سي في'],
        'status' => ['interviewstatus', 'status', 'حالةالمقابلة', 'الحالة'],
        'interview' => ['interviewdate', 'interview', 'موعد', 'تاريخالمقابلة'],
        'hrnotes' => ['hrnotes', 'notes', 'note', 'ملاحظات'],
        'origin' => ['source', 'المصدر'],
    ];

    /** Interview status text in the sheet => board stage. */
    private const STATUS_STAGES = [
        'scheduled' => 'interview', 'interviewed' => 'interview',
        'rejected' => 'rejected', 'noshow' => 'rejected', 'notscheduled' => 'applied',
        'مجدولة' => 'interview', 'تمت' => 'interview', 'مرفوض' => 'rejected', 'لميحضر' => 'rejected',
    ];

    /** Names that are a job board or a mail sender, not a person (junk rows). */
    private const JUNK_NAMES = ['linkedin', 'indeed', 'wuzzuf', 'facebook', 'whatsapp', 'gmail', 'referral'];

    /**
     * @param array<int, array<int, string>> $rows spreadsheet rows, keyed by their row number in the sheet
     * @param int $startRow first sheet row to read as data; 2 is the row under the header row
     * @return array{added:int,updated:int,unchanged:int,duplicates:int,skipped:int}
     */
    public function ingest(array $rows, int $companyId, string $source, int $startRow = 2): array
    {
        $startRow = max(2, $startRow);
        $rows = array_filter($rows, fn ($r) => is_array($r) && trim(implode('', array_map('strval', $r))) !== '');
        if (count($rows) < 2) {
            throw new RuntimeException(__('الملف فارغ أو فيه صف العناوين فقط.'));
        }
        if (count($rows) - 1 > self::MAX_ROWS) {
            throw new RuntimeException(__('الملف أكبر من الحد المسموح (:max صف).', ['max' => self::MAX_ROWS]));
        }

        $headerRow = null;
        $header = [];
        foreach ($rows as $rowNo => $row) {
            $headerRow = $rowNo;
            $header = $row;
            break;
        }
        $map = $this->mapHeaders($header);
        if (! isset($map['name'])) {
            throw new RuntimeException(__('ماقدرتش ألاقي عمود الاسم. اكتب في الصف الأول عناوين الأعمدة، وعمود اسمه «الاسم».'));
        }

        $dataRows = array_filter($rows, fn ($rowNo) => $rowNo > $headerRow && $rowNo >= $startRow, ARRAY_FILTER_USE_KEY);
        if ($dataRows === []) {
            throw new RuntimeException(__('مفيش صفوف بيانات من الصف :n. غيّر رقم البداية أو شيله.', ['n' => $startRow]));
        }

        $jobs = RecruitmentJob::query()->where('company_id', $companyId)->get()
            ->mapWithKeys(fn ($j) => [$this->titleKey($j->title) => $j->id]);

        $existing = RecruitmentCandidate::query()->where('company_id', $companyId)->get([
            'id', 'full_name', 'position_title', 'phone', 'phone_key', 'email', 'stage', 'recruitment_job_id',
            'cv_path', 'cv_name', 'notes', 'employee_id',
        ]);
        $phones = [];
        $emails = [];
        foreach ($existing as $candidate) {
            if ($candidate->phone_key) {
                $phones[$candidate->phone_key] = $candidate;
            }
            if ($candidate->email) {
                $emails[mb_strtolower($candidate->email)] = $candidate;
            }
        }

        $added = $updated = $unchanged = $duplicates = $skipped = 0;
        $seenPhones = [];
        $seenEmails = [];

        foreach ($dataRows as $row) {
            $cell = fn (string $k): string => isset($map[$k]) ? trim((string) ($row[$map[$k]] ?? '')) : '';
            $name = trim((string) ($row[$map['name']] ?? ''));
            $phone = $cell('phone');
            $email = $cell('email');
            $jobText = $cell('job');
            $position = $jobText !== '' ? mb_substr($jobText, 0, 150) : null;
            if ($name === '' || in_array(mb_strtolower($name), self::JUNK_NAMES, true)) {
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

            // The same person twice inside one file: the first row already carried it.
            if (($phoneKey !== null && isset($seenPhones[$phoneKey])) || ($emailKey !== null && isset($seenEmails[$emailKey]))) {
                $duplicates++;
                continue;
            }

            $cvUrl = $this->cvUrl($cell('cv'));
            $statusKey = mb_strtolower(preg_replace('/[\s_\-]+/u', '', $cell('status')));
            $stage = self::STATUS_STAGES[$statusKey] ?? 'applied';
            $noteParts = [];
            if ($cell('origin') !== '') {
                $noteParts[] = __('المصدر:') . ' ' . $cell('origin');
            }
            if ($cell('interview') !== '') {
                $noteParts[] = __('موعد المقابلة:') . ' ' . $cell('interview');
            }
            if ($cell('hrnotes') !== '') {
                $noteParts[] = $cell('hrnotes');
            }
            $jobId = $jobText !== '' ? ($jobs[$this->titleKey($jobText)] ?? null) : null;
            $notes = $this->joinNotes($noteParts);

            $candidate = ($phoneKey !== null && isset($phones[$phoneKey]))
                ? $phones[$phoneKey]
                : (($emailKey !== null && isset($emails[$emailKey])) ? $emails[$emailKey] : null);

            if ($candidate === null) {
                $candidate = RecruitmentCandidate::create([
                    'company_id' => $companyId,
                    'recruitment_job_id' => $jobId,
                    'full_name' => mb_substr($name, 0, 190),
                    'position_title' => $position,
                    'phone' => $phone !== '' ? mb_substr($phone, 0, 50) : null,
                    'phone_key' => $phoneKey,
                    'email' => $email !== '' ? mb_substr($email, 0, 190) : null,
                    'stage' => $stage,
                    'source' => $source,
                    'cv_path' => $cvUrl,
                    'cv_name' => $cvUrl !== null ? mb_substr($name . ' - CV', 0, 255) : null,
                    'notes' => $notes,
                ]);
                $added++;
            } else {
                $changes = $this->changesFor($candidate, [
                    'name' => $name,
                    'position' => $position,
                    'job_id' => $jobId,
                    'phone' => $phone !== '' ? $phone : null,
                    'phone_key' => $phoneKey,
                    'email' => $email !== '' ? $email : null,
                    'stage' => $stage,
                    'cv_url' => $cvUrl,
                    'notes' => $notes,
                ]);
                if ($changes !== []) {
                    $candidate->update($changes);
                    $updated++;
                } else {
                    $unchanged++;
                }
            }

            if ($candidate->phone_key) {
                $phones[$candidate->phone_key] = $candidate;
            }
            if ($candidate->email) {
                $emails[mb_strtolower($candidate->email)] = $candidate;
            }
            if ($phoneKey !== null) {
                $seenPhones[$phoneKey] = true;
            }
            if ($emailKey !== null) {
                $seenEmails[$emailKey] = true;
            }
        }

        return ['added' => $added, 'updated' => $updated, 'unchanged' => $unchanged, 'duplicates' => $duplicates, 'skipped' => $skipped];
    }

    /**
     * What a matching row changes on an existing candidate. Empty when the row
     * says nothing new. A field is only written when the sheet actually has a
     * value for it, so a sync never blanks data that is already on the card.
     *
     * @param array{name:string,position:?string,job_id:?int,phone:?string,phone_key:?string,email:?string,stage:string,cv_url:?string,notes:?string} $in
     * @return array<string, mixed>
     */
    private function changesFor(RecruitmentCandidate $candidate, array $in): array
    {
        $changes = [];

        $name = mb_substr($in['name'], 0, 190);
        if ($name !== '' && $name !== (string) $candidate->full_name) {
            $changes['full_name'] = $name;
        }
        // The position text follows the sheet: a corrected or changed position updates the card.
        if ($in['position'] !== null && $in['position'] !== (string) $candidate->position_title) {
            $changes['position_title'] = $in['position'];
        }
        if ($in['job_id'] !== null && (int) $in['job_id'] !== (int) $candidate->recruitment_job_id) {
            $changes['recruitment_job_id'] = $in['job_id'];
        }
        // A missing phone or email is filled from the sheet; one already on the card is kept.
        if ($in['phone'] !== null && (string) $candidate->phone === '') {
            $changes['phone'] = mb_substr($in['phone'], 0, 50);
            $changes['phone_key'] = $in['phone_key'];
        }
        if ($in['email'] !== null && (string) $candidate->email === '') {
            $changes['email'] = mb_substr($in['email'], 0, 190);
        }
        $stage = $this->stageAfter($candidate, $in['stage']);
        if ($stage !== null) {
            $changes['stage'] = $stage;
        }
        if ($in['cv_url'] !== null && $in['cv_url'] !== (string) $candidate->cv_path) {
            $changes['cv_path'] = $in['cv_url'];
            $changes['cv_name'] = mb_substr($in['name'] . ' - CV', 0, 255);
        }
        if ($in['notes'] !== null && $in['notes'] !== (string) $candidate->notes && $this->ownNotes((string) $candidate->notes)) {
            $changes['notes'] = $in['notes'];
        }

        return $changes;
    }

    /**
     * The stage the sheet may set, or null to leave the card where the user put it.
     * The sheet moves a card forward only: to interview from applied/screening, or
     * to rejected while the candidate is still in process. It never pulls a card
     * back, never reopens a rejected one, and never touches offer or hired.
     */
    private function stageAfter(RecruitmentCandidate $candidate, string $incoming): ?string
    {
        if ($candidate->employee_id || in_array($candidate->stage, ['offer', 'hired', 'rejected'], true) || $incoming === $candidate->stage) {
            return null;
        }
        if ($incoming === 'rejected') {
            return 'rejected';
        }
        if ($incoming === 'interview' && in_array($candidate->stage, ['applied', 'screening'], true)) {
            return 'interview';
        }
        return null;
    }

    /**
     * True when the stored notes are notes this importer wrote (or nothing), so
     * refreshing them cannot wipe something the user typed on the card.
     */
    private function ownNotes(string $notes): bool
    {
        $notes = trim($notes);
        return $notes === ''
            || str_starts_with($notes, __('المصدر:'))
            || str_starts_with($notes, __('الوظيفة المذكورة في الملف:'));
    }

    private function joinNotes(array $parts): ?string
    {
        $all = array_values(array_filter($parts, fn ($v) => $v !== ''));
        return $all ? mb_substr(implode(' | ', $all), 0, 1000) : null;
    }

    /** A job title compared without case or extra spaces, so the sheet still finds its job. */
    private function titleKey(string $title): string
    {
        return mb_strtolower(trim(preg_replace('/\s+/u', ' ', $title)));
    }

    /** A CV link is kept only when it is a real https link (never javascript: or a bare label). */
    private function cvUrl(string $value): ?string
    {
        if ($value === '' || ! preg_match('#^https://[^\s]+$#i', $value) || strlen($value) > 500) {
            return null;
        }
        return filter_var($value, FILTER_VALIDATE_URL) ? $value : null;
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
