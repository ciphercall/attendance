<?php

namespace Tests\Feature;

use App\Models\AttendanceDevice;
use App\Models\HikvisionDevice;
use App\Models\HikvisionDeviceUser;
use App\Services\Hikvision\HikvisionPersonIngestionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The face harvest used to reject every match because it treated a URL as if it
 * were image bytes and required 200+ bytes. These cases pin the three reply
 * shapes the field actually produces, so whichever firmware answers, the
 * behaviour is known rather than silent.
 */
class HikvisionFaceHarvestTest extends TestCase
{
    use RefreshDatabase;

    private const DEVICE_ID = 'GR9698583';

    private function device(): HikvisionDevice
    {
        $attendance = AttendanceDevice::query()->create([
            'device_type' => 'hikvision',
            'device_identifier' => self::DEVICE_ID,
            'device_sn' => self::DEVICE_ID,
            'device_name' => 'Hikvision DS-K1T343',
            'status' => 'approved',
            'sector_id' => 1,
        ]);

        return HikvisionDevice::query()->create([
            'device_id' => self::DEVICE_ID,
            'attendance_device_id' => $attendance->id,
            'status' => 'registered',
        ]);
    }

    /** A realistic inline JPEG payload: well over the old 200-byte floor. */
    private function jpeg(): string
    {
        return base64_encode(str_repeat("\xFF\xD8\xFF\xE0".'jpegbody', 60));
    }

    public function test_an_inline_face_image_is_stored(): void
    {
        $device = $this->device();

        $result = app(HikvisionPersonIngestionService::class)->ingestFaceSearchWithReasons($device, [
            'numOfMatches' => 1,
            'MatchList' => [
                ['FPID' => '100', 'faceData' => $this->jpeg()],
            ],
        ]);

        $this->assertSame(1, $result['captured']);
        $this->assertSame([], $result['reasons']);

        $user = HikvisionDeviceUser::query()
            ->where('device_id', self::DEVICE_ID)
            ->where('employee_no', '100')
            ->firstOrFail();

        $this->assertNotEmpty($user->face_template);
    }

    public function test_a_url_only_reply_is_reported_not_silently_dropped(): void
    {
        $device = $this->device();

        $result = app(HikvisionPersonIngestionService::class)->ingestFaceSearchWithReasons($device, [
            'numOfMatches' => 1,
            'MatchList' => [
                ['FPID' => '100', 'faceURL' => '/LOCALS/pic/100.jpg'],
            ],
        ]);

        // This is the case that was invisible before: the firmware hands back a
        // link, so the picture has to be fetched. It must say so.
        $this->assertSame(0, $result['captured']);
        $this->assertContains('face-url-only', $result['reasons']);

        $this->assertNull(
            HikvisionDeviceUser::query()
                ->where('device_id', self::DEVICE_ID)
                ->where('employee_no', '100')
                ->value('face_template')
        );
    }

    public function test_an_empty_match_list_is_reported(): void
    {
        $device = $this->device();

        $result = app(HikvisionPersonIngestionService::class)->ingestFaceSearchWithReasons($device, [
            'numOfMatches' => 0,
            'MatchList' => [],
        ]);

        $this->assertSame(0, $result['captured']);
        $this->assertContains('no-match-list', $result['reasons']);
    }

    public function test_the_wrapped_fds_result_shape_is_accepted(): void
    {
        $device = $this->device();

        $result = app(HikvisionPersonIngestionService::class)->ingestFaceSearchWithReasons($device, [
            'FDSearchResult' => [
                'MatchList' => [
                    ['FPID' => '100', 'faceData' => $this->jpeg()],
                ],
            ],
        ]);

        $this->assertSame(1, $result['captured']);
    }

    public function test_a_single_unwrapped_match_is_accepted(): void
    {
        $device = $this->device();

        $result = app(HikvisionPersonIngestionService::class)->ingestFaceSearchWithReasons($device, [
            'FPID' => '100',
            'faceData' => $this->jpeg(),
        ]);

        $this->assertSame(1, $result['captured']);
    }
}
