<?php

use App\Http\Controllers\Api\Admin\RoleController;
use App\Http\Controllers\Api\Admin\LogActivityController;
use App\Http\Controllers\Api\Admin\PermissionController;
use App\Http\Controllers\Api\Admin\UserActivityController;
use App\Http\Controllers\Api\Admin\UserController;
use App\Http\Controllers\Api\Attendance\AttendanceDeviceController;
use App\Http\Controllers\Api\Attendance\AttendanceRequestController;
use App\Http\Controllers\Api\Attendance\EmployeeFacilityProxyController;
use App\Http\Controllers\Api\Attendance\MobileAttendanceController;
use App\Http\Controllers\Api\Attendance\SectorProxyController;
use App\Http\Controllers\Api\Attendance\TeamAttendanceDetailsController;
use App\Http\Controllers\Api\Attendance\AttendanceSupervisorAssignmentController;
use App\Http\Controllers\Api\Attendance\SectorAttendanceController;
use App\Http\Controllers\Api\Integration\EmployeeDeviceSyncController;
use App\Http\Controllers\Api\Integration\MobileAttendanceDayController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\Settings\SmsController;
use App\Http\Controllers\Api\Zkteco\DashboardController;
use App\Http\Controllers\ZKTeco\RawLogsController;
use App\Http\Controllers\Api\Mobile\Marketing\MarketingAttachmentController;
use App\Http\Controllers\Api\Mobile\Marketing\MarketingFarmSurveyController;
use App\Http\Controllers\Api\Mobile\Marketing\MarketingCodeController;
use App\Http\Controllers\Api\Mobile\Marketing\MarketingContextController;
use App\Http\Controllers\Api\Mobile\Marketing\MarketingFollowupController;
use App\Http\Controllers\Api\Mobile\Marketing\MarketingMarketController;
use App\Http\Controllers\Api\Mobile\Marketing\MarketingPartyController;
use App\Http\Controllers\Api\Mobile\Marketing\MarketingVisitController;
use App\Http\Controllers\Api\Mobile\MobileAppConfigController;
use App\Http\Controllers\Api\Mobile\MobileFcmTokenController;
use App\Http\Controllers\Api\Mobile\MobileGeoLocationController;
use App\Http\Controllers\Api\Zkteco\UserRegistrationController;
use Illuminate\Support\Facades\Route;

Route::post('/v1/login', [AuthController::class, 'login']);
Route::post('/v1/a/login', [AuthController::class, 'login']);

// Unauthenticated liveness probe. routes/api.php is mounted under the `/api`
// prefix by bootstrap/app.php, so this answers on GET /api/health — the URL the
// fleet registry polls (http://127.0.0.1:8111/api/health). It must stay above
// every auth guard and must not touch the database, Redis or the session: 200
// means "php-fpm is serving this application", nothing more.
Route::get('/health', fn () => response()->json(['ok' => true]));

// Public integration API (no JWT) — consumed by HRM frontend and other cross-domain apps.
Route::prefix('v1')->group(function () {
    Route::prefix('attendance-requests')->group(function () {
        Route::get('/', [AttendanceRequestController::class, 'index']);
        Route::post('/', [AttendanceRequestController::class, 'store']);
        Route::get('/{id}', [AttendanceRequestController::class, 'show']);
        Route::post('/{id}/supervisor-decision', [AttendanceRequestController::class, 'supervisorDecision']);
        Route::post('/{id}/hr-decision', [AttendanceRequestController::class, 'hrDecision']);
    });

    Route::prefix('attendance-devices')->group(function () {
        Route::get('/', [AttendanceDeviceController::class, 'index']);
        Route::get('/registered-faces', [AttendanceDeviceController::class, 'registeredFaces']);
        Route::post('/{id}/approve', [AttendanceDeviceController::class, 'approve']);
        Route::post('/{id}/reject', [AttendanceDeviceController::class, 'reject']);
        Route::delete('/{id}', [AttendanceDeviceController::class, 'destroy']);
    });

    Route::prefix('mobile')->group(function () {
        Route::get('/app-config', [MobileAppConfigController::class, 'show']);
        Route::get('/attendance-requests', [MobileAttendanceController::class, 'index']);
        Route::post('/attendance-requests', [MobileAttendanceController::class, 'store']);
        Route::get('/geo-location', [MobileGeoLocationController::class, 'index']);
        Route::post('/geo-location', [MobileGeoLocationController::class, 'store']);
        Route::post('/fcm-token', [MobileFcmTokenController::class, 'store']);

        Route::prefix('marketing')->group(function () {
            // Registered before `/parties/{id}` so the literal `context` segment
            // is never swallowed by an id binding.
            Route::get('/context', [MarketingContextController::class, 'show']);
            Route::get('/dealers', [MarketingContextController::class, 'dealers']);

            Route::get('/markets', [MarketingMarketController::class, 'index']);
            Route::post('/markets', [MarketingMarketController::class, 'store']);
            // Registered before the PUT below and before any {id} pattern so the
            // literal `next-code` segment is never swallowed by an id binding.
            Route::get('/markets/next-code', [MarketingCodeController::class, 'nextMarketCode']);
            Route::get('/markets/{id}', [MarketingMarketController::class, 'show']);
            Route::put('/markets/{id}', [MarketingMarketController::class, 'update']);

            Route::get('/parties', [MarketingPartyController::class, 'index']);
            Route::post('/parties', [MarketingPartyController::class, 'store']);
            Route::get('/parties/next-code', [MarketingCodeController::class, 'nextPartyCode']);
            Route::get('/parties/{id}', [MarketingPartyController::class, 'show']);
            Route::put('/parties/{id}', [MarketingPartyController::class, 'update']);

            Route::get('/visits', [MarketingVisitController::class, 'index']);
            Route::post('/visits', [MarketingVisitController::class, 'store']);
            Route::get('/visits/{id}', [MarketingVisitController::class, 'show']);
            Route::put('/visits/{id}', [MarketingVisitController::class, 'update']);
            Route::post('/visits/{id}/check-in', [MarketingVisitController::class, 'checkIn']);
            Route::post('/visits/{id}/check-out', [MarketingVisitController::class, 'checkOut']);

            Route::get('/farm-surveys', [MarketingFarmSurveyController::class, 'index']);
            Route::post('/farm-surveys', [MarketingFarmSurveyController::class, 'store']);
            Route::get('/farm-surveys/{id}', [MarketingFarmSurveyController::class, 'show']);

            Route::get('/followups', [MarketingFollowupController::class, 'index']);
            Route::post('/followups', [MarketingFollowupController::class, 'store']);
            Route::put('/followups/{id}', [MarketingFollowupController::class, 'update']);

            Route::get('/attachments', [MarketingAttachmentController::class, 'index']);
            Route::post('/attachments', [MarketingAttachmentController::class, 'store']);
            Route::delete('/attachments/{id}', [MarketingAttachmentController::class, 'destroy']);
        });
    });

    Route::get('/getsectorlisturl', [SectorProxyController::class, 'getSectorList']);
    Route::get('/empfacility', [EmployeeFacilityProxyController::class, 'index']);
    Route::get('/team-attendance-details', [TeamAttendanceDetailsController::class, 'index']);
    Route::get('/sector-attendance', [SectorAttendanceController::class, 'index']);
});

// Cross-domain mirror intake: HRM pushes a mobile day it already holds. Like the
// rest of the integration surface it stays outside the auth guards.
Route::prefix('v1/integration')->group(function () {
    Route::post('/mobile-attendance-day', [MobileAttendanceDayController::class, 'store']);

    // HRM's employee lifecycle: one approve/terminate event, fanned out to every
    // device here. Guarded by the shared bearer in the controller.
    Route::post('/employee-device-sync', [EmployeeDeviceSyncController::class, 'store']);
});

Route::prefix('zkteco')->group(function () {
    Route::get('/stats', [DashboardController::class, 'stats']);
    Route::get('/access-events', [DashboardController::class, 'accessEvents']);
    Route::get('/device-status', [DashboardController::class, 'deviceStatus']);
    Route::get('/users', [DashboardController::class, 'users']);
    Route::get('/raw-logs', [DashboardController::class, 'rawLogs']);
    Route::get('/timeline', [DashboardController::class, 'timeline']);
    Route::get('/raw-logs-list', [RawLogsController::class, 'index']);

    Route::get('/known-devices', [UserRegistrationController::class, 'knownDevices']);
    Route::get('/registration-options', [UserRegistrationController::class, 'registrationOptions']);
    Route::get('/employee-options', [UserRegistrationController::class, 'employeeOptions']);
    Route::get('/device-users-list', [UserRegistrationController::class, 'deviceUsers']);
    Route::get('/registration-stats', [UserRegistrationController::class, 'registrationStats']);
    Route::get('/command-status/{device_sn}/{pin}', [UserRegistrationController::class, 'commandStatus']);
    Route::post('/register-user', [UserRegistrationController::class, 'registerUser']);
    Route::post('/sync-device-users', [UserRegistrationController::class, 'syncDeviceUsers']);
    Route::put('/device-users/{id}', [UserRegistrationController::class, 'updateDeviceUser']);
    Route::delete('/device-users/{id}', [UserRegistrationController::class, 'deleteDeviceUser']);
});

Route::middleware(['jwt.auth'])->prefix('v1')->group(function () {
    Route::get('/get-my-info', [AuthController::class, 'me']);
    Route::post('/logout', [AuthController::class, 'logout']);
    Route::get('/logout', [AuthController::class, 'logout']);

    Route::apiResource('users', UserController::class);
    Route::apiResource('roles', RoleController::class);
    Route::apiResource('permissions', PermissionController::class)->only(['index', 'store', 'update', 'destroy']);

    Route::prefix('attendance-supervisor-assignments')->group(function () {
        Route::get('/', [AttendanceSupervisorAssignmentController::class, 'index']);
        Route::post('/', [AttendanceSupervisorAssignmentController::class, 'store']);
        Route::put('/{id}', [AttendanceSupervisorAssignmentController::class, 'update']);
        Route::delete('/{id}', [AttendanceSupervisorAssignmentController::class, 'destroy']);
        Route::get('/options/list', [AttendanceSupervisorAssignmentController::class, 'options']);
    });

    Route::apiResource('sms', SmsController::class);

    Route::get('/get_roles', [RoleController::class, 'getRoles']);
    Route::post('/add/role', [RoleController::class, 'store']);
    Route::get('/single_role/{id}', [RoleController::class, 'singleRole']);
    Route::post('/update_role/{role}', [RoleController::class, 'update']);
    Route::delete('/delete_role/{role}', [RoleController::class, 'destroy']);

    Route::get('/get_permissions', [PermissionController::class, 'index']);
    Route::post('/store/permission', [PermissionController::class, 'store']);
    Route::post('/update_permission/{id}', [PermissionController::class, 'update']);
    Route::delete('/delete_permission/{id}', [PermissionController::class, 'destroy']);

    Route::get('/user/list', [UserController::class, 'list']);
    Route::get('/user-single/{id}', [UserController::class, 'single']);
    Route::post('/user/store', [UserController::class, 'store']);
    Route::post('/user/update/{user}', [UserController::class, 'update']);
    Route::delete('/user/delete/{user}', [UserController::class, 'destroy']);
    Route::post('/users/status/update/{id}', [UserController::class, 'updateStatus']);

    Route::get('/get/list', [UserActivityController::class, 'index']);
    Route::get('/get/list/{id}', [UserActivityController::class, 'show']);
    Route::delete('/delete/user/list', [UserActivityController::class, 'destroy']);

    Route::get('/get/log/list', [LogActivityController::class, 'index']);
    Route::delete('/delete/log/list', [LogActivityController::class, 'destroy']);

    Route::post('/sms/status/update/{id}', [SmsController::class, 'statusUpdate']);
    Route::post('/sms/{id}', [SmsController::class, 'update']);
});
