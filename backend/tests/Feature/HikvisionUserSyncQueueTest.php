<?php

namespace Tests\Feature;

use App\Models\AttendanceDevice;
use App\Models\HikvisionDevice;
use App\Models\HikvisionDeviceUser;
use App\Services\Devices\Adapters\HikvisionUserSyncAdapter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class HikvisionUserSyncQueueTest extends TestCase
{
    use RefreshDatabase;

    private function device(): AttendanceDevice
    {
        $attendance = AttendanceDevice::query()->create([
            'device_type' => 'hikvision',
            'device_identifier' => 'GR9698632',
            'device_sn' => 'GR9698632',
            'device_name' => 'Hikvision MinMoe',
            'status' => 'approved',
            'sector_id' => 1,
        ]);

        HikvisionDevice::query()->create([
            'device_id' => 'GR9698632',
            'attendance_device_id' => $attendance->id,
            'status' => 'registered',
        ]);

        return $attendance;
    }

    public function test_queuing_a_user_sync_records_the_device_user_immediately(): void
    {
        $device = $this->device();

        app(HikvisionUserSyncAdapter::class)->push($device, 120, 'Abu Tanvir Md Shibli');

        $user = HikvisionDeviceUser::query()
            ->where('device_id', 'GR9698632')
            ->where('employee_no', '120')
            ->first();

        $this->assertNotNull($user, 'The row must exist before the device acknowledges.');

        // The queued request lands in `sent_name`; `name` stays empty until the
        // terminal reports what it actually stored, which is what keeps the
        // "Name applied" badge honest.
        $this->assertSame('Abu Tanvir Md Shibli', $user->sent_name);
        $this->assertSame(120, (int) $user->employee_id);
        $this->assertSame('pending', $user->status);
    }

    public function test_the_ack_promotes_a_queued_user_to_active(): void
    {
        $device = $this->device();
        $adapter = app(HikvisionUserSyncAdapter::class);

        $adapter->push($device, 120, 'Abu Tanvir Md Shibli');

        $hikvision = HikvisionDevice::query()->where('device_id', 'GR9698632')->first();
        $command = \App\Models\HikvisionDeviceCommand::query()
            ->where('device_id', 'GR9698632')
            ->where('command_type', 'user_setup')
            ->firstOrFail();

        app(\App\Services\Hikvision\HikvisionPersonIngestionService::class)
            ->handleCommandResult($hikvision, $command);

        $this->assertSame(
            'active',
            HikvisionDeviceUser::query()
                ->where('device_id', 'GR9698632')
                ->where('employee_no', '120')
                ->value('status')
        );
    }

    public function test_queuing_the_same_user_twice_does_not_duplicate_the_row(): void
    {
        $device = $this->device();
        $adapter = app(HikvisionUserSyncAdapter::class);

        $adapter->push($device, 120, 'Abu Tanvir Md Shibli');
        $adapter->push($device, 120, 'Abu Tanvir Md Shibli');

        $this->assertSame(1, HikvisionDeviceUser::query()
            ->where('device_id', 'GR9698632')
            ->where('employee_no', '120')
            ->count());
    }

    public function test_the_queued_name_is_recorded_as_sent_separately_from_the_device_name(): void
    {
        $device = $this->device();

        app(HikvisionUserSyncAdapter::class)->push($device, 120, 'Abu Tanvir Md Shibli (120)');

        $user = HikvisionDeviceUser::query()
            ->where('device_id', 'GR9698632')
            ->where('employee_no', '120')
            ->firstOrFail();

        $this->assertSame('Abu Tanvir Md Shibli (120)', $user->sent_name);
        $this->assertNull($user->name_confirmed_at, 'Nothing is confirmed until the device reports it.');

        // The request must NOT be mirrored into `name`: that made name === sent_name
        // always true, so the panel claimed "applied" even when the device ignored it.
        $this->assertNull($user->name, 'Only the device may fill `name`.');
        $this->assertNull($user->nameApplied(), 'No device report yet means "unknown", not "applied".');
    }

    public function test_a_device_report_that_differs_is_not_applied(): void
    {
        $device = $this->device();

        app(HikvisionUserSyncAdapter::class)->push($device, 120, 'Abu Tanvir Md Shibli (120)');

        // The terminal answers with an older name.
        $user = HikvisionDeviceUser::query()
            ->where('device_id', 'GR9698632')
            ->where('employee_no', '120')
            ->firstOrFail();
        $user->forceFill(['name' => 'Abu Tanvir Md Shibli'])->save();

        $this->assertFalse($user->fresh()->nameApplied());
    }

    public function test_a_device_report_that_matches_is_applied(): void
    {
        $device = $this->device();

        app(HikvisionUserSyncAdapter::class)->push($device, 120, 'Abu Tanvir Md Shibli (120)');

        $user = HikvisionDeviceUser::query()
            ->where('device_id', 'GR9698632')
            ->where('employee_no', '120')
            ->firstOrFail();
        $user->forceFill(['name' => 'Abu Tanvir Md Shibli (120)'])->save();

        $this->assertTrue($user->fresh()->nameApplied());
    }

    public function test_a_rename_is_sent_as_record_then_modify_not_setup(): void
    {
        $device = $this->device();

        app(HikvisionUserSyncAdapter::class)->push($device, 120, 'Abu Tanvir Md Shibli (120)');

        $command = \App\Models\HikvisionDeviceCommand::query()
            ->where('device_id', 'GR9698632')
            ->where('command_type', 'user_setup')
            ->firstOrFail();

        // SetUp is documented as "not every firmware has it", so the rename path
        // must use the portable Record call.
        $this->assertStringContainsString('UserInfo/Record', $command->url);
        $this->assertStringNotContainsString('UserInfo/SetUp', $command->url);
    }

    public function test_an_already_exists_rejection_falls_back_to_modify(): void
    {
        $device = $this->device();
        app(HikvisionUserSyncAdapter::class)->push($device, 120, 'Abu Tanvir Md Shibli (120)');

        $hikvision = HikvisionDevice::query()->where('device_id', 'GR9698632')->firstOrFail();
        $record = \App\Models\HikvisionDeviceCommand::query()
            ->where('device_id', 'GR9698632')
            ->where('command_type', 'user_setup')
            ->firstOrFail();

        $record->forceFill(['status' => 'sent'])->save();

        app(\App\Services\Hikvision\HikvisionCommandQueue::class)->applyResults('GR9698632', [[
            'UUID' => $record->uuid,
            'status' => 400,
            'code' => '0x00000006',
            'errorMsg' => 'employeeNoAlreadyExist',
        ]]);

        $modify = \App\Models\HikvisionDeviceCommand::query()
            ->where('device_id', 'GR9698632')
            ->where('employee_no', '120')
            ->where('url', 'like', '%UserInfo/Modify%')
            ->first();

        $this->assertNotNull($modify, 'A duplicate on Record must be retried as Modify, not left failed.');

        // command_data is base64-encoded, so decode before asserting the name.
        $payload = json_decode((string) base64_decode((string) $modify->command_data, true), true);
        $this->assertSame('Abu Tanvir Md Shibli (120)', $payload['UserInfo']['name'] ?? null);
    }

    public function test_a_rejected_face_upload_falls_back_to_face_modify(): void
    {
        $device = $this->device();

        // A push that carries a face, so the queue adds a face_setup command.
        app(HikvisionUserSyncAdapter::class)->push($device, 120, 'Abu Tanvir Md Shibli (120)');

        $hikvision = HikvisionDevice::query()->where('device_id', 'GR9698632')->firstOrFail();
        $queue = app(\App\Services\Hikvision\HikvisionCommandQueue::class);

        // Enqueue a face upload directly, as a harvest-then-push would.
        $queue->enqueue($hikvision, 'face_setup', app(\App\Services\Hikvision\HikvisionCommandBuilder::class)
            ->faceSetUp('120', base64_encode(str_repeat('jpegbytes', 40))), '120');

        $face = \App\Models\HikvisionDeviceCommand::query()
            ->where('device_id', 'GR9698632')
            ->where('command_type', 'face_setup')
            ->where('url', 'like', '%FDLib/FDSetUp%')
            ->firstOrFail();

        $face->forceFill(['status' => 'sent'])->save();

        $queue->applyResults('GR9698632', [[
            'UUID' => $face->uuid,
            'status' => 400,
            'code' => '0x00000006',
            'errorMsg' => 'deviceUserAlreadyExistFace',
        ]]);

        $modify = \App\Models\HikvisionDeviceCommand::query()
            ->where('device_id', 'GR9698632')
            ->where('employee_no', '120')
            ->where('url', 'like', '%FDLib/FDModify%')
            ->first();

        $this->assertNotNull($modify, 'An existing face must be replaced with FDModify, not left failed.');

        // The image must be carried over, not lost in the retry.
        $body = (string) base64_decode((string) $modify->command_data, true);
        $this->assertStringContainsString('FaceDataModify', $body);
        $this->assertStringContainsString('image/jpeg', $body);
    }

    /**
     * One UserInfo/Search reply page: `count` roster rows starting at $start,
     * wrapped the way the terminal answers (`UserInfoSearch` + `MatchList`).
     *
     * @return array<string, mixed>
     */
    private function userSearchPage(int $start, int $count, ?int $totalMatches = null): array
    {
        $matches = [];
        for ($i = 0; $i < $count; $i++) {
            $matches[] = [
                'employeeNo' => (string) ($start + $i + 1),
                'name' => 'Employee '.($start + $i + 1),
            ];
        }

        $search = [
            'numOfMatches' => $count,
            'searchResultPosition' => $start,
            'MatchList' => $matches,
        ];
        if ($totalMatches !== null) {
            $search['totalMatches'] = $totalMatches;
        }

        return ['UserInfoSearch' => $search];
    }

    private function hikvisionDevice(): HikvisionDevice
    {
        return HikvisionDevice::query()->where('device_id', 'GR9698632')->firstOrFail();
    }

    /**
     * Decode a queued user_search command's paging window (command_data is
     * base64-encoded JSON).
     *
     * @return array<string, mixed>
     */
    private function searchWindow(\App\Models\HikvisionDeviceCommand $command): array
    {
        $payload = json_decode((string) base64_decode((string) $command->command_data, true), true);

        return is_array($payload['UserInfoSearchCond'] ?? null) ? $payload['UserInfoSearchCond'] : [];
    }

    public function test_a_full_user_search_page_queues_the_next_page(): void
    {
        $this->device();
        $hikvision = $this->hikvisionDevice();
        $queue = app(\App\Services\Hikvision\HikvisionCommandQueue::class);

        // A roster-wide search asked for a page of 2; the terminal filled it and
        // reports 5 users in total, so the sweep must continue at position 2.
        $queue->queueUserSearch($hikvision, 0, 2);
        $command = \App\Models\HikvisionDeviceCommand::query()
            ->where('command_type', 'user_search')
            ->firstOrFail();

        app(\App\Services\Hikvision\HikvisionPersonIngestionService::class)
            ->ingestUserSearch($hikvision, $this->userSearchPage(0, 2, 5), $command);

        $next = \App\Models\HikvisionDeviceCommand::query()
            ->where('command_type', 'user_search')
            ->where('status', 'pending')
            ->latest('id')
            ->first();

        $this->assertNotNull($next, 'A full page with more users outstanding must queue the next page.');
        $this->assertSame(2, $this->searchWindow($next)['searchResultPosition'] ?? null);
        $this->assertSame(2, $this->searchWindow($next)['maxResults'] ?? null, 'The next page keeps the same page size.');
    }

    public function test_the_final_user_search_page_does_not_chain_further(): void
    {
        $this->device();
        $hikvision = $this->hikvisionDevice();
        $queue = app(\App\Services\Hikvision\HikvisionCommandQueue::class);

        $queue->queueUserSearch($hikvision, 4, 2);
        $command = \App\Models\HikvisionDeviceCommand::query()
            ->where('command_type', 'user_search')
            ->firstOrFail();

        // Position 4 + 1 returned reaches the reported total of 5: sweep over.
        app(\App\Services\Hikvision\HikvisionPersonIngestionService::class)
            ->ingestUserSearch($hikvision, $this->userSearchPage(4, 1, 5), $command);

        $this->assertSame(1, \App\Models\HikvisionDeviceCommand::query()
            ->where('command_type', 'user_search')
            ->count(), 'The last page must not queue another search.');
    }

    public function test_a_single_employee_search_does_not_chain(): void
    {
        $this->device();
        $hikvision = $this->hikvisionDevice();
        $queue = app(\App\Services\Hikvision\HikvisionCommandQueue::class);

        // Targeted at one employee (query_after_push): a full page here is that
        // one person, never the start of a roster sweep.
        $queue->queueUserSearch($hikvision, 0, 2, '120');
        $command = \App\Models\HikvisionDeviceCommand::query()
            ->where('command_type', 'user_search')
            ->firstOrFail();

        app(\App\Services\Hikvision\HikvisionPersonIngestionService::class)
            ->ingestUserSearch($hikvision, $this->userSearchPage(0, 2, 5), $command);

        $this->assertSame(1, \App\Models\HikvisionDeviceCommand::query()
            ->where('command_type', 'user_search')
            ->count(), 'A single-employee search must not chain into a roster sweep.');
    }

    public function test_a_complete_sweep_records_the_observed_high_water(): void
    {
        $attendance = $this->device();
        $hikvision = $this->hikvisionDevice();
        $queue = app(\App\Services\Hikvision\HikvisionCommandQueue::class);

        $queue->queueUserSearch($hikvision, 4, 2);
        $command = \App\Models\HikvisionDeviceCommand::query()
            ->where('command_type', 'user_search')
            ->firstOrFail();

        // The final page proves the sweep: position 4 + 1 returned == the
        // terminal's total of 5 distinct employees.
        app(\App\Services\Hikvision\HikvisionPersonIngestionService::class)
            ->ingestUserSearch($hikvision, $this->userSearchPage(4, 1, 5), $command);

        $attendance->refresh();
        $this->assertSame(5, (int) $attendance->observed_user_high_water);
        $this->assertNotNull($attendance->observed_user_high_water_at);

        // High-water semantics: a later, smaller complete sweep never lowers it.
        $queue->queueUserSearch($hikvision, 0, 2);
        $small = \App\Models\HikvisionDeviceCommand::query()
            ->where('command_type', 'user_search')
            ->where('status', 'pending')
            ->latest('id')
            ->firstOrFail();

        app(\App\Services\Hikvision\HikvisionPersonIngestionService::class)
            ->ingestUserSearch($hikvision, $this->userSearchPage(0, 2, 2), $small);

        $this->assertSame(5, (int) $attendance->refresh()->observed_user_high_water);
    }

    public function test_a_partial_page_does_not_set_the_high_water(): void
    {
        $attendance = $this->device();
        $hikvision = $this->hikvisionDevice();
        $queue = app(\App\Services\Hikvision\HikvisionCommandQueue::class);

        $queue->queueUserSearch($hikvision, 0, 2);
        $command = \App\Models\HikvisionDeviceCommand::query()
            ->where('command_type', 'user_search')
            ->firstOrFail();

        // One short page, no totalMatches: it may be a truncated reply, and a
        // sweep this service cannot prove complete must not be recorded as a
        // roster size.
        app(\App\Services\Hikvision\HikvisionPersonIngestionService::class)
            ->ingestUserSearch($hikvision, $this->userSearchPage(0, 1), $command);

        $this->assertNull($attendance->refresh()->observed_user_high_water);
    }

    public function test_a_forced_rebuild_supersedes_open_searches_and_queues_a_fresh_one(): void
    {
        $device = $this->device();
        $hikvision = $this->hikvisionDevice();
        $queue = app(\App\Services\Hikvision\HikvisionCommandQueue::class);

        // A mid-sweep page already handed to the terminal (sent, not yet acked).
        $queue->queueUserSearch($hikvision, 30, 30);
        $stale = \App\Models\HikvisionDeviceCommand::query()
            ->where('command_type', 'user_search')
            ->firstOrFail();
        $stale->forceFill(['status' => 'sent'])->save();

        $this->assertTrue(app(HikvisionUserSyncAdapter::class)->queryForced($device));

        $stale->refresh();
        $this->assertSame('failed', $stale->status, 'The stale mid-sweep search must be superseded, not left open.');
        $this->assertStringContainsString('Superseded', (string) $stale->error);

        $fresh = \App\Models\HikvisionDeviceCommand::query()
            ->where('command_type', 'user_search')
            ->where('status', 'pending')
            ->first();

        $this->assertNotNull($fresh, 'A forced rebuild must queue a fresh search.');
        $this->assertSame(0, $this->searchWindow($fresh)['searchResultPosition'] ?? null, 'The forced search restarts at position 0.');
    }
}
