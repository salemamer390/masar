<?php

namespace App\Services\Imports;

use RuntimeException;

/**
 * Reads a ZKTeco ATTLOG text export: the ".dat" file a fingerprint device (or
 * its desktop software) writes. One punch per line, tab separated:
 *
 *   PIN <TAB> YYYY-MM-DD HH:MM:SS <TAB> status <TAB> verify <TAB> workcode <TAB> reserved
 *
 * The punch state uses the convention the ADMS push endpoint and the TCP
 * driver already use: 1, 2 and 5 are outbound punches, everything else is
 * inbound (see RawAttendanceType).
 *
 * Tolerated: CRLF, a UTF-8 BOM, blank lines, a stray header line, extra
 * trailing fields, and space- or comma-separated variants of the same fields.
 * A file that is not this text format (a real binary .dat, or another export)
 * is rejected with a plain Arabic message instead of being imported as
 * garbage.
 *
 * The reader returns a sheet in the shape SpreadsheetReader uses
 * ([rowNumber => [columnIndex => string]]), so the ATTLOG goes through the
 * same preview / mapping / commit pipeline as an Excel file.
 */
class DeviceAttlogReader
{
    /** Sheet name shown in the preview for a device export. */
    public const SHEET_NAME = 'ملف جهاز البصمة';

    /** Header of the third column: the raw device punch state. */
    public const STATUS_HEADER = 'نوع البصمة';

    public const COLUMN_PIN = 0;
    public const COLUMN_AT = 1;
    public const COLUMN_STATUS = 2;

    /** Punch states that mean "leaving", matching ZkTecoTcpDeviceDriver::mapPunchType(). */
    public const OUTBOUND_STATES = [1, 2, 5];

    /**
     * Row cap for the CSV the preview re-reads. Not a business limit: the real
     * ceiling is the 20 MB upload (about 600,000 ATTLOG lines). This only keeps
     * SpreadsheetReader from reading an endless file.
     */
    public const MAX_PUNCHES = 2000000;

    /** Rows kept in memory for sheet detection and the mapping sample. */
    public const SAMPLE_ROWS = 10;

    /** Bytes inspected when deciding whether a file is an ATTLOG at all. */
    private const SAMPLE_BYTES = 262144;

    private const TAB_PATTERN = '/^\s*(?:PIN=)?([^\t]{1,64})\t\s*(\d{4})-(\d{2})-(\d{2}) (\d{2}):(\d{2}):(\d{2})\s*\t\s*(\d{1,3})(?:\t.*)?$/u';

    private const SPACED_PATTERN = '/^\s*(?:PIN=)?([^\s,\t]{1,64})[,\s]+(\d{4})-(\d{2})-(\d{2})[ T](\d{2}):(\d{2}):(\d{2})[,\s]+(\d{1,3})(?:[,\s].*)?$/u';

    /**
     * Cheap content check: is this a text ATTLOG export? Extension is ignored.
     */
    public function looksLikeAttlog(string $path): bool
    {
        $head = (string) @file_get_contents($path, false, null, 0, self::SAMPLE_BYTES);
        if ($head === '') {
            return false;
        }
        if ($this->looksBinary($head)) {
            return false;
        }

        $checked = 0;
        $valid = 0;
        foreach (preg_split('/\r\n|\r|\n/', $head) ?: [] as $line) {
            if (trim($line) === '') {
                continue;
            }
            if (++$checked > 20) {
                break;
            }
            if ($this->matchLine($line) !== null) {
                $valid++;
            }
        }

        // The sample may end mid-line, so "most inspected lines parse" is enough.
        return $valid >= 1 && $valid * 2 >= $checked;
    }

    /**
     * Read the file line by line and hand every punch to $sink as
     * (rowNumber, [pin, at, status]). Nothing else is kept, so a year of
     * punches streams through in flat memory instead of sitting in an array.
     *
     * @param callable(int, array<int, string>): void $sink
     * @return array{punches: int, pins: int, skipped: int, first_at: ?string, last_at: ?string}
     */
    public function stream(string $path, callable $sink): array
    {
        [$handle, $temporary] = $this->openText($path);
        $guard = $this->lineGuard($path);
        $punches = 0;
        $skipped = 0;
        $pins = [];
        $firstAt = null;
        $lastAt = null;
        $rowNumber = 1;
        $firstLine = true;

        while (($line = fgets($handle)) !== false) {
            if ($firstLine) {
                $line = $this->stripBom($line);
                $firstLine = false;
            }
            $line = rtrim($line, "\r\n");
            if (trim($line) === '') {
                continue;
            }

            $record = $this->matchLine($this->toUtf8($line));
            if ($record === null) {
                // A header line ("PIN  DateTime  Status ...") is expected; anything else is counted.
                if (!$this->looksLikeHeader($line)) {
                    $skipped++;
                }
                continue;
            }

            if (++$punches > $guard) {
                fclose($handle);
                if ($temporary !== null) @unlink($temporary);
                throw new RuntimeException('الملف أطول من أي تصدير بصمات عادي لحجمه (' . number_format($guard) . ' سطر). تأكد أنه ملف بصمات واحد وليس ملفًا مدموجًا أو غير ملف الجهاز.');
            }

            $rowNumber++;
            $sink($rowNumber, [(string) $record['pin'], $record['at'], (string) $record['status']]);
            $pins[$record['pin']] = true;
            $firstAt ??= $record['at'];
            $lastAt = $record['at'];
        }

        fclose($handle);
        if ($temporary !== null) @unlink($temporary);

        if ($punches === 0) {
            throw new RuntimeException('لم يُعثر في الملف على أي بصمة بالصيغة المتوقعة من جهاز البصمة (كود، تاريخ ووقت، نوع البصمة). تأكد أن الملف هو ملف تصدير البصمات وليس ملفًا آخر.');
        }

        return [
            'punches' => $punches,
            'pins' => count($pins),
            'skipped' => $skipped,
            'first_at' => $firstAt,
            'last_at' => $lastAt,
        ];
    }

    /**
     * Parse the whole file into rows. $limit keeps only the first rows in
     * memory (the mapping step only needs a sample) while the counts still
     * cover the whole file.
     *
     * @return array{rows: array<int, array<int, string>>, punches: int, pins: int, skipped: int, first_at: ?string, last_at: ?string}
     */
    public function parse(string $path, ?int $limit = null): array
    {
        // Row 1 is the header, exactly like SpreadsheetReader's sheet shape.
        $rows = [1 => [self::COLUMN_PIN => 'كود الموظف', self::COLUMN_AT => 'التاريخ والوقت', self::COLUMN_STATUS => self::STATUS_HEADER]];
        $lastRow = $limit === null ? PHP_INT_MAX : $limit + 1;

        $stats = $this->stream($path, function (int $rowNumber, array $cells) use (&$rows, $lastRow): void {
            if ($rowNumber <= $lastRow) {
                $rows[$rowNumber] = $cells;
            }
        });

        return ['rows' => $rows] + $stats;
    }

    /**
     * Stream the file straight into the CSV the preview re-reads, keeping only
     * a small sample of rows in memory.
     *
     * @return array{punches: int, pins: int, skipped: int, first_at: ?string, last_at: ?string, rows: array<int, array<int, string>>}
     */
    public function parseToCsv(string $path, string $csvPath, int $sampleRows = self::SAMPLE_ROWS): array
    {
        $handle = fopen($csvPath, 'wb');
        if ($handle === false) {
            throw new RuntimeException('تعذر تجهيز الملف للمعاينة.');
        }

        $rows = [1 => [self::COLUMN_PIN => 'كود الموظف', self::COLUMN_AT => 'التاريخ والوقت', self::COLUMN_STATUS => self::STATUS_HEADER]];
        fputcsv($handle, $rows[1]);

        $stats = $this->stream($path, function (int $rowNumber, array $cells) use ($handle, &$rows, $sampleRows): void {
            fputcsv($handle, $cells);
            if ($rowNumber <= $sampleRows + 1) {
                $rows[$rowNumber] = $cells;
            }
        });

        fclose($handle);

        return $stats + ['rows' => $rows];
    }

    /**
     * The parsed rows as CSV, which is what the preview re-reads on the next
     * request (the token stores one file per import).
     *
     * @param array<int, array<int, string>> $rows
     */
    public function toCsv(array $rows): string
    {
        $stream = fopen('php://temp', 'r+');
        if ($stream === false) {
            throw new RuntimeException('تعذر تجهيز الملف للمعاينة.');
        }
        ksort($rows);
        foreach ($rows as $row) {
            fputcsv($stream, [0 => $row[0] ?? '', 1 => $row[1] ?? '', 2 => $row[2] ?? '']);
        }
        rewind($stream);
        $csv = (string) stream_get_contents($stream);
        fclose($stream);
        return $csv;
    }

    /**
     * Open the export for line-by-line reading. UTF-16 files are converted once
     * into a temporary stream, because they cannot be read line by line.
     *
     * @return array{0: resource, 1: ?string}
     */
    private function openText(string $path)
    {
        $handle = @fopen($path, 'rb');
        if ($handle === false) {
            throw new RuntimeException('تعذر قراءة الملف.');
        }

        $head = (string) fread($handle, 2);
        $utf16 = $head === "\xFF\xFE" || $head === "\xFE\xFF";
        if (!$utf16) {
            rewind($handle);
            return [$handle, null];
        }

        fclose($handle);
        $content = @file_get_contents($path);
        if ($content === false) {
            throw new RuntimeException('تعذر قراءة الملف.');
        }
        $temporary = fopen('php://temp', 'r+');
        if ($temporary === false) {
            throw new RuntimeException('تعذر قراءة الملف.');
        }
        fwrite($temporary, $this->normaliseEncoding($content));
        rewind($temporary);

        return [$temporary, null];
    }

    /**
     * A punch line is never shorter than about twenty bytes, so a file cannot
     * hold more lines than bytes / 8. The guard comes from the file size (the
     * upload limit is the real ceiling), never from a punch count.
     */
    private function lineGuard(string $path): int
    {
        $bytes = (int) @filesize($path);
        return max(100000, intdiv($bytes, 8));
    }

    private function stripBom(string $line): string
    {
        return str_starts_with($line, "\xEF\xBB\xBF") ? substr($line, 3) : $line;
    }

    /** Convert a single line from a legacy Arabic encoding only when it is not already UTF-8. */
    private function toUtf8(string $line): string
    {
        if (!preg_match('/[\x80-\xFF]/', $line) || mb_check_encoding($line, 'UTF-8')) {
            return $line;
        }
        $converted = function_exists('iconv') ? @iconv('Windows-1256', 'UTF-8//IGNORE', $line) : false;
        return is_string($converted) && $converted !== '' ? $converted : $line;
    }

    /** Whether a device punch state means leaving. */
    public static function isOutbound(int $status): bool
    {
        return in_array($status, self::OUTBOUND_STATES, true);
    }

    /**
     * @return array{pin: string, at: string, status: int}|null
     */
    private function matchLine(string $line): ?array
    {
        $match = [];
        if (!preg_match(self::TAB_PATTERN, $line, $match) && !preg_match(self::SPACED_PATTERN, $line, $match)) {
            return null;
        }

        $pin = trim($match[1]);
        $year = (int) $match[2];
        $month = (int) $match[3];
        $day = (int) $match[4];
        $hour = (int) $match[5];
        $minute = (int) $match[6];
        $second = (int) $match[7];
        $status = (int) $match[8];

        if ($pin === '' || strlen($pin) > 64) {
            return null;
        }
        if (!checkdate($month, $day, $year) || $year < 2020 || $hour > 23 || $minute > 59 || $second > 59) {
            return null;
        }

        return [
            'pin' => $pin,
            'at' => sprintf('%04d-%02d-%02d %02d:%02d:%02d', $year, $month, $day, $hour, $minute, $second),
            'status' => $status,
        ];
    }

    /** A column header line is expected at the top of some exports; it is not an error. */
    private function looksLikeHeader(string $line): bool
    {
        $key = preg_replace('/[^a-z]+/i', '', strtolower($line)) ?? '';
        if (str_contains($key, 'pin') || str_contains($key, 'datetime') || str_contains($key, 'verify')) {
            return true;
        }
        return str_contains($line, 'كود') || str_contains($line, 'التاريخ') || str_contains($line, 'الوقت');
    }

    private function looksBinary(string $head): bool
    {
        if (str_contains($head, "\0")) {
            return true;
        }
        // Control characters other than tab/CR/LF mean this is not a text export.
        return (bool) preg_match('/[\x01-\x08\x0B\x0C\x0E-\x1F]/', $head);
    }

    private function normaliseEncoding(string $content): string
    {
        if (str_starts_with($content, "\xEF\xBB\xBF")) {
            $content = substr($content, 3);
        } elseif (str_starts_with($content, "\xFF\xFE")) {
            $content = mb_convert_encoding(substr($content, 2), 'UTF-8', 'UTF-16LE');
        } elseif (str_starts_with($content, "\xFE\xFF")) {
            $content = mb_convert_encoding(substr($content, 2), 'UTF-8', 'UTF-16BE');
        }
        if (!mb_check_encoding($content, 'UTF-8') && function_exists('iconv')) {
            $converted = @iconv('Windows-1256', 'UTF-8//IGNORE', $content);
            if (is_string($converted) && $converted !== '') {
                $content = $converted;
            }
        }
        return $content;
    }
}
