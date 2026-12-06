<?php

namespace Tests\Unit\Imports;

use App\Services\Imports\DeviceAttlogReader;
use PHPUnit\Framework\TestCase;
use RuntimeException;

class DeviceAttlogReaderTest extends TestCase
{
    private function attlog(string $contents): string
    {
        $path = tempnam(sys_get_temp_dir(), 'attlog') . '.dat';
        file_put_contents($path, $contents);
        return $path;
    }

    public function test_it_reads_a_tab_separated_device_export(): void
    {
        $path = $this->attlog("32\t2026-10-01 09:37:39\t0\t1\t0\t0\n32\t2026-10-01 17:33:08\t1\t1\t0\t0\n");
        $reader = new DeviceAttlogReader();

        $this->assertTrue($reader->looksLikeAttlog($path));

        $parsed = $reader->parse($path);
        $this->assertSame(2, $parsed['punches']);
        $this->assertSame(1, $parsed['pins']);
        $this->assertSame(0, $parsed['skipped']);
        $this->assertSame('2026-10-01 09:37:39', $parsed['first_at']);
        $this->assertSame('2026-10-01 17:33:08', $parsed['last_at']);
        $this->assertSame(['كود الموظف', 'التاريخ والوقت', 'نوع البصمة'], $parsed['rows'][1]);
        $this->assertSame(['32', '2026-10-01 09:37:39', '0'], $parsed['rows'][2]);
        $this->assertSame(['32', '2026-10-01 17:33:08', '1'], $parsed['rows'][3]);
    }

    public function test_it_tolerates_crlf_bom_header_blank_lines_and_extra_fields(): void
    {
        $contents = "\xEF\xBB\xBF" . "PIN\tDateTime\tStatus\tVerify\tWorkcode\tReserved\r\n"
            . "\r\n"
            . "274\t2026-10-02 09:00:01\t0\t1\t0\t0\t\t\r\n"
            . "274\t2026-10-02 17:01:02\t1\t1\t0\t0\r\n";
        $reader = new DeviceAttlogReader();

        $this->assertTrue($reader->looksLikeAttlog($this->attlog($contents)));

        $parsed = $reader->parse($this->attlog($contents));
        $this->assertSame(2, $parsed['punches']);
        $this->assertSame(1, $parsed['pins']);
        $this->assertSame(0, $parsed['skipped'], 'A header line is expected and must not count as a bad line.');
    }

    public function test_it_counts_lines_that_are_not_punches(): void
    {
        $path = $this->attlog("32\t2026-10-01 09:37:39\t0\t1\t0\t0\nnot a punch line\n32\t2026-13-45 09:37:39\t0\t1\t0\t0\n");

        $parsed = (new DeviceAttlogReader())->parse($path);
        $this->assertSame(1, $parsed['punches']);
        $this->assertSame(2, $parsed['skipped']);
    }

    public function test_a_binary_file_is_never_treated_as_an_attlog(): void
    {
        $path = $this->attlog("\x00\x01\x02ZK\x00binary\x00payload");
        $reader = new DeviceAttlogReader();

        $this->assertFalse($reader->looksLikeAttlog($path));

        $this->expectException(RuntimeException::class);
        $reader->parse($path);
    }

    public function test_a_text_file_without_punches_is_rejected(): void
    {
        $path = $this->attlog("اسم,كود\nأحمد,32\n");

        $this->expectException(RuntimeException::class);
        (new DeviceAttlogReader())->parse($path);
    }

    public function test_the_csv_it_hands_to_the_pipeline_keeps_every_punch(): void
    {
        $parsed = (new DeviceAttlogReader())->parse($this->attlog("32\t2026-10-01 09:37:39\t0\t1\t0\t0\n"));

        $lines = array_values(array_filter(explode("\n", (new DeviceAttlogReader())->toCsv($parsed['rows']))));
        $this->assertCount(2, $lines);
        $this->assertSame('"كود الموظف","التاريخ والوقت","نوع البصمة"', $lines[0]);
        $this->assertSame('32,"2026-10-01 09:37:39",0', $lines[1]);
    }

    public function test_punch_states_follow_the_existing_device_convention(): void
    {
        $this->assertFalse(DeviceAttlogReader::isOutbound(0));
        $this->assertTrue(DeviceAttlogReader::isOutbound(1));
        $this->assertTrue(DeviceAttlogReader::isOutbound(2));
        $this->assertFalse(DeviceAttlogReader::isOutbound(3));
        $this->assertFalse(DeviceAttlogReader::isOutbound(4));
        $this->assertTrue(DeviceAttlogReader::isOutbound(5));
    }
}
