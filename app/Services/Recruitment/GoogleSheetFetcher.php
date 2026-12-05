<?php

namespace App\Services\Recruitment;

use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Reads a Google Sheet that the company published as CSV (or shared with
 * "anyone with the link") through its public URL. Nothing is written to the
 * sheet and no Google account is connected. Only Google Sheets hosts are
 * allowed, so the form cannot be used to make the server call other sites.
 */
class GoogleSheetFetcher
{
    private const MAX_BYTES = 2_000_000;

    /** Turns a pasted sheet link into a CSV download link, or throws. */
    public function csvUrl(string $url): string
    {
        $url = trim($url);
        $parts = parse_url($url);
        $host = strtolower((string) ($parts['host'] ?? ''));
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $allowedHosts = (array) config('recruitment.sheet_hosts', ['docs.google.com']);
        $insecureOk = (bool) config('recruitment.sheet_allow_http', false);
        if (! in_array($host, $allowedHosts, true) || ! ($scheme === 'https' || ($insecureOk && $scheme === 'http'))) {
            throw new RuntimeException(__('الرابط لازم يكون رابط Google Sheet (docs.google.com).'));
        }
        $path = (string) ($parts['path'] ?? '');
        parse_str((string) ($parts['query'] ?? ''), $query);
        parse_str((string) ($parts['fragment'] ?? ''), $fragment);

        // Published link: /spreadsheets/d/e/<key>/pub or /pubhtml
        if (preg_match('#^/spreadsheets/d/e/([A-Za-z0-9_\-]+)/pub(html)?$#', $path, $m)) {
            $out = "{$scheme}://{$host}/spreadsheets/d/e/{$m[1]}/pub?output=csv";
            if (! empty($query['gid'])) {
                $out .= '&gid=' . preg_replace('/\D+/', '', (string) $query['gid']);
            }
            return $out;
        }
        // Normal link: /spreadsheets/d/<id>/edit?gid=0
        if (preg_match('#^/spreadsheets/d/([A-Za-z0-9_\-]+)(/.*)?$#', $path, $m) && $m[1] !== 'e') {
            $gid = preg_replace('/\D+/', '', (string) ($query['gid'] ?? $fragment['gid'] ?? '0'));
            return "{$scheme}://{$host}/spreadsheets/d/{$m[1]}/export?format=csv&gid=" . ($gid === '' ? '0' : $gid);
        }
        // Local test hosts serve a plain CSV path.
        if ($insecureOk && str_ends_with($path, '.csv')) {
            return $url;
        }
        throw new RuntimeException(__('مش قادر أفهم رابط الشيت. انسخه من شريط العنوان أو من «نشر على الويب».'));
    }

    /** @return array<int, array<int, string>> */
    public function fetchRows(string $csvUrl): array
    {
        try {
            $response = Http::timeout(20)->withOptions(['allow_redirects' => ['max' => 4]])
                ->withHeaders(['Accept' => 'text/csv,text/plain,*/*'])->get($csvUrl);
        } catch (\Throwable) {
            throw new RuntimeException(__('تعذر الاتصال بـ Google Sheets. حاول مرة أخرى بعد شوية.'));
        }
        if (! $response->successful()) {
            throw new RuntimeException(__('Google رفض فتح الشيت. تأكد إنه منشور على الويب بصيغة CSV أو مشارك لأي شخص معه الرابط.'));
        }
        $body = $response->body();
        if (strlen($body) > self::MAX_BYTES) {
            throw new RuntimeException(__('الشيت أكبر من الحد المسموح.'));
        }
        if (stripos(ltrim($body), '<') === 0) {
            throw new RuntimeException(__('الرابط بيفتح صفحة مش CSV. انشر الشيت على الويب بصيغة CSV أو فعّل المشاركة بالرابط.'));
        }

        $tmp = tempnam(sys_get_temp_dir(), 'sheet') ?: throw new RuntimeException(__('تعذر قراءة الشيت.'));
        $csv = $tmp . '.csv';
        rename($tmp, $csv);
        try {
            file_put_contents($csv, $body);
            return (new \App\Services\Imports\SpreadsheetReader(CandidateIngest::MAX_ROWS + 5))->read($csv, 'csv');
        } finally {
            @unlink($csv);
        }
    }
}
