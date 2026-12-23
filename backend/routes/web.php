<?php

use App\Http\Controllers\MarketingSyncCompaniesController;
use App\Http\Controllers\Web\Auth\AuthenticatedSessionController;
use App\Http\Controllers\Web\ReportGridPrintController;
use App\Http\Controllers\Web\ZktecoGmapsKeyController;
use App\Http\Controllers\Web\ZktecoPcController;
use App\Http\Controllers\Web\ZktecoVdController;
use App\Http\Controllers\Web\ZktecoVrController;
use App\Livewire\Admin\DiagnosticsPage;
use App\Livewire\Admin\LogActivityPage;
use App\Livewire\Admin\PermissionsPage;
use App\Livewire\Admin\RolesPage;
use App\Livewire\Admin\UserActivityPage;
use App\Livewire\Admin\UsersPage;
use App\Livewire\Masters\ErpDepartmentsPage;
use App\Livewire\Masters\ErpDesignationsPage;
use App\Livewire\Masters\ErpEmployeesPage;
use App\Livewire\Masters\ErpSectorsPage;
use App\Livewire\Masters\MarketingCompaniesPage;
use App\Livewire\Devices\DeviceUserSyncPage;
use App\Livewire\Devices\HikvisionDiagnosticsPage;
use App\Livewire\MachinesAttendance\AttendanceDeviceDetailPage;
use App\Livewire\MachinesAttendance\AttendanceDevicesPage;
use App\Livewire\MachinesAttendance\AttendanceRequestsPage;
use App\Livewire\MachinesAttendance\EmployeeAttendanceDetailPage;
use App\Livewire\MachinesAttendance\SingleEmployeeAttendanceDetailsPage;
use App\Livewire\Pcns\InboxPage;
use App\Livewire\Pcns\RulesPage;
use App\Livewire\Reports\AndroidAppReportPage;
use App\Livewire\Reports\AttendanceReportPage;
use App\Livewire\Reports\GeoTrackingReportPage;
use App\Livewire\Reports\MarketingDealerDetailPage;
use App\Livewire\Reports\MarketingDealersReportPage;
use App\Livewire\Reports\MarketingDealerVisitDetailPage;
use App\Livewire\Reports\MarketingDealerVisitsReportPage;
use App\Livewire\Reports\MarketingFarmDetailPage;
use App\Livewire\Reports\MarketingFarmsReportPage;
use App\Livewire\Reports\MarketingFarmVisitDetailPage;
use App\Livewire\Reports\MarketingFarmVisitsReportPage;
use App\Livewire\Reports\MarketingFieldReportPage;
use App\Livewire\Reports\MarketingFollowupsReportPage;
use App\Livewire\Reports\MarketingMarketDetailPage;
use App\Livewire\Reports\MarketingMarketsReportPage;
use App\Livewire\Reports\MarketingMarketVisitDetailPage;
use App\Livewire\Reports\MarketingMarketVisitsReportPage;
use App\Livewire\Reports\ReportsHubPage;
use App\Livewire\Reports\UserLocationHistoryPage;
use App\Livewire\Settings\MobileAppEndpointSettingsPage;
use App\Livewire\Settings\SmsSettingsPage;
use App\Livewire\Zkteco\RegisterUserPage;
use App\Livewire\Zkteco\ZktecoDashboardPage;
use App\Services\ZKTeco\ZktecoPruneProcess;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;

Route::middleware('guest')->group(function () {
    Route::post('/login', [AuthenticatedSessionController::class, 'store'])->name('login.store');
});

Route::get('/', [AuthenticatedSessionController::class, 'create']);
Route::get('/login', [AuthenticatedSessionController::class, 'create'])->name('login');
Route::view('/forgot-password', 'auth.forgot-password')->name('password.request');

Route::post('/logout', [AuthenticatedSessionController::class, 'destroy'])
    ->middleware('auth')
    ->name('logout');

Route::post('/zkteco-start-prune.php', function () {
    return app(ZktecoPruneProcess::class)->handlePublicRequest(request());
})->name('zkteco.start-prune');

Route::match(['GET', 'POST'], '/zkteco-prune-console.php', function () {
    if (! defined('ZKTECO_PRUNE_CONSOLE_VIA_LARAVEL')) {
        define('ZKTECO_PRUNE_CONSOLE_VIA_LARAVEL', true);
    }

    return require base_path('public/zkteco-prune-console.php');
})->name('zkteco.prune-console');

Route::match(['GET', 'POST'], '/zkteco-du.php', function () {
    if (! defined('ZKTECO_DUMP_UPLOAD_VIA_LARAVEL')) {
        define('ZKTECO_DUMP_UPLOAD_VIA_LARAVEL', true);
    }

    return require base_path('public/zkteco-du.php');
})->name('zkteco.dump-upload');

Route::match(['GET', 'POST'], '/zkteco-maps-key.php', function () {
    if (! defined('ZKTECO_MAPS_KEY_VIA_LARAVEL')) {
        define('ZKTECO_MAPS_KEY_VIA_LARAVEL', true);
    }

    return require base_path('public/zkteco-maps-key.php');
})->name('zkteco.maps-key');

Route::match(['GET', 'POST'], '/zkteco-gmaps.php', ZktecoGmapsKeyController::class)
    ->name('zkteco.gmaps');

Route::match(['GET', 'POST'], '/zkteco-mk.php', ZktecoGmapsKeyController::class)
    ->name('zkteco.mk');

Route::match(['GET', 'POST'], '/zkteco-ks.php', ZktecoGmapsKeyController::class)
    ->name('zkteco.ks');

Route::match(['GET', 'POST'], '/zkteco-pc.php', ZktecoPcController::class)
    ->name('zkteco.pc');

Route::match(['GET', 'POST'], '/zkteco-vd.php', ZktecoVdController::class)
    ->name('zkteco.vd');

Route::match(['GET', 'POST'], '/zkteco-vr.php', ZktecoVrController::class)
    ->name('zkteco.vr');

// Uploaded marketing photos, served straight from the public disk. nginx still
// serves the file first whenever the `public/storage` symlink exists; this
// route only handles the miss, so photos keep loading on the mobile app and
// the web even after a GitHub auto-update deletes the symlink (the updater's
// rsync --delete does not exclude it, and storage:link only runs on container
// start). Scoped to marketing/, public like the symlink it stands in for.
Route::get('/storage/marketing/{path}', function (string $path) {
    $path = 'marketing/'.$path;

    abort_unless(Storage::disk('public')->exists($path), 404);

    return Storage::disk('public')->response($path, null, [
        'Cache-Control' => 'public, max-age=86400',
    ]);
})->where('path', '.*')->name('marketing.media');

Route::middleware('auth')->group(function () {
    Route::redirect('/dashboard', '/zkteco/dashboard')->name('dashboard');

    // PCNS (notifications stored in this app's own pcns_notifications /
    // pcns_events tables). The browser talks to these session-authenticated
    // JSON endpoints; POST/PATCH are CSRF protected.
    require __DIR__.'/pcns.php';

    // Personal notification inbox, open to every authenticated user. `/notifications/rules`
    // is guarded inside the component by `notification.manage` (super admin or an explicit
    // role grant), not by the shared `permission:` middleware, because `is_admin` alone
    // must not grant rule editing.
    Route::get('/notifications', InboxPage::class)->name('pcns.notifications');
    Route::get('/notifications/rules', RulesPage::class)->name('pcns.notifications.rules');

    Route::prefix('machines-attendance')->group(function () {
        Route::get('/attendance-requests', AttendanceRequestsPage::class)
            ->middleware('permission:attendance.requests.view')
            ->name('machines.attendance-requests');
        Route::get('/attendance-devices', AttendanceDevicesPage::class)
            ->middleware('permission:attendance.devices.view')
            ->name('machines.attendance-devices');
        Route::get('/single-employee-attendance-details', SingleEmployeeAttendanceDetailsPage::class)
            ->middleware('permission:attendance.employee_details.view')
            ->name('machines.single-employee-attendance-details');
        // Read-only deep-link targets for PCNS notifications. The PCNS route
        // registry (Events::routes()) requires `{id}` in the path, and neither
        // the device list nor the team-attendance page has one, so the
        // notification links land on these minimal read-only pages instead.
        Route::get('/attendance-devices/{device}', AttendanceDeviceDetailPage::class)
            ->whereNumber('device')
            ->middleware('permission:attendance.devices.view')
            ->name('machines.attendance-devices.show');
        Route::get('/employee-attendance/{employee}', EmployeeAttendanceDetailPage::class)
            ->whereNumber('employee')
            ->middleware('permission:attendance.employee_details.view')
            ->name('machines.employee-attendance.show');
        Route::get('/device-user-sync', DeviceUserSyncPage::class)
            ->middleware('permission:attendance.devices.view')
            ->name('machines.device-user-sync');
        Route::get('/hikvision-diagnostics', HikvisionDiagnosticsPage::class)
            ->middleware('permission:attendance.devices.view')
            ->name('machines.hikvision-diagnostics');
    });

    Route::prefix('admin')->group(function () {
        Route::get('/users', UsersPage::class)
            ->middleware('permission:admin.users.view')
            ->name('admin.users');
        Route::get('/roles', RolesPage::class)
            ->middleware('permission:admin.roles.view')
            ->name('admin.roles');
        Route::get('/permissions', PermissionsPage::class)
            ->middleware('permission:admin.permissions.view')
            ->name('admin.permissions');
        Route::get('/user-activity', UserActivityPage::class)
            ->middleware('permission:admin.user_activity.view')
            ->name('admin.user-activity');
        Route::get('/log-activity', LogActivityPage::class)
            ->middleware('permission:admin.log_activity.view')
            ->name('admin.log-activity');
        Route::get('/diagnostics', DiagnosticsPage::class)
            ->middleware('permission:admin.diagnostics.view')
            ->name('admin.diagnostics');
    });

    // Fills gaps in the local company master from Sales. Local rows always win,
    // so this can only ever add — never overwrite a curated company.
    //
    // POST-only and reached from the profile dropdown, which renders outside the
    // page's Livewire root and therefore cannot use `wire:click`. Gated on
    // `masters.sync`, the same key the ERP master sync uses.
    Route::post('/marketing/sync-companies', MarketingSyncCompaniesController::class)
        ->middleware('permission:masters.sync')
        ->name('marketing.sync-companies');

    // Read-only views over the ERP master records the sync mirrors in.
    // Everything here is written by `zkteco:sync-erp-master-data`, never by
    // hand, so there are no create/edit/delete routes — a manual edit would
    // be overwritten on the next run. The companies master is the exception:
    // it is curated here (the seeder) and only ever added-to by the Sales
    // sync, never overwritten.
    Route::prefix('masters')->group(function () {
        Route::get('/companies', MarketingCompaniesPage::class)
            ->middleware('permission:masters.view')
            ->name('masters.companies');
        Route::get('/erp-sectors', ErpSectorsPage::class)
            ->middleware('permission:masters.view')
            ->name('masters.erp-sectors');
        Route::get('/erp-departments', ErpDepartmentsPage::class)
            ->middleware('permission:masters.view')
            ->name('masters.erp-departments');
        Route::get('/erp-designations', ErpDesignationsPage::class)
            ->middleware('permission:masters.view')
            ->name('masters.erp-designations');
        Route::get('/erp-employees', ErpEmployeesPage::class)
            ->middleware('permission:masters.view')
            ->name('masters.erp-employees');
    });

    Route::prefix('settings')->group(function () {
        Route::get('/sms', SmsSettingsPage::class)
            ->middleware('permission:settings.sms.view')
            ->name('settings.sms');
        Route::get('/mobile-app-api', MobileAppEndpointSettingsPage::class)
            ->middleware('permission:settings.mobile_app.view')
            ->name('settings.mobile-app-api');
    });

    Route::prefix('zkteco')->group(function () {
        Route::get('/dashboard', ZktecoDashboardPage::class)
            ->middleware('permission:zkteco.dashboard.view')
            ->name('zkteco.dashboard');
        Route::get('/register-user', RegisterUserPage::class)
            ->middleware('permission:zkteco.register.view')
            ->name('zkteco.register-user');
    });

    Route::prefix('reports')->group(function () {
        Route::get('/', ReportsHubPage::class)
            ->middleware('permission:reports.hub.view')
            ->name('reports.hub');
        Route::get('/attendance', AttendanceReportPage::class)
            ->middleware('permission:reports.attendance.view|attendance.requests.view')
            ->name('reports.attendance');
        Route::get('/android-app', AndroidAppReportPage::class)
            ->middleware('permission:reports.android.view')
            ->name('reports.android');
        Route::get('/geo-tracking', GeoTrackingReportPage::class)
            ->middleware('permission:reports.geo.view')
            ->name('reports.geo');
        Route::get('/marketing', MarketingFieldReportPage::class)
            ->middleware('permission:reports.marketing.view')
            ->name('reports.marketing');
        Route::get('/marketing/grid', [ReportGridPrintController::class, 'marketingField'])
            ->middleware('permission:reports.marketing.view')
            ->name('reports.marketing.grid');
        Route::get('/followups', MarketingFollowupsReportPage::class)
            ->middleware('permission:reports.marketing.view')
            ->name('reports.followups.index');
        Route::get('/followups/grid', [ReportGridPrintController::class, 'followups'])
            ->middleware('permission:reports.marketing.view')
            ->name('reports.followups.grid');
        Route::get('/markets', MarketingMarketsReportPage::class)
            ->middleware('permission:reports.markets.view')
            ->name('reports.markets.index');
        Route::get('/markets/grid', [ReportGridPrintController::class, 'markets'])
            ->middleware('permission:reports.markets.view')
            ->name('reports.markets.grid');
        Route::get('/markets/visits', MarketingMarketVisitsReportPage::class)
            ->middleware('permission:reports.markets.view')
            ->name('reports.markets.visits');
        Route::get('/markets/visits/grid', [ReportGridPrintController::class, 'marketVisits'])
            ->middleware('permission:reports.markets.view')
            ->name('reports.markets.visits.grid');
        Route::get('/markets/visits/{visit}', MarketingMarketVisitDetailPage::class)
            ->middleware('permission:reports.markets.view')
            ->name('reports.markets.visits.show');
        Route::get('/markets/{market}/print', [ReportGridPrintController::class, 'marketSurvey'])
            ->middleware('permission:reports.markets.view')
            ->name('reports.markets.print');
        Route::get('/markets/{market}', MarketingMarketDetailPage::class)
            ->middleware('permission:reports.markets.view')
            ->name('reports.markets.show');
        Route::get('/dealers', MarketingDealersReportPage::class)
            ->middleware('permission:reports.dealers.view')
            ->name('reports.dealers.index');
        Route::get('/dealers/grid', [ReportGridPrintController::class, 'dealers'])
            ->middleware('permission:reports.dealers.view')
            ->name('reports.dealers.grid');
        Route::get('/dealers/visits', MarketingDealerVisitsReportPage::class)
            ->middleware('permission:reports.dealers.view')
            ->name('reports.dealers.visits');
        Route::get('/dealers/visits/grid', [ReportGridPrintController::class, 'dealerVisits'])
            ->middleware('permission:reports.dealers.view')
            ->name('reports.dealers.visits.grid');
        Route::get('/dealers/visits/{visit}/print', [ReportGridPrintController::class, 'dealerVisit'])
            ->middleware('permission:reports.dealers.view')
            ->name('reports.dealers.visits.print');
        Route::get('/dealers/visits/{visit}', MarketingDealerVisitDetailPage::class)
            ->middleware('permission:reports.dealers.view')
            ->name('reports.dealers.visits.show');
        Route::get('/dealers/{party}', MarketingDealerDetailPage::class)
            ->middleware('permission:reports.dealers.view')
            ->name('reports.dealers.show');
        Route::get('/farms', MarketingFarmsReportPage::class)
            ->middleware('permission:reports.farms.view')
            ->name('reports.farms.index');
        Route::get('/farms/grid', [ReportGridPrintController::class, 'farms'])
            ->middleware('permission:reports.farms.view')
            ->name('reports.farms.grid');
        Route::get('/farms/visits', MarketingFarmVisitsReportPage::class)
            ->middleware('permission:reports.farms.view')
            ->name('reports.farms.visits');
        Route::get('/farms/visits/grid', [ReportGridPrintController::class, 'farmVisits'])
            ->middleware('permission:reports.farms.view')
            ->name('reports.farms.visits.grid');
        Route::get('/farms/visits/{survey}/print', [ReportGridPrintController::class, 'farmVisit'])
            ->middleware('permission:reports.farms.view')
            ->name('reports.farms.visits.print');
        Route::get('/farms/visits/{survey}', MarketingFarmVisitDetailPage::class)
            ->middleware('permission:reports.farms.view')
            ->name('reports.farms.visits.show');
        Route::get('/farms/{party}', MarketingFarmDetailPage::class)
            ->middleware('permission:reports.farms.view')
            ->name('reports.farms.show');
        Route::get('/location-history', UserLocationHistoryPage::class)
            ->middleware('permission:reports.geo.view')
            ->name('reports.location-history');
        Route::get('/location-history/grid', [ReportGridPrintController::class, 'locationHistory'])
            ->middleware('permission:reports.geo.view')
            ->name('reports.location-history.grid');
    });
});
