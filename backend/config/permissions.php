<?php

return [
    'all' => [
        'dashboard.view',

        'attendance.requests.view',
        'attendance.requests.supervisor_decide',
        'attendance.requests.hr_decide',

        'attendance.supervisors.view',
        'attendance.supervisors.manage',

        'attendance.devices.view',
        'attendance.devices.approve',
        // Registering a terminal's model by hand; gates the catalogue dialogs.
        'attendance.devices.manage_model',

        'attendance.faces.view',

        'attendance.employee_details.view',

        'admin.users.view',
        'admin.users.manage',

        'admin.roles.view',
        'admin.roles.manage',

        'admin.permissions.view',
        'admin.permissions.manage',

        'admin.user_activity.view',
        'admin.log_activity.view',
        'admin.diagnostics.view',

        'settings.sms.view',
        'settings.sms.manage',

        'settings.mobile_app.view',
        'settings.mobile_app.edit',

        'zkteco.dashboard.view',
        'zkteco.dashboard.maintenance',
        'zkteco.register.view',

        // Read-only master records mirrored from the sync jobs. `masters.sync`
        // is separate from `masters.view` so a reporting-only role can browse
        // the master without being able to re-run the sync behind it.
        'masters.view',
        'masters.sync',

        'reports.hub.view',
        'reports.attendance.view',
        'reports.android.view',
        'reports.geo.view',
        'reports.marketing.view',
        'reports.markets.view',
        'reports.dealers.view',
        'reports.farms.view',

        // PCNS notifications. `notification.manage` gates the rule editor
        // (super admin or an explicit role grant — `is_admin` is not enough);
        // the two `*.notify` permissions are the per-event approver grants the
        // recipient resolver looks up. No app-code prefix.
        'notification.manage',
        'device.offline.notify',
        'employee.absent.notify',
    ],
];
