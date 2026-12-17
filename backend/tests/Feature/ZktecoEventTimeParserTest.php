<?php

namespace Tests\Feature;

use App\Services\ZKTeco\ZktecoEventTimeParser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class ZktecoEventTimeParserTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.timezone' => 'Asia/Dhaka']);
    }

    public function test_time_second_only_line_decodes_to_expected_datetime(): void
    {
        $parser = app(ZktecoEventTimeParser::class);
        $fields = $parser->parseDeviceEventFields("transaction pin=42\tverified=15\teventtype=0\tinoutstate=0\tdoorid=1\ttime_second=7200");

        $this->assertSame('1999-07-07 02:00:00', $fields['time']);
    }

    public function test_late_evening_device_time_stays_on_same_calendar_day_in_asia_dhaka(): void
    {
        $parser = app(ZktecoEventTimeParser::class);
        $normalized = $parser->normalizeEventTime('2026-06-16 23:30:00');

        $this->assertSame('2026-06-16 23:30:00', $normalized);
        $this->assertSame(
            '2026-06-16',
            Carbon::parse($normalized, 'Asia/Dhaka')->toDateString()
        );
    }

    public function test_blank_time_with_time_second_decodes(): void
    {
        $parser = app(ZktecoEventTimeParser::class);
        $fields = $parser->parseDeviceEventFields("pin=42\ttime=\ttime_second=7200\tevent=0\tverifytype=15");

        $this->assertSame('1999-07-07 02:00:00', $fields['time']);
    }

    public function test_normalize_event_time_strict_returns_null_when_missing(): void
    {
        $parser = app(ZktecoEventTimeParser::class);

        $this->assertNull($parser->normalizeEventTimeStrict(null));
        $this->assertNull($parser->normalizeEventTimeStrict(''));
        $this->assertNull($parser->normalizeEventTimeStrict('   '));
        $this->assertSame('2026-08-03 08:30:00', $parser->normalizeEventTimeStrict('2026-08-03 08:30:00'));
    }

    public function test_app_timezone_defaults_to_asia_dhaka_via_config(): void
    {
        $this->assertSame('Asia/Dhaka', config('app.timezone'));
    }
}
