<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The mobile app reads Sales endpoints from `mobile_app_endpoint_configs`
 * verbatim (`GET /api/v1/mobile/app-config`), not from `config/sales.php`.
 * The seeder baked the retired `sales.ciphercall.dev` host into
 * seven rows, so correcting the config default alone leaves every installed
 * phone calling a dead host. Repoint the stored rows themselves.
 *
 * `up()` is driven by the host string, so it also catches an operator-created
 * row that copied the old host. `down()` is driven by key, so a rollback only
 * reverts the rows this migration owns and never rewrites an endpoint someone
 * edited by hand.
 */
return new class extends Migration
{
    private const OLD_HOST = 'sales.ciphercall.dev';

    private const NEW_HOST = 'sales.ciphercall.dev';

    /** The rows the seeder writes with an absolute Sales URL. */
    private const SEEDED_KEYS = [
        'payment.authWise',
        'payment.authWisePost',
        'payment.setupData',
        'sales.personSales',
        'sales.create',
        'sales.booking.create',
        'sales.allDealers',
    ];

    public function up(): void
    {
        $rows = DB::table('mobile_app_endpoint_configs')
            ->where('path_or_value', 'like', '%'.self::OLD_HOST.'%')
            ->get(['id', 'path_or_value']);

        foreach ($rows as $row) {
            DB::table('mobile_app_endpoint_configs')
                ->where('id', $row->id)
                ->update([
                    'path_or_value' => str_replace(
                        self::OLD_HOST,
                        self::NEW_HOST,
                        (string) $row->path_or_value
                    ),
                ]);
        }
    }

    public function down(): void
    {
        $rows = DB::table('mobile_app_endpoint_configs')
            ->whereIn('key', self::SEEDED_KEYS)
            ->where('path_or_value', 'like', '%'.self::NEW_HOST.'%')
            ->get(['id', 'path_or_value']);

        foreach ($rows as $row) {
            DB::table('mobile_app_endpoint_configs')
                ->where('id', $row->id)
                ->update([
                    'path_or_value' => str_replace(
                        self::NEW_HOST,
                        self::OLD_HOST,
                        (string) $row->path_or_value
                    ),
                ]);
        }
    }
};
