<?php

namespace Tests\Unit;

use App\Support\Format;
use Carbon\Carbon;
use PHPUnit\Framework\TestCase;

class FormatTest extends TestCase
{
    private function ago(int $seconds): string
    {
        $now = Carbon::create(2026, 12, 27, 12, 0, 0);

        return Format::ago($now->copy()->subSeconds($seconds), $now);
    }

    public function test_relative_time_uses_whole_hungarian_units(): void
    {
        $this->assertSame('most', $this->ago(5));
        $this->assertSame('most', $this->ago(59));
        $this->assertSame('1 perccel ezelőtt', $this->ago(60));
        $this->assertSame('36 perccel ezelőtt', $this->ago(36 * 60 + 10));
        $this->assertSame('1 órával ezelőtt', $this->ago(3600));
        $this->assertSame('2 órával ezelőtt', $this->ago(2 * 3600 + 59 * 60));
        $this->assertSame('1 nappal ezelőtt', $this->ago(86400));
        $this->assertSame('3 nappal ezelőtt', $this->ago(3 * 86400 + 5 * 3600));
        $this->assertSame('2 hónappal ezelőtt', $this->ago(61 * 86400));
        $this->assertSame('1 évvel ezelőtt', $this->ago(400 * 86400));
    }

    public function test_relative_time_never_returns_a_fraction(): void
    {
        $now = Carbon::create(2026, 12, 27, 12, 0, 0);

        $this->assertSame('—', Format::ago(null, $now));
        $this->assertSame('most', Format::ago($now->copy()->addHour(), $now));
        $this->assertSame('2 órával ezelőtt', Format::ago($now->copy()->subHours(2), $now));
        $this->assertMatchesRegularExpression('/^\d+ (perccel|órával) ezelőtt$/u', $this->ago(1300));
        $this->assertStringNotContainsString('.', $this->ago(1300));
    }
}
