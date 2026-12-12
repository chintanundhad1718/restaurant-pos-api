<?php

namespace Database\Seeders;

use App\Models\Branch;
use App\Models\Customer;
use App\Models\DiningTable;
use App\Models\MenuItem;
use App\Models\Setting;
use App\Support\Billing;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Sample paid orders for the 29 days before today at the Koramangala branch, so
 * the 7 and 30 day reports and the "yesterday" figures have data to show.
 *
 * The numbers come from a fixed random seed, so every run gives the same
 * orders. Bills are worked out with the real menu and Billing, exactly like
 * orders taken on the POS. Past orders have no KOTs.
 *
 * Runs only when the branch has no orders before today.
 */
class PastOrderSeeder extends Seeder
{
    public const DAYS = 29;

    /** Weight of each opening hour: busy at lunch and dinner. */
    private const HOURS = [11 => 3, 12 => 7, 13 => 10, 14 => 7, 15 => 3, 16 => 2, 17 => 3, 18 => 5, 19 => 9, 20 => 11, 21 => 9, 22 => 5];

    private const CASHIERS = ['Priya Nair', 'Deepak Joshi'];

    private const WAITERS = ['stf_201', 'stf_202', 'stf_203', 'stf_204'];

    public function run(): void
    {
        $branch = Branch::where('public_id', 'br_kor')->first();
        $tz = config('pos.timezone');
        $today = Carbon::now($tz)->startOfDay();
        if ($branch === null || DB::table('orders')->where('branch_id', $branch->id)->where('business_date', '<', $today->toDateString())->exists()) {
            return;
        }

        mt_srand(20261210);
        $menu = MenuItem::with(['variants', 'taxClass'])->where('available', true)->orderBy('id')->get();
        $tables = DiningTable::where('branch_id', $branch->id)->orderBy('id')->get(['id', 'public_id']);
        $customers = Customer::orderBy('id')->get(['name', 'phone']);
        $taxClasses = Billing::taxClasses();
        $charges = Setting::group('billing');

        for ($d = self::DAYS; $d >= 1; $d--) {
            $day = $today->copy()->subDays($d);
            DB::transaction(fn () => $this->seedDay($branch, $day, $menu, $tables, $customers, $taxClasses, $charges));
        }
    }

    private function seedDay(Branch $branch, Carbon $day, Collection $menu, Collection $tables, Collection $customers, array $taxClasses, array $charges): void
    {
        $weekend = $day->isWeekend() ? 1.35 : ($day->isFriday() ? 1.15 : 1.0);
        $count = (int) round((48 + $this->rand() * 20) * $weekend);
        $date = $day->toDateString();
        $stamp = $day->format('Ymd');

        // Order times first, so order numbers go up with the time of day.
        $times = [];
        for ($i = 0; $i < $count; $i++) {
            $times[] = $day->copy()->setTime($this->pick(self::HOURS), mt_rand(0, 59), mt_rand(0, 59));
        }
        sort($times);

        $lines = [];
        $payments = [];
        foreach ($times as $i => $createdLocal) {
            $number = 1001 + $i;
            $type = $this->pick(['dine_in' => 55, 'takeaway' => 25, 'delivery' => 20]);
            $channel = $type === 'delivery' ? $this->pick(['direct' => 40, 'swiggy' => 35, 'zomato' => 25]) : 'direct';
            $customer = ['name' => '', 'phone' => '', 'address' => ''];
            if ($type === 'delivery' || $this->rand() < 0.15) {
                $c = $customers->isNotEmpty() && $this->rand() < 0.5 ? $customers[mt_rand(0, $customers->count() - 1)] : null;
                $customer = [
                    'name' => $c->name ?? 'Guest',
                    'phone' => $c->phone ?? '9'.mt_rand(100000000, 999999999),
                    'address' => $type === 'delivery' ? mt_rand(1, 240).', '.$this->pick(['5th Block' => 1, '6th Block' => 1, '8th Block' => 1, 'ST Bed Layout' => 1]).', Koramangala' : '',
                ];
            }

            $cart = [];
            // Distinct items picked with mt_rand (not Collection::random), so the seed gives the same orders.
            $picked = [];
            for ($n = mt_rand(1, 4); count($picked) < $n;) {
                $picked[mt_rand(0, $menu->count() - 1)] = true;
            }
            foreach (array_keys($picked) as $index) {
                $item = $menu[$index];
                $variant = $item->variants->isNotEmpty() ? $item->variants[mt_rand(0, $item->variants->count() - 1)] : null;
                $cart[] = [
                    'item' => $item,
                    'variant' => $variant,
                    'unitPrice' => (float) ($variant->price ?? $item->price),
                    'qty' => $this->pick([1 => 70, 2 => 25, 3 => 5]),
                    'taxClassId' => $item->taxClass->public_id,
                ];
            }

            $discount = $this->rand() < 0.08 ? ['kind' => 'percent', 'value' => 10.0, 'reason' => 'Regular guest'] : null;
            $serviceCharge = $type === 'dine_in' && $this->rand() < 0.3;
            $bill = Billing::calculate($cart, $taxClasses, [
                'type' => $type,
                'charges' => $charges,
                'discount' => $discount,
                'serviceCharge' => $serviceCharge,
                'chargeDeliveryFee' => $channel === 'direct',
            ]);
            $cancelled = $this->rand() < 0.03;
            $paidLocal = $createdLocal->copy()->addMinutes(mt_rand(25, 75));
            $table = $type === 'dine_in' && $tables->isNotEmpty() ? $tables[mt_rand(0, $tables->count() - 1)] : null;

            $orderId = DB::table('orders')->insertGetId([
                'branch_id' => $branch->id,
                'public_id' => "ord_{$stamp}_{$number}",
                'number' => $number,
                'business_date' => $date,
                'type' => $type,
                'status' => $cancelled ? 'cancelled' : 'paid',
                'dining_table_id' => $table?->id,
                'table_public_id' => $table?->public_id,
                'guests' => $type === 'dine_in' ? mt_rand(1, 6) : 1,
                'waiter_code' => $type === 'dine_in' ? self::WAITERS[mt_rand(0, 3)] : null,
                'customer_name' => $customer['name'],
                'customer_phone' => $customer['phone'],
                'customer_address' => $customer['address'],
                'channel' => $channel,
                'discount_kind' => $discount['kind'] ?? null,
                'discount_value' => $discount['value'] ?? null,
                'discount_reason' => $discount['reason'] ?? null,
                'service_charge' => $serviceCharge,
                'held' => false,
                'cancel_reason' => $cancelled ? 'Guest left before the food was served' : null,
                'final_bill' => json_encode($bill),
                'version' => 1,
                'created_at' => $createdLocal->copy()->utc(),
                'updated_at' => $paidLocal->copy()->utc(),
            ]);

            foreach ($cart as $pos => $l) {
                $lines[] = [
                    'order_id' => $orderId,
                    'public_id' => "ln_{$stamp}_{$number}_{$pos}",
                    'position' => $pos,
                    'item_public_id' => $l['item']->public_id,
                    'name' => $l['item']->name,
                    'diet' => $l['item']->diet,
                    'variant_id' => $l['variant']?->public_id,
                    'variant_name' => $l['variant']?->name,
                    'addons' => '[]',
                    'unit_price' => $l['unitPrice'],
                    'qty' => $l['qty'],
                    'sent_qty' => $l['qty'],
                    'note' => '',
                    'tax_class_public_id' => $l['taxClassId'],
                    'created_at' => $createdLocal->copy()->utc(),
                    'updated_at' => $createdLocal->copy()->utc(),
                ];
            }

            if (! $cancelled) {
                array_push($payments, ...$this->payments($orderId, "{$stamp}_{$number}", $bill['total'], $paidLocal->copy()->utc()));
            }
        }

        foreach (array_chunk($lines, 500) as $chunk) {
            DB::table('order_lines')->insert($chunk);
        }
        foreach (array_chunk($payments, 500) as $chunk) {
            DB::table('payments')->insert($chunk);
        }
        DB::table('order_counters')->insertOrIgnore([
            'branch_id' => $branch->id,
            'business_date' => $date,
            'next_order' => 1001 + $count,
            'next_kot' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /** One paid payment, sometimes after a failed card attempt, and now and then a part refund. */
    private function payments(int $orderId, string $key, float $total, Carbon $at): array
    {
        $method = $this->pick(['upi' => 45, 'card' => 30, 'cash' => 25]);
        $cashier = self::CASHIERS[mt_rand(0, 1)];
        $row = fn (array $p) => $p + [
            'order_id' => $orderId, 'tip' => 0, 'tendered' => null, 'change_given' => null, 'refunded_amount' => 0,
            'cashier_id' => null, 'cashier_name' => $cashier, 'created_at' => $at, 'updated_at' => $at,
        ];

        $out = [];
        if ($method === 'card' && $this->rand() < 0.06) {
            $out[] = $row(['public_id' => "pay_{$key}_f", 'method' => 'card', 'amount' => $total, 'reference' => 'Card declined', 'status' => 'failed', 'created_at' => $at->copy()->subMinute()]);
        }

        $paid = ['public_id' => "pay_{$key}", 'method' => $method, 'amount' => $total, 'status' => 'paid'];
        if ($method === 'cash') {
            $tendered = $total <= 500 ? ceil($total / 100) * 100 : ceil($total / 500) * 500;
            $paid += ['tendered' => $tendered, 'change_given' => $tendered - $total, 'reference' => null];
        } elseif ($method === 'upi') {
            $paid['reference'] = 'UPI '.mt_rand(400000, 499999).mt_rand(100000, 999999);
        } else {
            $paid['reference'] = $this->pick(['VISA 4417' => 1, 'MC 5521' => 1, 'RUPAY 6070' => 1]);
            if ($this->rand() < 0.2) {
                $paid['tip'] = mt_rand(2, 10) * 10;
            }
        }
        if ($this->rand() < 0.02) {
            $paid['status'] = 'partially_refunded';
            $paid['refunded_amount'] = round($total * 0.3);
        }
        $out[] = $row($paid);

        return $out;
    }

    private function rand(): float
    {
        return mt_rand() / mt_getrandmax();
    }

    /** Random key of a weight table. */
    private function pick(array $weights): int|string
    {
        $n = mt_rand(1, array_sum($weights));
        foreach ($weights as $key => $w) {
            $n -= $w;
            if ($n <= 0) {
                return $key;
            }
        }

        return array_key_first($weights);
    }
}
