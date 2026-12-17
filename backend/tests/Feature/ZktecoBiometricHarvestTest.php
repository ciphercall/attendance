<?php

namespace Tests\Feature;

use App\Models\AttendanceDevice;
use App\Models\DeviceUserTemplate;
use App\Models\HikvisionDevice;
use App\Models\HikvisionDeviceCommand;
use App\Models\ZktecoDeviceCommand;
use App\Services\Devices\Adapters\HikvisionUserSyncAdapter;
use App\Services\Devices\BiometricTemplatePropagationService;
use App\Services\Devices\DeviceUserTemplateService;
use App\Services\Hikvision\HikvisionPersonIngestionService;
use App\Services\ZKTeco\DeviceCommandQueue;
use App\Services\ZKTeco\ZktecoDeviceUserImportService;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ZktecoBiometricHarvestTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PermissionSeeder::class);

        config([
            'devices.sync.enabled' => true,
            'devices.sync.max_targets' => 50,
        ]);
    }

    public function test_biometric_query_command_strings(): void
    {
        app(DeviceCommandQueue::class)->queueBiometricQuery('BIO-SN-1');

        $templates = ZktecoDeviceCommand::query()
            ->where('device_sn', 'BIO-SN-1')
            ->pluck('command_template')
            ->all();

        $this->assertNotEmpty($templates);

        $joined = implode("\n", $templates);
        $this->assertStringContainsString('DATA QUERY tablename=biodata', $joined);
        $this->assertStringContainsString('DATA QUERY tablename=biophoto', $joined);
        // Read-only: a harvest must never push or delete.
        $this->assertStringNotContainsString('DATA UPDATE', $joined);
        $this->assertStringNotContainsString('DATA DELETE', $joined);
    }

    public function test_biometric_query_can_be_scoped_to_one_pin(): void
    {
        app(DeviceCommandQueue::class)->queueBiometricQuery('BIO-SN-2', 42);

        $joined = ZktecoDeviceCommand::query()
            ->where('device_sn', 'BIO-SN-2')
            ->pluck('command_template')
            ->implode("\n");

        $this->assertStringContainsString('filter=pin=42', $joined);
    }

    public function test_biodata_rows_store_fingerprint_templates(): void
    {
        $device = $this->zktecoDevice('BIO-SN-3', 'F18');

        $rows = app(ZktecoDeviceUserImportService::class)
            ->parseBiometricTabledata("Pin=42\tFingerID=3\tTemplate=TEMPLATE-A");
        $count = app(ZktecoDeviceUserImportService::class)
            ->ingestBiometricRows('BIO-SN-3', 'biodata', $rows);

        $this->assertSame(1, $count);
        $this->assertDatabaseHas('device_user_templates', [
            'employee_id' => 42,
            'vendor' => 'zkteco',
            'credential_type' => 'fingerprint',
            'finger_id' => 3,
            'source_device_id' => $device->id,
        ]);
    }

    public function test_biodata_rows_using_the_adms_field_names_store_a_template(): void
    {
        // Regression (VGU6251500098, 2026-12-09): SenseFace 3A sends the
        // template as `tmp` and the finger as `no`. Only template/fingerid were
        // read, so every real dump stored nothing and the ack stayed ERROR.
        $device = $this->zktecoDevice('BIO-SENSEFACE', 'SenseFace 3A');

        $rows = app(ZktecoDeviceUserImportService::class)->parseBiometricTabledata(
            "biodata\tpin=2344\tno=6\tindex=0\tvalid=1\tduress=0\ttype=1\tmajorver=13\tminorver=0\tformat=0\ttmp=apUBEBgEP/4BAA0AAZgGAAjCguIhfEREixRE"
        );
        $count = app(ZktecoDeviceUserImportService::class)
            ->ingestBiometricRows('BIO-SENSEFACE', 'biodata', $rows);

        $this->assertSame(1, $count);
        $this->assertDatabaseHas('device_user_templates', [
            'employee_id' => 2344,
            'vendor' => 'zkteco',
            'credential_type' => 'fingerprint',
            'finger_id' => 6,
            'template' => 'apUBEBgEP/4BAA0AAZgGAAjCguIhfEREixRE',
            'source_device_id' => $device->id,
        ]);
    }

    public function test_biophoto_rows_store_the_face_template(): void
    {
        $this->zktecoDevice('BIO-SN-4', 'F18');

        $rows = app(ZktecoDeviceUserImportService::class)
            ->parseBiometricTabledata("Pin=43\tContent=FACE-JPEG-BASE64");
        $count = app(ZktecoDeviceUserImportService::class)
            ->ingestBiometricRows('BIO-SN-4', 'biophoto', $rows);

        $this->assertSame(1, $count);
        $this->assertDatabaseHas('device_user_templates', [
            'employee_id' => 43,
            'vendor' => 'zkteco',
            'credential_type' => 'face',
        ]);
    }

    public function test_biophoto_accepts_the_adms_tmp_field_name(): void
    {
        // Same ADMS spelling as biodata: the photo arrives as `tmp`, not
        // `content`. Without this fallback the dump stores nothing.
        $this->zktecoDevice('BIO-SN-5', 'F18');

        $rows = app(ZktecoDeviceUserImportService::class)
            ->parseBiometricTabledata("biophoto\tpin=44\tno=0\ttmp=FACE-TMP-BASE64");
        $count = app(ZktecoDeviceUserImportService::class)
            ->ingestBiometricRows('BIO-SN-5', 'biophoto', $rows);

        $this->assertSame(1, $count);
        $this->assertDatabaseHas('device_user_templates', [
            'employee_id' => 44,
            'vendor' => 'zkteco',
            'credential_type' => 'face',
            'template' => 'FACE-TMP-BASE64',
        ]);
    }

    public function test_propagation_targets_only_the_same_vendor_and_model(): void
    {
        $source = $this->zktecoDevice('BIO-SRC', 'F18');
        $sameModel = $this->zktecoDevice('BIO-SAME', 'F18');
        $differentModel = $this->zktecoDevice('BIO-DIFF', 'K40');
        $hikvision = $this->hikvisionDevice('BIO-HK');

        DeviceUserTemplate::query()->create([
            'employee_id' => 55,
            'vendor' => 'zkteco',
            'credential_type' => 'fingerprint',
            'finger_id' => 1,
            'template' => 'TEMPLATE-B',
            'template_format' => 'zkteco-template',
            'source_device_id' => $source->id,
        ]);

        $result = app(BiometricTemplatePropagationService::class)->propagate(55, 'zkteco', $source->id);

        $this->assertSame(1, $result['queued']);
        $this->assertSame(1, $result['targets']);

        $this->assertTrue(
            ZktecoDeviceCommand::query()->where('device_sn', 'BIO-SAME')->exists(),
            'The same-model device should receive the template.',
        );
        $this->assertFalse(
            ZktecoDeviceCommand::query()->where('device_sn', 'BIO-DIFF')->exists(),
            'A different model must not receive the template.',
        );
        $this->assertFalse(
            HikvisionDeviceCommand::query()->where('device_id', 'BIO-HK')->exists(),
            'Cross-vendor propagation is impossible.',
        );
    }

    public function test_propagation_falls_back_to_same_vendor_when_model_is_unknown(): void
    {
        $source = $this->zktecoDevice('BIO-SRC2', null);
        $peer = $this->zktecoDevice('BIO-PEER2', null);

        DeviceUserTemplate::query()->create([
            'employee_id' => 56,
            'vendor' => 'zkteco',
            'credential_type' => 'face',
            'finger_id' => 0,
            'template' => 'FACE-B',
            'template_format' => 'zkteco-template',
            'source_device_id' => $source->id,
        ]);

        app(BiometricTemplatePropagationService::class)->propagate(56, 'zkteco', $source->id);

        $this->assertTrue(ZktecoDeviceCommand::query()->where('device_sn', 'BIO-PEER2')->exists());
    }

    public function test_hikvision_biometrics_propagate_to_a_same_model_peer(): void
    {
        // propagate() takes an ATTENDANCE device id. These helpers return the
        // Hikvision registry row, whose id is a different sequence — passing it
        // used to resolve to null and fan out to every approved device.
        $source = $this->hikvisionDevice('HK-SRC', 'DS-K1T343EFWX');
        $peer = $this->hikvisionDevice('HK-PEER', 'DS-K1T343EFWX');
        $otherModel = $this->hikvisionDevice('HK-OTHER', 'DS-K1T341');

        $template = app(DeviceUserTemplateService::class)->store(
            61,
            'hikvision',
            'face',
            'FACE-JPEG-BASE64',
            'jpeg',
            0,
            (int) $source->attendance_device_id
        );
        $this->assertNotNull($template);

        $result = app(BiometricTemplatePropagationService::class)->propagate(
            61,
            'hikvision',
            (int) $source->attendance_device_id
        );

        $this->assertSame(1, $result['targets']);
        $this->assertSame(1, $result['queued']);
        $this->assertTrue(
            HikvisionDeviceCommand::query()->where('device_id', 'HK-PEER')->exists(),
            'The same-model Hikvision peer must receive the harvested template.'
        );
        $this->assertFalse(
            HikvisionDeviceCommand::query()->where('device_id', 'HK-OTHER')->exists(),
            'A different model must not receive it.'
        );
        $this->assertFalse(
            HikvisionDeviceCommand::query()->where('device_id', 'HK-SRC')->exists(),
            'The source terminal already holds the template.'
        );
    }

    public function test_hikvision_model_falls_back_to_the_registry_row(): void
    {
        // The attendance row has no model (the real production state); the
        // registry row does. Propagation must still find the same-model peer.
        $source = $this->hikvisionDevice('HK-SRC2', null, 'DS-K1T343EFWX');
        $peer = $this->hikvisionDevice('HK-PEER2', null, 'DS-K1T343EFWX');

        app(DeviceUserTemplateService::class)->store(
            62, 'hikvision', 'face', 'FACE-B', 'jpeg', 0, (int) $source->attendance_device_id
        );

        $result = app(BiometricTemplatePropagationService::class)->propagate(
            62,
            'hikvision',
            (int) $source->attendance_device_id
        );

        $this->assertSame(1, $result['queued'], 'The registry-row model must be used when the attendance row has none.');
        $this->assertTrue(HikvisionDeviceCommand::query()->where('device_id', 'HK-PEER2')->exists());
    }

    public function test_an_unresolvable_source_device_never_fans_out(): void
    {
        // A wrong id must fail closed: reading it as "no source" pushes every
        // approved device of the vendor, which is how a bad id becomes a
        // fleet-wide write. The Hikvision fixtures above hit exactly this.
        $this->hikvisionDevice('HK-A', 'DS-K1T343EFWX');
        $this->hikvisionDevice('HK-B', 'DS-K1T343EFWX');

        $result = app(BiometricTemplatePropagationService::class)->propagate(64, 'hikvision', 999999);

        $this->assertSame(0, $result['queued']);
        $this->assertSame(0, $result['targets']);
        $this->assertContains('source-device-not-found', $result['reasons']);
        $this->assertSame(0, HikvisionDeviceCommand::query()->count());
    }

    public function test_a_retaken_face_replaces_the_existing_one(): void
    {
        $device = $this->hikvisionDevice('HK-FACE', 'DS-K1T343EFWX');

        app(DeviceUserTemplateService::class)->store(65, 'hikvision', 'face', 'FACE-ONE', 'jpeg', 0, (int) $device->attendance_device_id);

        // First push: FDSetUp, then the device accepts it.
        app(HikvisionUserSyncAdapter::class)->push($device->attendanceDevice, 65, 'Face Owner');
        HikvisionDeviceCommand::query()
            ->where('device_id', 'HK-FACE')
            ->where('command_type', 'face_setup')
            ->update(['status' => 'acked']);

        // Retake: the same employee gets a new photo.
        app(DeviceUserTemplateService::class)->store(65, 'hikvision', 'face', 'FACE-TWO', 'jpeg', 0, (int) $device->attendance_device_id);
        app(HikvisionUserSyncAdapter::class)->push($device->attendanceDevice, 65, 'Face Owner');

        $command = HikvisionDeviceCommand::query()
            ->where('device_id', 'HK-FACE')
            ->whereIn('command_type', ['face_setup', 'face_modify'])
            ->orderByDesc('id')
            ->first();

        $this->assertNotNull($command);
        $this->assertSame('face_modify', $command->command_type, 'A face the terminal already holds must be replaced, not re-created.');
        $this->assertStringContainsString('FDModify', (string) $command->url);
    }

    public function test_propagation_reports_a_named_reason_when_no_peer_matches(): void
    {
        $source = $this->zktecoDevice('BIO-SOLO', 'F18');

        app(DeviceUserTemplateService::class)->store(
            63, 'zkteco', 'face', 'FACE-C', 'zkteco-template', 0, $source->id
        );

        $result = app(BiometricTemplatePropagationService::class)->propagate(63, 'zkteco', $source->id);

        $this->assertSame(0, $result['targets']);
        $this->assertContains('no-same-model-peer', $result['reasons']);
    }

    public function test_propagation_model_match_ignores_case_and_whitespace(): void
    {
        // Stored models come from different origins (registry catalogue vs
        // device-reported), so case/whitespace variants of the same model
        // must still match — a lowercase source variant must find the
        // uppercase-stored peer.
        $source = $this->hikvisionDevice('HK-CASE-SRC', 'ds-k1t671m');
        $peer = $this->hikvisionDevice('HK-CASE-PEER', 'DS-K1T671M');
        $other = $this->hikvisionDevice('HK-CASE-OTHER', 'DS-K1T341');

        $peers = app(BiometricTemplatePropagationService::class)->peerTargetsFor(
            'hikvision',
            (int) $source->attendance_device_id
        );

        $targetIds = $peers['targets']->map(fn ($device): int => (int) $device->id)->all();

        $this->assertContains(
            (int) $peer->attendance_device_id,
            $targetIds,
            'A lowercase model variant must match the uppercase-stored peer.'
        );
        $this->assertNotContains(
            (int) $other->attendance_device_id,
            $targetIds,
            'A genuinely different model must stay excluded.'
        );
        $this->assertSame('ds-k1t671m', $peers['source_model']);
        // Only the genuinely different model (HK-CASE-OTHER) is a mismatch;
        // the case-variant peer must not be counted as one. Targets and the
        // exclusion tally must agree.
        $this->assertSame(1, $peers['excluded']['model-mismatch'] ?? 0);
        $this->assertCount(1, $peers['targets']);
    }

    public function test_the_device_info_reply_persists_the_model_on_both_rows(): void
    {
        $attendance = AttendanceDevice::query()->create([
            'device_type' => 'hikvision',
            'device_sn' => 'HK-INFO',
            'device_identifier' => 'HK-INFO',
            'device_name' => 'HK Info',
            'sector_id' => 1,
            'status' => 'approved',
        ]);

        $hikvision = HikvisionDevice::query()->create([
            'attendance_device_id' => $attendance->id,
            'device_id' => 'HK-INFO',
            'serial_no' => 'HK-INFO',
            'status' => 'registered',
        ]);

        $count = app(HikvisionPersonIngestionService::class)->ingestDeviceInfo($hikvision, [
            'DeviceInfo' => [
                'deviceName' => 'HK Info',
                'model' => 'DS-K1T343EFWX',
                'firmwareVersion' => 'V4.48.0',
            ],
        ]);

        $this->assertSame(1, $count);
        $this->assertSame('DS-K1T343EFWX', $hikvision->fresh()->model);
        $this->assertSame('DS-K1T343EFWX', $attendance->fresh()->model);
    }

    private function zktecoDevice(string $sn, ?string $model): AttendanceDevice
    {
        return AttendanceDevice::query()->create([
            'device_type' => 'zkteco',
            'device_sn' => $sn,
            'device_identifier' => $sn,
            'device_name' => 'Device '.$sn,
            'sector_id' => 1,
            'status' => 'approved',
            'model' => $model,
        ]);
    }

    private function hikvisionDevice(string $deviceId, ?string $attendanceModel = null, ?string $registryModel = null): HikvisionDevice
    {
        $attendance = AttendanceDevice::query()->create([
            'device_type' => 'hikvision',
            'device_sn' => $deviceId,
            'device_identifier' => $deviceId,
            'device_name' => 'HK '.$deviceId,
            'sector_id' => 1,
            'status' => 'approved',
            'model' => $attendanceModel,
        ]);

        return HikvisionDevice::query()->create([
            'attendance_device_id' => $attendance->id,
            'device_id' => $deviceId,
            'serial_no' => $deviceId,
            'model' => $registryModel,
        ]);
    }
}
