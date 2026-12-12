<?php

namespace App\Http\Controllers;

use App\Enums\StaffRole;
use App\Support\Live;
use Database\Seeders\BackofficeSeeder;
use Database\Seeders\BranchSeeder;
use Database\Seeders\CatalogSeeder;
use Database\Seeders\PastOrderSeeder;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\SampleOrderSeeder;
use Database\Seeders\StaffSeeder;
use Illuminate\Database\Seeder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Puts the restaurant data back to the sample data, for demos and testing.
 *
 * Staff accounts (with their passwords and PINs), logins and sessions are kept,
 * so nobody is logged out. Everything else that the seeders create is cleared
 * and seeded again. Only the owner can do this, and only where
 * config pos.allow_sample_reset is on (local by default).
 */
class SampleDataController extends Controller
{
    /** Tables that are emptied before seeding again. Users, sessions, tokens and branches are kept. */
    public const TABLES = [
        'settings', 'tax_classes',
        'menu_categories', 'menu_items', 'menu_item_variants', 'menu_addon_groups', 'menu_addon_options',
        'floors', 'dining_tables', 'printers',
        'order_counters', 'orders', 'order_lines', 'kots', 'payments',
        'pos_notifications', 'pos_notification_reads',
        'suppliers', 'ingredients', 'stock_movements', 'purchases',
        'customers', 'loyalty_entries', 'attendance', 'cash_shifts',
        'role_permissions',
    ];

    /** Same order as DatabaseSeeder. StaffSeeder keeps existing passwords and PINs. */
    public const SEEDERS = [
        BranchSeeder::class,
        RolePermissionSeeder::class,
        StaffSeeder::class,
        CatalogSeeder::class,
        SampleOrderSeeder::class,
        BackofficeSeeder::class,
        PastOrderSeeder::class,
    ];

    /** POST /api/sample-data/reset */
    public function reset(Request $request): JsonResponse
    {
        abort_unless($request->user()->role === StaffRole::Owner, 403, 'Only the owner can reset the sample data.');
        abort_unless((bool) config('pos.allow_sample_reset'), 403, 'Resetting the sample data is turned off on this server.');

        // A second click (or a second owner) must not start another reset while one runs.
        $lock = Cache::lock('pos:sample-data-reset', 300);
        abort_unless($lock->get(), 409, 'A reset is already running. Please wait a moment.');

        try {
            // About 2,000 past orders are created, which can take up to a minute.
            set_time_limit(300);
            $started = microtime(true);

            DB::transaction(function () {
                // DELETE (not TRUNCATE) so the work stays inside the transaction and rolls back on any error.
                DB::statement('SET FOREIGN_KEY_CHECKS=0');
                try {
                    foreach (self::TABLES as $table) {
                        DB::table($table)->delete();
                    }
                } finally {
                    DB::statement('SET FOREIGN_KEY_CHECKS=1');
                }
                // Join dates are filled again by BackofficeSeeder.
                DB::table('users')->update(['joined_on' => null]);

                foreach (self::SEEDERS as $seeder) {
                    /** @var Seeder $instance */
                    $instance = app($seeder);
                    $instance->__invoke();
                }
            });
        } finally {
            $lock->release();
        }

        Live::sampleDataReset();

        return response()->json([
            'message' => 'Sample data has been reset.',
            'seconds' => round(microtime(true) - $started, 1),
        ]);
    }
}
