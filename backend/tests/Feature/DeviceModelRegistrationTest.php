<?php

namespace Tests\Feature;

use App\Livewire\Devices\DeviceUserSyncPage;
use App\Models\AttendanceDevice;
use App\Models\DeviceModel;
use App\Models\ErpEmployee;
use App\Models\HikvisionDevice;
use App\Models\HikvisionDeviceCommand;
use App\Models\User;
use App\Services\AccessControlService;
use App\Services\Devices\DeviceModelRegistryService;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * Registering a terminal's model by hand is what switches same-model face
 * fan-out on when a terminal never answers a device-info query. These pin the
 * guard rails (vendor scoping, grouping key, permission) and the end-to-end
 * payoff (a capture actually reaches every terminal of the model).
 */
class DeviceModelRegistrationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PermissionSeeder::class);

        config([
            'devices.sync.enabled' => true,
            'hikvision.sync.query_after_push' => false,
        ]);
    }

    public function test_assigning_a_model_writes_both_rows_and_marks_it_manual(): void
    {
        $device = $this->hikvisionDevice('GR-1');
        $model = $this->register('hikvision', 'DS-K1T343EFWX');

        $this->page()
            ->call('openModelRegistration', $device->id)
            ->set('modelDialogDeviceIds', [$device->id])
            ->set('modelDialogModelId', $model->id)
            ->call('assignModelToDevices');

        $fresh = $device->fresh();
        $this->assertSame('DS-K1T343EFWX', $fresh->model);
        $this->assertSame('manual', $fresh->model_source);
        $this->assertNotNull($fresh->model_registered_at);

        // One truth: the registry row the propagation rule also reads.
        $this->assertSame(
            'DS-K1T343EFWX',
            HikvisionDevice::query()->where('device_id', 'GR-1')->value('model'),
        );
    }

    public function test_a_hikvision_model_cannot_be_assigned_to_a_zkteco_terminal(): void
    {
        $zkteco = $this->zktecoDevice();
        $model = $this->register('hikvision', 'DS-K1T343EFWX');

        $this->page()
            ->call('openModelRegistration', $zkteco->id)
            ->set('modelDialogDeviceIds', [$zkteco->id])
            ->set('modelDialogModelId', $model->id)
            ->call('assignModelToDevices');

        $this->assertNull($zkteco->fresh()->model, 'a model must never cross vendors');
        $this->assertSame(0, HikvisionDeviceCommand::query()->count());
    }

    public function test_the_catalogue_groups_names_ignoring_case_and_spacing(): void
    {
        $first = $this->register('hikvision', 'DS-K1T343EFWX');
        $second = $this->register('hikvision', '  ds-k1t343efwx  ');

        $this->assertSame($first->id, $second->id, 'a duplicate must not split the group');
        $this->assertSame('DS-K1T343EFWX', $second->name);
        $this->assertSame(1, DeviceModel::query()->count());
    }

    public function test_many_terminals_are_registered_in_one_action(): void
    {
        $first = $this->hikvisionDevice('GR-1');
        $second = $this->hikvisionDevice('GR-2');
        $third = $this->hikvisionDevice('GR-3');
        $model = $this->register('hikvision', 'DS-K1T343EFWX');

        $this->page()
            ->call('openModelRegistration', $first->id)
            ->set('modelDialogDeviceIds', [$first->id, $second->id, $third->id])
            ->set('modelDialogModelId', $model->id)
            ->call('assignModelToDevices');

        foreach ([$first, $second, $third] as $device) {
            $this->assertSame('DS-K1T343EFWX', $device->fresh()->model);
        }
    }

    public function test_a_new_catalogue_model_becomes_selectable_and_assignable(): void
    {
        $device = $this->hikvisionDevice('GR-1');

        $page = $this->page()
            ->call('openModelRegistration', $device->id)
            ->call('openNewModelDialog')
            ->set('newModelName', 'DS-K1T341')
            ->call('registerModel');

        $model = DeviceModel::query()->where('name', 'DS-K1T341')->first();
        $this->assertNotNull($model, 'the nested dialog must create the catalogue entry');
        $this->assertSame((int) $model->id, (int) $page->get('modelDialogModelId'));

        $page->set('modelDialogDeviceIds', [$device->id])->call('assignModelToDevices');

        $this->assertSame('DS-K1T341', $device->fresh()->model);
    }

    public function test_a_user_without_the_permission_cannot_register_a_model(): void
    {
        $device = $this->hikvisionDevice('GR-1');

        $user = User::factory()->create(['is_super_admin' => false, 'is_admin' => false]);
        // The page itself needs view; the model action needs manage_model.
        // Spatie caches permission rows across tests, so drop the cache first —
        // a stale id otherwise violates the pivot's foreign key.
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        Permission::findOrCreate('attendance.devices.view', 'web');
        $user->givePermissionTo('attendance.devices.view');

        // Guard the fixture first: a privileged test user would make this test
        // pass for the wrong reason.
        $this->assertFalse(
            app(AccessControlService::class)->userCan($user, 'attendance.devices.manage_model'),
            'the fixture user must not be privileged',
        );

        $page = $this->page($user);

        // Livewire turns the AuthorizationException into a 403 response instead
        // of rethrowing it, so the assertion is behavioural: the dialog must not
        // open, and nothing may be written.
        $page->call('openModelRegistration', $device->id);

        $this->assertFalse(
            (bool) $page->get('modelDialogOpen'),
            'A user without attendance.devices.manage_model must not open the registration dialog.',
        );
        $this->assertSame(0, DeviceModel::query()->count());
    }

    /**
     * The whole point of the change: once the terminals carry a model, one
     * capture with the fan-out ticked reaches every terminal of that model —
     * and still none of another.
     */
    public function test_after_registration_a_capture_reaches_every_terminal_of_that_model(): void
    {
        $employee = $this->employee();
        $first = $this->hikvisionDevice('GR-1');
        $second = $this->hikvisionDevice('GR-2');
        $other = $this->hikvisionDevice('GR-3');
        $model = $this->register('hikvision', 'DS-K1T343EFWX');

        $this->page()
            ->call('openModelRegistration', $first->id)
            ->set('modelDialogDeviceIds', [$first->id, $second->id])
            ->set('modelDialogModelId', $model->id)
            ->call('assignModelToDevices');

        // A different model registered for the third terminal keeps it out.
        $otherModel = $this->register('hikvision', 'DS-K1T341');
        $this->page()
            ->call('openModelRegistration', $other->id)
            ->set('modelDialogDeviceIds', [$other->id])
            ->set('modelDialogModelId', $otherModel->id)
            ->call('assignModelToDevices');

        $this->page()->call(
            'saveCapturedFace',
            (int) $employee->erp_employee_id,
            'data:image/jpeg;base64,'.base64_encode("\xFF\xD8\xFF\xE0".str_repeat("\x00", 400)),
            $first->id,
            true,
        );

        foreach ([$first, $second] as $device) {
            $this->assertTrue(
                HikvisionDeviceCommand::query()
                    ->where('device_id', $device->device_sn)
                    ->where('command_type', 'face_setup')
                    ->exists(),
                'every terminal of the model must receive the face: '.$device->device_sn,
            );
        }

        $this->assertFalse(
            HikvisionDeviceCommand::query()->where('device_id', $other->device_sn)->exists(),
            'a terminal of another model must not receive it',
        );
    }

    private function register(string $vendor, string $name): DeviceModel
    {
        return app(DeviceModelRegistryService::class)->register($vendor, $name);
    }

    private function page(?User $user = null): Testable
    {
        $user ??= User::factory()->create(['is_super_admin' => true, 'is_admin' => true]);
        $this->actingAs($user);

        return Livewire::test(DeviceUserSyncPage::class);
    }

    private function employee(int $id = 233): ErpEmployee
    {
        return ErpEmployee::query()->create([
            'erp_employee_id' => $id,
            'emp_id' => 'emp-'.$id,
            'pin' => (string) $id,
            'name' => 'Abdul Karim',
            'employment_status' => ErpEmployee::STATUS_APPROVED,
            'sector_id' => 1,
        ]);
    }

    private function hikvisionDevice(string $deviceId, ?string $model = null): AttendanceDevice
    {
        $attendance = AttendanceDevice::query()->create([
            'device_type' => 'hikvision',
            'device_sn' => $deviceId,
            'device_identifier' => $deviceId,
            'device_name' => 'Face Terminal '.$deviceId,
            'status' => 'approved',
            'model' => $model,
        ]);

        HikvisionDevice::query()->create([
            'attendance_device_id' => $attendance->id,
            'device_id' => $deviceId,
            'serial_no' => $deviceId,
            'model' => $model,
            'status' => 'approved',
        ]);

        return $attendance;
    }

    private function zktecoDevice(): AttendanceDevice
    {
        return AttendanceDevice::query()->create([
            'device_type' => 'zkteco',
            'device_sn' => 'VGU6251500098',
            'device_identifier' => 'VGU6251500098',
            'device_name' => 'Gate Terminal',
            'status' => 'approved',
            'model' => null,
        ]);
    }
}
