<?php

namespace Database\Seeders;

use App\Models\MobileAppEndpointConfig;
use Illuminate\Database\Seeder;

class MobileAppEndpointConfigSeeder extends Seeder
{
    public function run(): void
    {
        $hrmBase = rtrim((string) env('ERP_API_BASE_URL', 'http://127.0.0.1:8020'), '/');
        $zktecoBase = rtrim((string) env('APP_URL', 'http://127.0.0.1:8111'), '/');

        $rows = [
            // Base URLs
            ['category' => 'base', 'key' => 'base.hrm', 'label' => 'HRM Base URL', 'path_or_value' => $hrmBase, 'sort_order' => 1],
            ['category' => 'base', 'key' => 'base.zkteco', 'label' => 'ZKTeco Base URL', 'path_or_value' => $zktecoBase, 'sort_order' => 2],

            // Feature flags
            ['category' => 'feature', 'key' => 'feature.sales.enabled', 'label' => 'Sales Module', 'enabled' => true, 'sort_order' => 10],
            ['category' => 'feature', 'key' => 'feature.payment.enabled', 'label' => 'Payment Module', 'enabled' => true, 'sort_order' => 11],
            ['category' => 'feature', 'key' => 'feature.geo.tracking.enabled', 'label' => 'Geo Tracking', 'enabled' => true, 'sort_order' => 12, 'meta' => ['interval_minutes' => 5]],
            ['category' => 'feature', 'key' => 'feature.vehicle.enabled', 'label' => 'Vehicles Module', 'enabled' => true, 'sort_order' => 13],
            ['category' => 'feature', 'key' => 'feature.marketing.enabled', 'label' => 'Farm & Dealer Marketing', 'enabled' => true, 'sort_order' => 14],

            // Auth (HRM)
            ['category' => 'endpoint', 'key' => 'auth.login', 'label' => 'Login', 'backend' => 'hrm', 'method' => 'POST', 'path_or_value' => '/api/v1/a/login', 'sort_order' => 100],
            ['category' => 'endpoint', 'key' => 'auth.logout', 'label' => 'Logout', 'backend' => 'hrm', 'method' => 'GET', 'path_or_value' => '/api/v1/logout', 'sort_order' => 101],
            ['category' => 'endpoint', 'key' => 'auth.profile', 'label' => 'Current User Profile', 'backend' => 'hrm', 'method' => 'GET', 'path_or_value' => '/api/v1/get-my-info', 'sort_order' => 102],
            ['category' => 'endpoint', 'key' => 'auth.refresh', 'label' => 'Token Refresh', 'backend' => 'hrm', 'method' => 'POST', 'path_or_value' => '/api/v1/refresh', 'sort_order' => 103],

            // Face registration (HRM)
            ['category' => 'endpoint', 'key' => 'face.registration', 'label' => 'Face Registration', 'backend' => 'hrm', 'method' => 'POST', 'path_or_value' => '/api/v1/mobile/face-registration', 'sort_order' => 200],
            ['category' => 'endpoint', 'key' => 'face.registration.get', 'label' => 'Face Registration (GET)', 'backend' => 'hrm', 'method' => 'GET', 'path_or_value' => '/api/v1/mobile/face-registration', 'sort_order' => 201],

            // Attendance (ZKTeco)
            ['category' => 'endpoint', 'key' => 'attendance.list', 'label' => 'Attendance List', 'backend' => 'zkteco', 'method' => 'GET', 'path_or_value' => '/api/v1/mobile/attendance-requests', 'sort_order' => 300],
            ['category' => 'endpoint', 'key' => 'attendance.punch', 'label' => 'Attendance Punch', 'backend' => 'zkteco', 'method' => 'POST', 'path_or_value' => '/api/v1/mobile/attendance-requests', 'sort_order' => 301],
            ['category' => 'endpoint', 'key' => 'attendance.summary', 'label' => 'Attendance Summary', 'backend' => 'hrm', 'method' => 'GET', 'path_or_value' => '/api/v1/single-employee-attendance-details', 'sort_order' => 302],
            ['category' => 'endpoint', 'key' => 'attendance.devices', 'label' => 'Attendance Devices', 'backend' => 'zkteco', 'method' => 'GET', 'path_or_value' => '/api/v1/attendance-devices', 'sort_order' => 303],
            ['category' => 'endpoint', 'key' => 'attendance.zkteco.stats', 'label' => 'ZKTeco Device Stats', 'backend' => 'zkteco', 'method' => 'GET', 'path_or_value' => '/api/zkteco/stats', 'sort_order' => 304],

            // Leave (HRM)
            ['category' => 'endpoint', 'key' => 'leave.balance', 'label' => 'Leave Balance', 'backend' => 'hrm', 'method' => 'GET', 'path_or_value' => '/api/v1/new-leave-stocks', 'sort_order' => 400],
            ['category' => 'endpoint', 'key' => 'leave.history', 'label' => 'Leave History', 'backend' => 'hrm', 'method' => 'GET', 'path_or_value' => '/api/v1/leaves', 'sort_order' => 401],
            ['category' => 'endpoint', 'key' => 'leave.types', 'label' => 'Leave Types', 'backend' => 'hrm', 'method' => 'GET', 'path_or_value' => '/api/v1/leavetypes', 'sort_order' => 402],
            ['category' => 'endpoint', 'key' => 'leave.apply', 'label' => 'Apply Leave', 'backend' => 'hrm', 'method' => 'POST', 'path_or_value' => '/api/v1/leaves', 'sort_order' => 403],
            ['category' => 'endpoint', 'key' => 'leave.holidays', 'label' => 'Holidays', 'backend' => 'hrm', 'method' => 'GET', 'path_or_value' => '/api/v1/mobile/holidays', 'sort_order' => 404],

            // Geo (ZKTeco)
            ['category' => 'endpoint', 'key' => 'geo.upload', 'label' => 'Geo Location Upload', 'backend' => 'zkteco', 'method' => 'POST', 'path_or_value' => '/api/v1/mobile/geo-location', 'sort_order' => 500],
            ['category' => 'endpoint', 'key' => 'geo.history', 'label' => 'Geo Location History', 'backend' => 'zkteco', 'method' => 'GET', 'path_or_value' => '/api/v1/mobile/geo-location', 'sort_order' => 501],
            ['category' => 'endpoint', 'key' => 'geo.fcm_token', 'label' => 'FCM Token Register', 'backend' => 'zkteco', 'method' => 'POST', 'path_or_value' => '/api/v1/mobile/fcm-token', 'sort_order' => 502],

            // Payment (HRM benefits + dedicated payment-receive host)
            ['category' => 'endpoint', 'key' => 'payment.loans', 'label' => 'Employee Loans', 'backend' => 'hrm', 'method' => 'GET', 'path_or_value' => '/api/v1/loans-employee', 'sort_order' => 600],
            ['category' => 'endpoint', 'key' => 'payment.post', 'label' => 'Post Loan Payment', 'backend' => 'hrm', 'method' => 'POST', 'path_or_value' => '/api/v1/pay-loan/store', 'sort_order' => 601],
            ['category' => 'endpoint', 'key' => 'payment.history', 'label' => 'Payment History', 'backend' => 'hrm', 'method' => 'GET', 'path_or_value' => '/api/v1/get/pay-loan', 'sort_order' => 602],
            ['category' => 'endpoint', 'key' => 'payment.payroll', 'label' => 'Payroll Slips', 'backend' => 'hrm', 'method' => 'GET', 'path_or_value' => '/api/v1/payroll', 'sort_order' => 603],
            ['category' => 'endpoint', 'key' => 'payment.authWise', 'label' => 'Auth-wise Payment Receive', 'backend' => 'sales', 'method' => 'GET', 'path_or_value' => 'https://sales.ciphercall.dev/api/auth-wise-payments', 'sort_order' => 604],
            ['category' => 'endpoint', 'key' => 'payment.authWisePost', 'label' => 'Auth-wise Payment Create', 'backend' => 'sales', 'method' => 'POST', 'path_or_value' => 'https://sales.ciphercall.dev/api/auth-wise-payments', 'sort_order' => 605],
            ['category' => 'endpoint', 'key' => 'payment.setupData', 'label' => 'Payment Setup Data', 'backend' => 'sales', 'method' => 'GET', 'path_or_value' => 'https://sales.ciphercall.dev/api/payment-setup-data', 'sort_order' => 606],

            // Sales (HRM eligibility + dedicated sales reporting host)
            ['category' => 'endpoint', 'key' => 'sales.eligibility', 'label' => 'Sales Employee List', 'backend' => 'hrm', 'method' => 'GET', 'path_or_value' => '/api/get-sales-employee-list', 'sort_order' => 700],
            ['category' => 'endpoint', 'key' => 'sales.personSales', 'label' => 'Salesperson Sales Report', 'backend' => 'sales', 'method' => 'GET', 'path_or_value' => 'https://sales.ciphercall.dev/api/sales-person-sales', 'sort_order' => 701],
            ['category' => 'endpoint', 'key' => 'sales.create', 'label' => 'Salesperson Sales Create', 'backend' => 'sales', 'method' => 'POST', 'path_or_value' => 'https://sales.ciphercall.dev/api/sales-person-sales', 'sort_order' => 702],
            ['category' => 'endpoint', 'key' => 'sales.booking.create', 'label' => 'Booking Person Books Create', 'backend' => 'sales', 'method' => 'POST', 'path_or_value' => 'https://sales.ciphercall.dev/api/booking-person-books', 'sort_order' => 703],
            ['category' => 'endpoint', 'key' => 'sales.allDealers', 'label' => 'All Dealer Lists', 'backend' => 'sales', 'method' => 'GET', 'path_or_value' => 'https://sales.ciphercall.dev/api/all-dealer-lists', 'sort_order' => 703],

            // Sales report + POS invoice/challan now go through HRM, which applies
            // the mobile user's roles and permissions and narrows the result to
            // that user's sales scope before calling the sales application.
            // The superseded `sales.personSales` row above stays for installed
            // builds that still call the sales host directly.
            ['category' => 'endpoint', 'key' => 'sales.persons', 'label' => 'Sales People (scoped)', 'backend' => 'hrm', 'method' => 'GET', 'path_or_value' => '/api/v1/mobile/sales/persons', 'sort_order' => 704],
            ['category' => 'endpoint', 'key' => 'sales.person.report', 'label' => 'Salesperson Report (scoped)', 'backend' => 'hrm', 'method' => 'GET', 'path_or_value' => '/api/v1/mobile/sales/person/{employeeId}/sales', 'sort_order' => 705],
            ['category' => 'endpoint', 'key' => 'sales.pos.sectors', 'label' => 'POS Sales Points', 'backend' => 'hrm', 'method' => 'GET', 'path_or_value' => '/api/v1/mobile/sales/pos/sectors', 'sort_order' => 706],
            ['category' => 'endpoint', 'key' => 'sales.pos.categories', 'label' => 'POS Categories', 'backend' => 'hrm', 'method' => 'GET', 'path_or_value' => '/api/v1/mobile/sales/pos/categories', 'sort_order' => 707],
            ['category' => 'endpoint', 'key' => 'sales.pos.orders', 'label' => 'POS Orders', 'backend' => 'hrm', 'method' => 'GET', 'path_or_value' => '/api/v1/mobile/sales/pos/orders', 'sort_order' => 708],
            ['category' => 'endpoint', 'key' => 'sales.pos.order', 'label' => 'POS Order Detail', 'backend' => 'hrm', 'method' => 'GET', 'path_or_value' => '/api/v1/mobile/sales/pos/orders/{id}', 'sort_order' => 709],

            // Vehicles (Transport fleet + trips)
            ['category' => 'endpoint', 'key' => 'vehicle.list', 'label' => 'Active Vehicles', 'backend' => 'transport', 'method' => 'GET', 'path_or_value' => 'https://scm.ciphercall.dev/api/get-vehicle-active-list', 'sort_order' => 800],
            ['category' => 'endpoint', 'key' => 'vehicle.maintenance', 'label' => 'Vehicle Maintenance History', 'backend' => 'transport', 'method' => 'GET', 'path_or_value' => 'https://scm.ciphercall.dev/api/get-vehicle-m-history', 'sort_order' => 801],
            ['category' => 'endpoint', 'key' => 'vehicle.trips', 'label' => 'App Trips List', 'backend' => 'transport', 'method' => 'GET', 'path_or_value' => 'https://scm.ciphercall.dev/api/get-trips-list', 'sort_order' => 802],

            // Farm & Dealer marketing (ZKTeco)
            ['category' => 'endpoint', 'key' => 'marketing.markets', 'label' => 'Marketing Markets', 'backend' => 'zkteco', 'method' => 'GET', 'path_or_value' => '/api/v1/mobile/marketing/markets', 'sort_order' => 900],
            ['category' => 'endpoint', 'key' => 'marketing.market.create', 'label' => 'Marketing Market Create', 'backend' => 'zkteco', 'method' => 'POST', 'path_or_value' => '/api/v1/mobile/marketing/markets', 'sort_order' => 900],
            ['category' => 'endpoint', 'key' => 'marketing.parties', 'label' => 'Marketing Parties', 'backend' => 'zkteco', 'method' => 'GET', 'path_or_value' => '/api/v1/mobile/marketing/parties', 'sort_order' => 901],
            ['category' => 'endpoint', 'key' => 'marketing.party.create', 'label' => 'Marketing Party Create', 'backend' => 'zkteco', 'method' => 'POST', 'path_or_value' => '/api/v1/mobile/marketing/parties', 'sort_order' => 902],
            ['category' => 'endpoint', 'key' => 'marketing.visits', 'label' => 'Marketing Visits', 'backend' => 'zkteco', 'method' => 'GET', 'path_or_value' => '/api/v1/mobile/marketing/visits', 'sort_order' => 903],
            ['category' => 'endpoint', 'key' => 'marketing.visit.create', 'label' => 'Marketing Visit Create', 'backend' => 'zkteco', 'method' => 'POST', 'path_or_value' => '/api/v1/mobile/marketing/visits', 'sort_order' => 904],
            ['category' => 'endpoint', 'key' => 'marketing.visit.checkIn', 'label' => 'Marketing Visit Check-in', 'backend' => 'zkteco', 'method' => 'POST', 'path_or_value' => '/api/v1/mobile/marketing/visits', 'sort_order' => 904],
            ['category' => 'endpoint', 'key' => 'marketing.visit.checkOut', 'label' => 'Marketing Visit Check-out', 'backend' => 'zkteco', 'method' => 'POST', 'path_or_value' => '/api/v1/mobile/marketing/visits', 'sort_order' => 904],
            ['category' => 'endpoint', 'key' => 'marketing.surveys', 'label' => 'Marketing Farm Surveys', 'backend' => 'zkteco', 'method' => 'GET', 'path_or_value' => '/api/v1/mobile/marketing/farm-surveys', 'sort_order' => 905],
            ['category' => 'endpoint', 'key' => 'marketing.survey.create', 'label' => 'Marketing Farm Survey Create', 'backend' => 'zkteco', 'method' => 'POST', 'path_or_value' => '/api/v1/mobile/marketing/farm-surveys', 'sort_order' => 906],
            ['category' => 'endpoint', 'key' => 'marketing.followups', 'label' => 'Marketing Follow-ups', 'backend' => 'zkteco', 'method' => 'GET', 'path_or_value' => '/api/v1/mobile/marketing/followups', 'sort_order' => 907],
            ['category' => 'endpoint', 'key' => 'marketing.followup.create', 'label' => 'Marketing Follow-up Create', 'backend' => 'zkteco', 'method' => 'POST', 'path_or_value' => '/api/v1/mobile/marketing/followups', 'sort_order' => 908],
            ['category' => 'endpoint', 'key' => 'marketing.attachments', 'label' => 'Marketing Attachments Upload', 'backend' => 'zkteco', 'method' => 'POST', 'path_or_value' => '/api/v1/mobile/marketing/attachments', 'sort_order' => 909],
        ];

        foreach ($rows as $row) {
            MobileAppEndpointConfig::query()->updateOrCreate(
                ['key' => $row['key']],
                array_merge([
                    'enabled' => $row['enabled'] ?? true,
                    'notes' => null,
                    'meta' => $row['meta'] ?? null,
                    'backend' => $row['backend'] ?? null,
                    'method' => $row['method'] ?? null,
                ], $row),
            );
        }
    }
}
