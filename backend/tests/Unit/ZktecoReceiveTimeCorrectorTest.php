<?php

namespace Tests\Unit;

use App\Services\ZKTeco\ZktecoReceiveTimeCorrector;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class ZktecoReceiveTimeCorrectorTest extends TestCase
{
    private ZktecoReceiveTimeCorrector $corrector;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.timezone' => 'Asia/Dhaka']);
        $this->corrector = new ZktecoReceiveTimeCorrector;
    }

    public function test_shifts_one_day_when_punch_is_ahead_of_receive(): void
    {
        $result = $this->corrector->correctEventTime(
            '2026-08-05 09:00:00',
            Carbon::parse('2026-08-04 18:30:00', 'Asia/Dhaka'),
        );

        $this->assertTrue($result['corrected']);
        $this->assertSame(1, $result['delta_days']);
        $this->assertSame('2026-08-04 09:00:00', $result['event_time']);
    }

    public function test_shifts_two_days_for_dump_pattern(): void
    {
        $result = $this->corrector->correctEventTime(
            '2026-08-04 08:55:37',
            Carbon::parse('2026-08-02 14:00:00', 'Asia/Dhaka'),
        );

        $this->assertTrue($result['corrected']);
        $this->assertSame(2, $result['delta_days']);
        $this->assertSame('2026-08-02 08:55:37', $result['event_time']);
    }

    public function test_does_not_shift_when_punch_day_equals_receive_day(): void
    {
        $result = $this->corrector->correctEventTime(
            '2026-08-04 09:00:00',
            Carbon::parse('2026-08-04 23:59:00', 'Asia/Dhaka'),
        );

        $this->assertFalse($result['corrected']);
        $this->assertSame(0, $result['delta_days']);
        $this->assertSame('2026-08-04 09:00:00', $result['event_time']);
    }

    public function test_does_not_shift_late_upload_when_punch_is_before_receive(): void
    {
        $result = $this->corrector->correctEventTime(
            '2026-08-03 09:00:00',
            Carbon::parse('2026-08-04 08:00:00', 'Asia/Dhaka'),
        );

        $this->assertFalse($result['corrected']);
        $this->assertSame(0, $result['delta_days']);
        $this->assertSame('2026-08-03 09:00:00', $result['event_time']);
    }

    public function test_does_not_shift_when_recorded_at_is_null(): void
    {
        $result = $this->corrector->correctEventTime('2026-08-05 09:00:00', null);

        $this->assertFalse($result['corrected']);
        $this->assertSame(0, $result['delta_days']);
        $this->assertSame('2026-08-05 09:00:00', $result['event_time']);
    }

    public function test_day_ahead_punch_keeps_clock_when_received_overnight(): void
    {
        $result = $this->corrector->correctEventTime(
            '2026-08-11 09:00:00',
            Carbon::parse('2026-08-10 00:13:00', 'Asia/Dhaka'),
        );

        $this->assertTrue($result['corrected']);
        $this->assertSame(1, $result['delta_days']);
        $this->assertFalse($result['future_clock_clamped']);
        $this->assertSame('2026-08-10 09:00:00', $result['event_time']);
    }

    public function test_same_day_future_clock_preserves_device_time(): void
    {
        $result = $this->corrector->correctEventTime(
            '2026-08-10 14:55:00',
            Carbon::parse('2026-08-10 14:00:00', 'Asia/Dhaka'),
        );

        $this->assertFalse($result['corrected']);
        $this->assertSame(0, $result['delta_days']);
        $this->assertFalse($result['future_clock_clamped']);
        $this->assertSame('2026-08-10 14:55:00', $result['event_time']);
    }

    public function test_batch_day_delta_mixed_packet_returns_zero(): void
    {
        $delta = $this->corrector->batchDayDelta(
            [
                '2026-08-09 09:00:00',
                '2026-08-10 09:00:00',
                '2026-08-11 09:00:00',
            ],
            Carbon::parse('2026-08-10 00:13:00', 'Asia/Dhaka'),
        );

        $this->assertSame(0, $delta);
    }

    public function test_batch_day_delta_all_ahead_uses_latest_device_day(): void
    {
        $delta = $this->corrector->batchDayDelta(
            [
                '2026-08-09 09:00:00',
                '2026-08-10 09:00:00',
                '2026-08-11 09:00:00',
            ],
            Carbon::parse('2026-08-08 18:00:00', 'Asia/Dhaka'),
        );

        $this->assertSame(3, $delta);

        $shifted = $this->corrector->correctEventTime(
            '2026-08-09 09:00:00',
            Carbon::parse('2026-08-08 18:00:00', 'Asia/Dhaka'),
            null,
            $delta,
        );

        $this->assertTrue($shifted['corrected']);
        $this->assertSame('2026-08-06 09:00:00', $shifted['event_time']);
    }
}
